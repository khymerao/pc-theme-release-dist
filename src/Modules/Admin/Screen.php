<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Admin;

use ProCoders\ThemeRelease\Domain\Package\MappingRepository;
use ProCoders\ThemeRelease\Domain\Package\Plugins;
use ProCoders\ThemeRelease\Domain\Package\Themes;
use ProCoders\ThemeRelease\Core\Config\Channel;
use ProCoders\ThemeRelease\Core\Config\SiteContext;
use ProCoders\ThemeRelease\Core\Security\SecretKind;
use ProCoders\ThemeRelease\Core\Security\Secrets;
use ProCoders\ThemeRelease\Core\Security\SecretSource;
use ProCoders\ThemeRelease\Core\Support\Environment;
use ProCoders\ThemeRelease\Core\Support\Keys;
use ProCoders\ThemeRelease\Core\Support\PackageType;
use ProCoders\ThemeRelease\Core\Support\ValidationError;
use ProCoders\ThemeRelease\Domain\Release\DeliveryStatus;
use ProCoders\ThemeRelease\Domain\Release\StatusLog;
use ProCoders\ThemeRelease\Domain\Status\Health;
use ProCoders\ThemeRelease\Domain\Status\HealthItem;
use ProCoders\ThemeRelease\Domain\Status\Offers;
use ProCoders\ThemeRelease\Domain\Status\ItemStatus;

/**
 * The plugin screen: which view a request gets, the parts every tab shares (message, host confirmation, tab
 * navigation), the summary table of Themes & Plugins, and the Channel & GitHub and Health & log tabs. The Themes and
 * Plugins sections are ThemesTab and PluginsTab; the rollback, version change and switch confirmations of both are
 * ConfirmationView.
 */
final class Screen
{
    /** @var list<HealthItem>|null */
    private ?array $healthItems = null;

    public function __construct(
        private readonly SiteContext $site,
        private readonly Secrets $secrets,
        private readonly Offers $offers,
        private readonly Health $health,
        private readonly StatusLog $log,
        private readonly MappingRepository $mappings,
        private readonly ThemesTab $themes,
        private readonly PluginsTab $plugins,
        private readonly ConfirmationView $confirmation,
        private readonly Themes $themeFiles,
        private readonly Plugins $pluginFiles,
        private readonly WebhookSetup $webhooks,
    ) {
    }

    /** The page callback. A POST to it is guarded here as well as in Module::authorize() (load- hook). */
    public function render(): void
    {
        if (! Module::canManage()) {
            Module::deny(403);
        }
        $input = Input::fromGlobals();
        $posted = Module::guardScreenPost($input, $this->mappings);
        echo '<div class="wrap">';
        $view = self::query('view');
        // The page-level buttons of the Themes & Plugins list view sit in the summary's band (renderSummary()).
        echo '<h1>' . esc_html__('ProCoders Release', 'pc-theme-release') . '</h1>';
        if (null === $posted && Tab::Items === Tab::current()->screen() && ! in_array($view, ['rollback', 'switch', 'add'], true)) {
            echo '<hr class="wp-header-end">';
        }
        if (Action::GenerateWebhookSecret === $posted) {
            $this->generateSecret();
        } elseif (Action::Rollback === $posted) {
            $this->confirmation->commitRollback($input);
        } elseif (Action::SwitchChannel === $posted) {
            $this->confirmation->commitSwitch($input);
        } elseif ('rollback' === $view) {
            $this->confirmation->renderRollbackConfirmation(Input::fromQuery()->item(), self::query('tag'), null);
        } elseif ('switch' === $view) {
            $this->confirmation->renderSwitchConfirmation(Input::fromQuery()->item(), null);
        } else {
            $this->renderMain($input);
        }
        echo '</div>';
    }

