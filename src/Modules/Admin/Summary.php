<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Admin;

use ProCoders\ThemeRelease\Core\Config\SiteContext;
use ProCoders\ThemeRelease\Core\Security\SecretKind;
use ProCoders\ThemeRelease\Core\Security\Secrets;
use ProCoders\ThemeRelease\Core\Security\SecretSource;
use ProCoders\ThemeRelease\Core\Support\Environment;
use ProCoders\ThemeRelease\Domain\Release\DeliveryStatus;
use ProCoders\ThemeRelease\Domain\Status\DeliveryHealth;
use ProCoders\ThemeRelease\Domain\Status\Health;
use ProCoders\ThemeRelease\Domain\Status\HealthItem;
use ProCoders\ThemeRelease\Domain\Status\ItemStatus;
use ProCoders\ThemeRelease\Domain\Status\Offers;

/**
 * The summary panel above the Themes & Plugins tables: the brand band with the Site channel area and the page-level
 * buttons, then the GitHub token, Health and Webhook delivery columns. Built and placed by Screen.
 */
final class Summary
{
    /** Health codes shown in the Site channel and GitHub token areas of the summary; the rest of config() and cron() go to Health. */
    private const array CHANNEL_CODES = ['channel_missing', 'channel_constant_invalid', 'host_changed'];
    private const array TOKEN_CODES = ['token_constant_invalid', 'token_undecryptable', 'token_not_fine_grained', 'token_expiring', 'rate_limited'];
    private const array SECRET_CODES = ['webhook_secret_constant_invalid', 'webhook_secret_missing'];

    /** @var list<HealthItem> */
    private array $healthItems = [];

    public function __construct(
        private readonly SiteContext $site,
        private readonly Secrets $secrets,
        private readonly Offers $offers,
        private readonly Health $health,
        private readonly ThemesTab $themes,
    ) {
    }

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
     *
     * @param list<HealthItem> $healthItems Every Health & log check of this request (Screen builds it once).
     */
    public function render(array $healthItems): void
    {
        $this->healthItems = $healthItems;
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
        $expiring = count(array_filter($this->healthItems, static fn (HealthItem $item): bool => 'item_token_expiring' === $item->code));
        if ($expiring > 0) {
            /* translators: %d: number of item tokens. */
            $lines[] = esc_html(sprintf(_n('%d item token expires soon or has expired.', '%d item tokens expire soon or have expired.', $expiring, 'pc-theme-release'), $expiring));
        }
        self::summaryArea(__('GitHub token', 'pc-theme-release'), $lines, Tab::GitHub->anchored(), __('GitHub settings', 'pc-theme-release'), 'dashicons-admin-network');
    }

    /** @param list<HealthItem> $problems The config and cron problems no other row shows. */
    private function renderHealthArea(array $problems): void
    {
        $count = count(array_filter($this->healthItems, static fn (HealthItem $item): bool => $item->isProblem()));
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
        $result = $this->health->delivery()->deliveryGroups();
        $groups = $result['groups'];
        $lines = [];
        if ([] !== $groups) {
            $lines[] = '<strong>' . esc_html(self::groupLabel(DeliveryHealth::headline($groups))) . '</strong>';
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
        $missing = isset($groups[DeliveryHealth::GROUP_NOT_SET_UP]) ? $this->firstWithoutSecret() : null;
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
            DeliveryHealth::GROUP_NOT_SET_UP => __('Not set up', 'pc-theme-release'),
            DeliveryHealth::GROUP_NOT_CHECKED => __('Not checked', 'pc-theme-release'),
            default => __('Received', 'pc-theme-release'),
        };
    }

    public function secretState(SecretKind $kind, SecretSource $source): string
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
}