    /** A read-only display parameter of the URL; every state change goes through a nonce-checked POST. */
    public static function query(string $key): string
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        if (! isset($_GET[$key]) || ! is_string($_GET[$key])) {
            return '';
        }
        $value = sanitize_text_field(wp_unslash($_GET[$key]));
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        return sanitize_text_field(rawurldecode($value));
    }

    /**
     * The message, the host confirmation, then the three tabs (dashboard redesign, revision 2). On the Themes & Plugins
     * list view the four summary boxes replace the notices that used to sit above the tabs; each tab holds one job.
     */
    private function renderMain(Input $input): void
    {
        $current = Tab::current();
        $tab = $current->screen();
        $this->renderMessage();
        if ($this->site->hostChanged()) {
            $this->renderHostConfirmation();
        }
        $this->renderTabs($tab);
        if (Tab::Settings === $tab) {
            echo '<div id="channel">';
            $this->renderChannel();
            echo '</div><div id="github">';
            $this->renderGitHub();
            echo '</div>';
            return;
        }
        if (Tab::Health === $tab) {
            $this->renderHealth($this->healthItems());
            return;
        }
        if ('add' === self::query('view')) {
            // The Add form takes no shown-once secret: it waits for the list view.
            if (Tab::Plugins === $current) {
                $this->plugins->render(['', '']);
            } else {
                $this->themes->render(['', '']);
            }
            return;
        }
        $shown = $this->webhooks->shown($this->panelStatuses());
        $this->renderSummary();
        $this->renderSection(Tab::Themes, count($this->offers->ofType(PackageType::Theme)));
        $this->themes->render($shown);
        $this->renderSection(Tab::Plugins, count($this->offers->ofType(PackageType::Plugin)));
        $this->plugins->render($shown);
    }

    /**
     * The items whose shown-once secret this page may take (one per page, over both types): only the item a panel
     * argument names (webhook, token, branches, edit), so a page that opens one item's panel never opens a second
     * panel for another item's waiting secret; every item when the page opens no panel.
     *
     * @return array<string, ItemStatus>
     */
    private function panelStatuses(): array
    {
        $statuses = $this->offers->all();
        foreach (['webhook', TokenSetup::ARG, BranchSetup::ARG, 'edit'] as $arg) {
            $key = self::openItem($arg);
            if ('' !== $key) {
                return array_intersect_key($statuses, [$key => true]);
            }
        }

        return $statuses;
    }

    /** Health codes shown in the Site channel and GitHub token areas of the summary; the rest of config() and cron() go to Health. */
    private const array CHANNEL_CODES = ['channel_missing', 'channel_constant_invalid', 'host_changed'];
    private const array TOKEN_CODES = ['token_constant_invalid', 'token_undecryptable', 'token_not_fine_grained', 'token_expiring', 'rate_limited'];
    private const array SECRET_CODES = ['webhook_secret_constant_invalid', 'webhook_secret_missing'];

    /**
     * The summary of the Themes & Plugins list view, as core's Dashboard welcome panel (owner, 2026-12-09):
     * - a header band with the ProCoders logo, "ProCoders Release", the Site channel area and, on the right, the
     *   page-level buttons (View::summaryActions());
     * - then three columns (GitHub token, Health, Webhook delivery), each with a dashicon square, its heading, its
     *   state and detail lines and its link(s).
     * The texts are those of the summary table before it. Not dismissible: it is status, not a welcome.
     * Every problem the notices above the tabs used to name is in one area, with "Critical:" / "Recommended:" before
     * it, so no state is told by colour.
     * The markup reads in order without any stylesheet. assets/summary.css (scoped to `.pctr-summary`) only compacts
     * core's panel and adds the brand band. Stored state only.
     */
    private function renderSummary(): void
    {
        $problems = array_values(array_filter(array_merge($this->health->config(), $this->health->cron()), static fn (HealthItem $item): bool => $item->isProblem()));
        $of = static fn (array $codes): array => array_values(array_filter($problems, static fn (HealthItem $item): bool => in_array($item->code, $codes, true)));
        $rest = array_values(array_filter($problems, static fn (HealthItem $item): bool => ! in_array($item->code, array_merge(self::CHANNEL_CODES, self::TOKEN_CODES, self::SECRET_CODES), true)));
        echo '<div id="pctr-summary" class="welcome-panel pctr-summary"><div class="welcome-panel-content"><div class="welcome-panel-header">'
            . '<div class="pctr-summary-brand"><img class="pctr-summary-logo" src="' . esc_url(Module::assetUrl('procoders-logo.svg')) . '" alt="ProCoders" width="40" height="40">'
            . '<h2 id="pctr-summary-title">' . esc_html__('ProCoders Release', 'pc-theme-release') . '</h2></div>';
        $this->renderChannelArea($of(self::CHANNEL_CODES));
        View::summaryActions([
            [$this->themes->addUrl(), __('Add theme', 'pc-theme-release')],
            [Tab::Plugins->url(['view' => 'add']), __('Add plugin', 'pc-theme-release')],
        ]);
        echo '</div><div class="welcome-panel-column-container">';
        $this->renderTokenArea($of(self::TOKEN_CODES));
        $this->renderHealthArea($rest);
        $this->renderDeliveryArea($of(self::SECRET_CODES));
        echo '</div></div></div>';
    }

    /**
     * Whether this request shows the summary (the list view of Themes & Plugins), so the stylesheet is loaded there
     * only (Module::enqueueStyles()). It holds the same condition as render() and renderMain().
     */
    public static function showsSummary(): bool
    {
        return Tab::Items === Tab::current()->screen() && ! in_array(self::query('view'), ['rollback', 'switch', 'add'], true);
    }

    /**
     * @param list<HealthItem> $problems
     * @return list<string> one escaped line per problem
     */
    private static function problemLines(array $problems): array
    {
        $lines = [];
        foreach ($problems as $item) {
            /* translators: 1: Critical or Recommended, 2: the finding. */
            $lines[] = esc_html(sprintf(__('%1$s: %2$s', 'pc-theme-release'), $item->statusLabel(), $item->label));
        }

        return $lines;
    }

    /**
     * One area of the summary (one component for the band and the columns): its heading, then its lines (escaped
     * HTML, one per line) with its link as the last line. With a dashicon it is a welcome-panel column; without one
     * it is the Site channel area of the band.
     *
     * @param list<string> $lines
     */
    private static function summaryArea(string $area, array $lines, string $url, string $label, string $dashicon = ''): void
    {
        $lines[] = '<a href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
        $body = '<h3>' . esc_html($area) . '</h3><p>' . implode('<br>', $lines) . '</p>';
        if ('' === $dashicon) {
            echo '<div class="pctr-summary-area pctr-summary-channel">' . $body . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every line is escaped where it is built.

            return;
        }
        echo '<div class="welcome-panel-column pctr-summary-area"><span class="pctr-summary-icon dashicons ' . esc_attr($dashicon) . '" aria-hidden="true"></span>'
            . '<div class="welcome-panel-column-content">' . $body . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every line is escaped where it is built.
    }

    /** @param list<HealthItem> $problems */
    private function renderChannelArea(array $problems): void
    {
        $settings = $this->site->settings();
        $channel = $this->site->channel();
        $label = null === $channel ? __('Not chosen yet', 'pc-theme-release') : $channel->label();
        $state = '<strong>' . esc_html($label) . '</strong>';
        if ($settings->channelFromConstant && null !== $channel) {
            $state .= ' — ' . esc_html__('set in wp-config.php (PC_THEME_RELEASE_CHANNEL)', 'pc-theme-release');
        }
        /* translators: 1: production branch, 2: staging branch. */
        $lines = [$state, esc_html(sprintf(__('Production branch: %1$s · Staging branch: %2$s', 'pc-theme-release'), $settings->productionBranch, $settings->stagingBranch))];
        self::summaryArea(__('Site channel', 'pc-theme-release'), array_merge($lines, self::problemLines($problems)), Tab::Channel->anchored(), __('Channel settings', 'pc-theme-release'));
    }

    /** @param list<HealthItem> $problems */
    private function renderTokenArea(array $problems): void
    {
        $source = $this->secrets->source(SecretKind::Token);
        /* translators: %s: the state of the shared token, e.g. "Set · ends with …abcd" or "Not set." */
        $lines = [esc_html(sprintf(__('Shared token: %s', 'pc-theme-release'), $this->secretState(SecretKind::Token, $source)))];
        if (SecretSource::None === $source) {
            $lines[] = esc_html__('Public repositories only. Set a token for private repositories.', 'pc-theme-release');
        }
        $lines = array_merge($lines, self::problemLines($problems));
        $expiring = count(array_filter($this->healthItems(), static fn (HealthItem $item): bool => 'item_token_expiring' === $item->code));
        if ($expiring > 0) {
            /* translators: %d: number of item tokens. */
            $lines[] = esc_html(sprintf(_n('%d item token expires soon or has expired.', '%d item tokens expire soon or have expired.', $expiring, 'pc-theme-release'), $expiring));
        }
        self::summaryArea(__('GitHub token', 'pc-theme-release'), $lines, Tab::GitHub->anchored(), __('GitHub settings', 'pc-theme-release'), 'dashicons-admin-network');
    }

    /** @param list<HealthItem> $problems The config and cron problems no other row shows. */
    private function renderHealthArea(array $problems): void
    {
        $count = $this->healthCount();
        $text = 0 === $count
            ? __('Nothing needs action.', 'pc-theme-release')
            /* translators: %d: number of Health & log items. */
            : sprintf(_n('%d item needs action.', '%d items need action.', $count, 'pc-theme-release'), $count);
        $lines = ['<strong>' . esc_html($text) . '</strong>'];
        $errors = 0;
        $url = '';
        foreach ($this->offers->all() as $status) {
            if (null === $status->state->error) {
                continue;
            }
            ++$errors;
            // The first failing row's own fix panel, opened and scrolled to; else its table.
            if ('' === $url) {
                $tab = $status->isPlugin() ? Tab::Plugins : Tab::Themes;
                $url = ItemCells::fixPanelUrl($tab, $status);
                if ('' === $url) {
                    $url = $tab->anchored();
                }
            }
        }
        if ($errors > 0) {
            /* translators: %d: number of repositories whose last check failed. */
            $lines[] = esc_html(sprintf(_n('%d repository error', '%d repository errors', $errors, 'pc-theme-release'), $errors))
                . ' · <a href="' . esc_url($url) . '">' . esc_html__('Show repository errors', 'pc-theme-release') . '</a>';
        }
        foreach ($this->health->cron() as $item) {
            if (! $item->isProblem()) {
                $lines[] = esc_html($item->label);
            }
        }
        $lines = array_merge($lines, self::problemLines($problems));
        // The server-cron hint stands with the cron problem that needs it, as it stood under the old notices.
        if (Health::needsServerCronHint($problems)) {
            $lines[] = '<span class="description">' . esc_html(Health::serverCronHint()) . '</span>';
        }
        $last = $this->health->lastCheckAt();
        /* translators: %s: date and time. */
        $lines[] = esc_html(0 === $last ? __('Last check: never', 'pc-theme-release') : sprintf(__('Last check: %s', 'pc-theme-release'), Environment::date('Y-m-d H:i', $last)));
        self::summaryArea(__('Health', 'pc-theme-release'), $lines, Tab::Health->url(), __('Open Health & log', 'pc-theme-release'), 'dashicons-heart');
    }

    /** @param list<HealthItem> $problems The webhook secret problems. */
    private function renderDeliveryArea(array $problems): void
    {
        $result = $this->health->deliveryGroups();
        $groups = $result['groups'];
        $lines = [];
        if ([] !== $groups) {
            $lines[] = '<strong>' . esc_html(self::groupLabel(Health::headline($groups))) . '</strong>';
            $counts = [];
            foreach ($groups as $group => $count) {
                /* translators: 1: delivery group, e.g. Failing, 2: number of items. */
                $counts[] = esc_html(sprintf(__('%1$s: %2$d', 'pc-theme-release'), self::groupLabel((string) $group), $count));
            }
            $lines[] = implode(' · ', $counts);
        }
        if (0 < $result['lastReceived']) {
            $lines[] = esc_html(self::lastReceivedText($result['lastReceived']));
        }
        /* translators: 1: items with a webhook secret, 2: managed items. */
        $lines[] = esc_html(sprintf(__('%1$d of %2$d items have a webhook secret.', 'pc-theme-release'), $result['withSecret'], $result['total']));
        $lines = array_merge($lines, self::problemLines($problems));
        // Not set up is fixed on the item's row (Webhook setup…), not on Health & log (plan O10, review F1): open the
        // Webhook setup panel of the first item without a secret, scrolled to the open row.
        $missing = isset($groups[Health::GROUP_NOT_SET_UP]) ? $this->firstWithoutSecret() : null;
        if (null !== $missing) {
            $tab = $missing->isPlugin() ? Tab::Plugins : Tab::Themes;
            $lines[] = '<a href="' . esc_url($tab->url(['webhook' => $missing->mapping->key]) . '#pctr-inline-edit') . '">' . esc_html__('Set up webhooks', 'pc-theme-release') . '</a>';
        }
        self::summaryArea(__('Webhook delivery', 'pc-theme-release'), $lines, Tab::Health->url(), __('Open Health & log', 'pc-theme-release'), 'dashicons-update');
    }

    /** "Last delivery received <date>": a valid signed delivery the site recorded (e2e notes N2; card and panel). */
    public static function lastReceivedText(int $time): string
    {
        /* translators: %s: date and time. */
        return sprintf(__('Last delivery received %s', 'pc-theme-release'), Environment::date('Y-m-d H:i', $time));
    }

    /** The first item, themes first, without a webhook secret in use; null when every item has one. */
    private function firstWithoutSecret(): ?ItemStatus
    {
        $without = array_values(array_filter($this->offers->all(), fn (ItemStatus $status): bool => ! $this->site->webhookInUseFor($status->mapping->key, $status->mapping->repo->full())));
        usort($without, static fn (ItemStatus $a, ItemStatus $b): int => (int) $a->isPlugin() <=> (int) $b->isPlugin());

        return $without[0] ?? null;
    }

    private static function groupLabel(string $group): string
    {
        return match ($group) {
            DeliveryStatus::FAILING => __('Failing', 'pc-theme-release'),
            DeliveryStatus::MISCONFIGURED => __('Misconfigured', 'pc-theme-release'),
            DeliveryStatus::NO_DELIVERIES => __('No deliveries yet', 'pc-theme-release'),
            DeliveryStatus::NO_HOOK => __('No webhook', 'pc-theme-release'),
            Health::GROUP_NOT_SET_UP => __('Not set up', 'pc-theme-release'),
            Health::GROUP_NOT_CHECKED => __('Not checked', 'pc-theme-release'),
            default => __('Received', 'pc-theme-release'),
        };
    }

    /** "Themes (N)" / "Plugins (N)": the heading of one table, its id the section anchor (`#themes`, `#plugins`). */
    private function renderSection(Tab $section, int $count): void
    {
        /* translators: 1: Themes or Plugins, 2: number of managed items. */
        echo '<h2 id="' . esc_attr($section->value) . '">' . esc_html(sprintf(__('%1$s (%2$d)', 'pc-theme-release'), $section->label(), $count)) . '</h2>';
    }

    /**
     * Every Health & log check, built once per request (autoRollback() asks the filesystem method): the tab's table,
     * its count and the Health box read this one list.
     *
     * @return list<HealthItem>
     */
    private function healthItems(): array
    {
        if (null === $this->healthItems) {
            $this->healthItems = array_merge($this->health->config(), $this->health->cron(), $this->health->itemTokens(), $this->health->autoRollback(), $this->health->webhook(), [$this->health->pluginUpdate()]);
        }

        return $this->healthItems;
    }

    /** The items that need action (critical and recommended): the "Health & log (N)" count and the Health box. */
    private function healthCount(): int
    {
        return count(array_filter($this->healthItems(), static fn (HealthItem $item): bool => $item->isProblem()));
    }

    /** Core admin tabs: plain links, the current one marked for sight and for assistive technology; two with a count. */
    private function renderTabs(Tab $current): void
    {
        echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr(__('ProCoders Release sections', 'pc-theme-release')) . '">';
        foreach (Tab::SCREENS as $tab) {
            $active = $tab === $current;
            $label = $tab->label();
            if (Tab::Items === $tab) {
                /* translators: 1: tab name, 2: number of items. */
                $label = sprintf(__('%1$s (%2$d)', 'pc-theme-release'), $label, count($this->offers->all()));
            } elseif (Tab::Health === $tab) {
                /* translators: 1: tab name, 2: number of items. */
                $label = sprintf(__('%1$s (%2$d)', 'pc-theme-release'), $label, $this->healthCount());
            }
            echo '<a href="' . esc_url($tab->url()) . '" class="' . esc_attr($active ? 'nav-tab nav-tab-active' : 'nav-tab') . '"'
                . ($active ? ' aria-current="page"' : '') . '>' . esc_html($label) . '</a>';
        }
        echo '</nav>';
    }

    private function renderMessage(): void
    {
        $code = MessageCode::tryFrom(self::query('pctr_msg'));
        if (null === $code) {
            return;
        }
        // The reasons come from the stored state, never from the URL.
        $details = [];
        if (in_array($code, [MessageCode::CheckFailed, MessageCode::CheckPartial], true)) {
            $statuses = $this->offers->all();
            $details = ItemStatus::failures($statuses, $this->labels($statuses));
            if ([] === $details) {
                return; // Nothing is failing now (reload after a later success, or a typed URL).
            }
        }
        // The item the answer is about (pctr_theme), else the tab it answers on (an item's answer lands on its own
        // tab), decides whether the text names a theme or a plugin.
        $item = self::query('pctr_' . Action::ITEM_CONTEXT_KEY);
        $type = '' === $item ? null : $this->mappings->typeOf($item);
        if (null === $type) {
            $type = Tab::current()->type();
        }
        // A refused form (Add, Token, Branches; A61, fable review 3 #5): the error is the summary at the top and takes
        // the keyboard focus, so a screen reader announces it and Tab continues into the kept fields. Both tabs.
        if ('error' === $code->level() && in_array(self::query('view'), ['add', TokenSetup::ARG, BranchSetup::ARG], true)) {
            View::errorSummary($code->textFor($type));
            return;
        }
        $text = $code->textFor($type);
        View::notice($code->level(), $text, true, $details);
    }

    /**
     * The item whose inline view $arg (TokenSetup::ARG, BranchSetup::ARG) is open: the arg itself, else the item of a
     * refused save (`view=<arg>`, `pctr_theme`). One lookup for both views (review 3 #10).
     */
    public static function openItem(string $arg): string
    {
        $key = self::query($arg);
        if ('' === $key && $arg === self::query('view')) {
            $key = self::query('pctr_' . Action::ITEM_CONTEXT_KEY);
        }

        return $key;
    }

    /**
     * The name each row shows in bold, by key (e2e fixes 2 #3): the plugin's or theme's name; '' when it is missing on
     * disk, so failures() falls back to the key as the row does.
     *
     * @param array<string, ItemStatus> $statuses
     * @return array<string, string>
     */
    private function labels(array $statuses): array
    {
        $labels = [];
        foreach ($statuses as $key => $status) {
            if ($status->missing) {
                $labels[$key] = '';
                continue;
            }
            $labels[$key] = $status->isPlugin() ? $this->pluginFiles->name($status->mapping->key) : $this->themeFiles->name($status->mapping->key);
        }

        return $labels;
    }

    /** @param list<HealthItem> $items */
    private static function renderCronHint(array $items): void
    {
        if (Health::needsServerCronHint($items)) {
            echo '<p class="description">' . esc_html(Health::serverCronHint()) . '</p>';
        }
    }

    /**
     * Every health and cron check, good ones included, then the recent events.
     *
     * @param list<HealthItem> $items
     */
    private function renderHealth(array $items): void
    {
        echo '<h2>' . esc_html__('Health', 'pc-theme-release') . '</h2>';
        echo '<table class="widefat striped" id="pctr-health"><caption class="screen-reader-text">' . esc_html__('Health checks', 'pc-theme-release') . '</caption><thead><tr>'
            . '<th scope="col">' . esc_html__('Check', 'pc-theme-release') . '</th>'
            . '<th scope="col">' . esc_html__('Status', 'pc-theme-release') . '</th></tr></thead><tbody>';
        foreach ($items as $item) {
            echo '<tr data-code="' . esc_attr($item->code) . '"><td>' . esc_html($item->label) . '</td><td>' . esc_html($item->statusLabel()) . '</td></tr>';
        }
        echo '</tbody></table>';
        self::renderCronHint($items);
        $this->renderLog();
    }

    private function renderHostConfirmation(): void
    {
        $settings = $this->site->settings();
        echo '<h2>' . esc_html__('Confirm this site', 'pc-theme-release') . '</h2>';
        echo '<p>' . esc_html(sprintf(
            /* translators: 1: old host, 2: new host. */
            __('The configuration was saved for %1$s, but this site is %2$s.', 'pc-theme-release'),
            $settings->boundHost,
            (string) wp_parse_url(home_url(), PHP_URL_HOST)
        )) . '</p>';
        View::formStart(Action::ConfirmHost);
        if (! $settings->channelFromConstant) {
            echo '<p>' . esc_html__('Choose the channel again. Stored secrets are deleted and must be entered again for this site.', 'pc-theme-release') . '</p>';
            self::renderChannelRadios(null);
        }
        View::submit(__('Confirm this site', 'pc-theme-release'));
        echo '</form>';
    }

    private function renderChannel(): void
    {
        $settings = $this->site->settings();
        echo '<h2>' . esc_html__('Channel', 'pc-theme-release') . '</h2>';
        View::formStart(Action::SaveSettings);
        echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row">' . esc_html__('Site channel', 'pc-theme-release') . '</th><td>';
        if ($settings->channelFromConstant && null !== $settings->channel) {
            echo '<p><strong>' . esc_html($settings->channel->label()) . '</strong> — ' . esc_html__('set in wp-config.php (PC_THEME_RELEASE_CHANNEL)', 'pc-theme-release') . '</p>';
        } else {
            self::renderChannelRadios($this->site->channel());
        }
        echo '</td></tr>';
        View::textRow('pctr-staging-branch', 'staging_branch', __('Staging branch', 'pc-theme-release'), $settings->stagingBranch, __('Staging takes tags with a suffix (v1.2.3-rc.1) whose commit is in this branch.', 'pc-theme-release'));
        View::textRow('pctr-production-branch', 'production_branch', __('Production branch', 'pc-theme-release'), $settings->productionBranch, __('Production takes tags without a suffix (v1.2.3) whose commit is in this branch.', 'pc-theme-release'));
        echo '</tbody></table>';
        View::submit(__('Save channel', 'pc-theme-release'));
        echo '</form>';
    }

    private static function renderChannelRadios(?Channel $selected): void
    {
        echo '<fieldset><legend class="screen-reader-text">' . esc_html__('Site channel', 'pc-theme-release') . '</legend>';
        foreach (Channel::cases() as $channel) {
            $id = 'pctr-channel-' . $channel->value;
            echo '<label for="' . esc_attr($id) . '"><input type="radio" id="' . esc_attr($id) . '" name="channel" value="' . esc_attr($channel->value) . '"'
                . checked(true, $selected === $channel, false) . ' required> ' . esc_html($channel->label()) . '</label><br>';
        }
        echo '</fieldset>';
    }

    /** The GitHub section of Channel & GitHub: the token, the version check, then the webhook URL, its secret and the generate button. */
    private function renderGitHub(): void
    {
        echo '<h2>' . esc_html__('GitHub token', 'pc-theme-release') . '</h2>';
        $this->renderSecret(SecretKind::Token, Action::SaveToken, Action::DeleteToken, __('Fine-grained personal access token', 'pc-theme-release'));
        $this->renderVersionCheck();
        echo '<h2>' . esc_html__('Webhook', 'pc-theme-release') . '</h2>';
        echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row">' . esc_html__('Payload URL', 'pc-theme-release') . '</th><td><code>'
            . esc_html(rest_url(Keys::REST_NAMESPACE . '/webhook')) . '</code><p class="description">'
            . esc_html__('Content type: application/json. Events: Branch or tag creation, Pushes.', 'pc-theme-release') . '</p></td></tr></tbody></table>';
        $source = $this->secrets->source(SecretKind::WebhookSecret);
        if (SecretSource::None === $source) {
            // Fresh installs never get a global secret: each theme has its own (per-theme secret spec call 5).
            echo '<p>' . esc_html__('Each theme and plugin has its own webhook secret: open Webhook setup… on its row of the Themes & Plugins tab.', 'pc-theme-release') . '</p>';
            return;
        }
        // The global (shared) secret of v1.5 sites, kept while it exists so it can be rotated; deletable once no theme uses it.
        $this->renderSecret(SecretKind::WebhookSecret, Action::SaveWebhookSecret, Action::DeleteWebhookSecret, __('Shared webhook secret', 'pc-theme-release'), ! $this->secrets->globalSecretInUse($this->mappings->repoNames()));
        if (! $source->isConstant()) {
            View::screenFormStart(Action::GenerateWebhookSecret, Tab::Settings);
            View::submit(__('Generate a new webhook secret', 'pc-theme-release'), 'secondary');
            echo '</form>';
        }
    }

    /** The strict version check (strict version check spec C1): one checkbox, its own form and nonce. */
    private function renderVersionCheck(): void
    {
        echo '<h2>' . esc_html__('Version check', 'pc-theme-release') . '</h2>';
        View::formStart(Action::SaveStrictVersion);
        echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row">' . esc_html__('Strict version check', 'pc-theme-release') . '</th><td>'
            . '<label for="pctr-strict-version"><input type="checkbox" id="pctr-strict-version" name="strict_version" value="1"'
            . checked(true, $this->site->settings()->strictVersion, false) . '> ' . esc_html__('Strict version check', 'pc-theme-release') . '</label>'
            . '<p class="description">' . esc_html__('Refuse an update whose Version (a theme\'s style.css, a plugin\'s main file) differs from its tag. Themes and plugins that set the version at build time (a placeholder in the repository) can then never update.', 'pc-theme-release') . '</p>'
            . '</td></tr></tbody></table>';
        View::submit(__('Save version check', 'pc-theme-release'));
        echo '</form>';
    }

    /** One secret's row: where it comes from, and the save/replace and delete forms when the screen may change it. */
    private function renderSecret(SecretKind $kind, Action $save, Action $delete, string $label, bool $deletable = true): void
    {
        $source = $this->secrets->source($kind);
        $id = 'pctr-' . str_replace('_', '-', $kind->value);
        echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row"><label for="' . esc_attr($id) . '">' . esc_html($label) . '</label></th><td>';
        echo '<p>' . esc_html($this->secretState($kind, $source)) . '</p>';
        if (! $source->isConstant()) {
            View::formStart($save);
            echo '<input type="password" class="regular-text" id="' . esc_attr($id) . '" name="' . esc_attr($kind->value) . '" autocomplete="off" spellcheck="false" required> ';
            View::submit(SecretSource::None === $source ? __('Save', 'pc-theme-release') : __('Replace', 'pc-theme-release'), 'secondary', false);
            echo '</form>';
        }
        if (! $source->isConstant() && SecretSource::None !== $source && $deletable) {
            View::formStart($delete);
            View::submit(__('Delete', 'pc-theme-release'), 'link-delete', false);
            echo '</form>';
        }
        echo '</td></tr></tbody></table>';
    }

    private function secretState(SecretKind $kind, SecretSource $source): string
    {
        // Short secrets get no hint: four characters of 16 would give too much away (audit S9).
        $hint = SecretSource::Database === $source ? $this->secrets->hint($kind) : null;

        return match ($source) {
            SecretSource::Constant => __('Set in wp-config.php.', 'pc-theme-release'),
            SecretSource::InvalidConstant => __('Defined in wp-config.php but invalid, so it is not used. Fix it there.', 'pc-theme-release'),
            /* translators: %s: last four characters of the secret. */
            SecretSource::Database => null === $hint ? __('Set.', 'pc-theme-release') : sprintf(__('Set · ends with …%s', 'pc-theme-release'), $hint),
            SecretSource::Undecryptable => __('Stored but cannot be decrypted (salts changed). Enter it again.', 'pc-theme-release'),
            default => __('Not set.', 'pc-theme-release'),
        };
    }

    private function renderLog(): void
    {
        $entries = $this->log->entries();
        if ([] === $entries) {
            echo '<h2>' . esc_html__('Recent events', 'pc-theme-release') . '</h2><p>' . esc_html__('No events yet.', 'pc-theme-release') . '</p>';
            return;
        }
        // `fixed` keeps the table inside a phone's width. Its columns get widths from core's list-table rules (no
        // stylesheet of our own): Time `column-date` 14%, Tag `column-author` 10%, HTTP `column-visible` 8%; Event and
        // Repository share the rest, so an event and its detail no longer wrap in a fifth of the width (e2e fixes #9).
        echo '<h2>' . esc_html__('Recent events', 'pc-theme-release') . '</h2><table class="widefat fixed striped"><thead><tr>'
            . '<th scope="col" class="column-date">' . esc_html__('Time', 'pc-theme-release') . '</th><th scope="col">' . esc_html__('Event', 'pc-theme-release') . '</th>'
            . '<th scope="col">' . esc_html__('Repository', 'pc-theme-release') . '</th><th scope="col" class="column-author">' . esc_html__('Tag', 'pc-theme-release') . '</th>'
            . '<th scope="col" class="column-visible">' . esc_html__('HTTP', 'pc-theme-release') . '</th></tr></thead><tbody>';
        foreach (array_slice($entries, 0, 20) as $entry) {
            echo '<tr><td>' . esc_html(Environment::date('Y-m-d H:i', $entry['time'])) . '</td><td>' . esc_html($entry['event']);
            // The detail (e.g. "plugin main file 1.2.3") is a block inside the Event cell, under the event name.
            if ('' !== $entry['detail']) {
                echo '<div class="description">' . esc_html($entry['detail']) . '</div>';
            }
            echo '</td><td>' . esc_html($entry['repo']) . '</td><td>' . esc_html($entry['tag']) . '</td><td>' . esc_html(0 === $entry['http'] ? '' : (string) $entry['http']) . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    /** Shows a fresh webhook secret once, in this POST response only (plan O10; admin pages send no-store). */
    private function generateSecret(): void
    {
        try {
            $secret = $this->health->rekeyed(fn (): string => $this->secrets->generateWebhookSecret());
        } catch (ValidationError $error) {
            View::notice('error', MessageCode::fromReason($error->reason)->message());
            View::backLink(Tab::Settings, View::backText());
            return;
        }
        View::notice('success', __('New webhook secret generated. The previous secret no longer works.', 'pc-theme-release'));
        echo '<p>' . esc_html__('Copy it into the webhook settings of each GitHub repository now. It is shown only this once.', 'pc-theme-release') . '</p>';
        echo '<p><label for="pctr-new-secret">' . esc_html__('Webhook secret', 'pc-theme-release') . '</label><br>'
            . '<code id="pctr-new-secret" class="pctr-secret">' . esc_html($secret) . '</code></p>';
        View::backLink(Tab::Settings, __('Done', 'pc-theme-release'), true);
    }
}
