<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Admin;

use ProCoders\ThemeRelease\Core\Security\SecretKind;
use ProCoders\ThemeRelease\Core\Security\Secrets;
use ProCoders\ThemeRelease\Core\Security\SecretSource;
use ProCoders\ThemeRelease\Core\Support\Keys;
use ProCoders\ThemeRelease\Core\Support\PackageType;
use ProCoders\ThemeRelease\Domain\Release\StateStore;
use ProCoders\ThemeRelease\Domain\Status\Health;
use ProCoders\ThemeRelease\Domain\Status\ItemStatus;

/**
 * The Webhook setup flow of a theme or plugin row (per-theme secret spec calls 1, 2, 5, 6; e2e fixes #1): which rows
 * link to it, each item's secret state, the secret shown once, and the inline panel itself: numbered steps (secret,
 * open GitHub, fill in GitHub's form, add the webhook). One class for both list tables, so themes and plugins share one flow.
 */
final class WebhookSetup
{
    /** Webhook secret states of an item's panel. */
    public const string SECRET_OWN = 'own';
    public const string SECRET_UNDECRYPTABLE = 'undecryptable';
    public const string SECRET_SHARED = 'shared';
    public const string SECRET_NONE = 'none';
    public const string SECRET_CONSTANT = 'constant';
    public const string SECRET_CONSTANT_INVALID = 'constant_invalid';
    /** Suffix of a state whose secret cannot be stored here (weak salts). */
    public const string WEAK_SALTS = '_weak';

    public function __construct(
        private readonly Secrets $secrets,
        private readonly StateStore $state,
        private readonly Health $health,
    ) {
    }

    /**
     * The webhook secret state of every item's panel: the wp-config constant (valid or not) for all; else the item's
     * own secret, the shared global one, or none.
     *
     * @param array<string, ItemStatus> $statuses
     * @return array<string, string> key => SECRET_* state (with WEAK_SALTS when nothing can be stored)
     */
    public function states(array $statuses): array
    {
        $source = $this->secrets->source(SecretKind::WebhookSecret);
        // Only a shared secret that can be read counts: a stored one that no longer decrypts (salts changed) is none.
        $global = $source->isUsable();
        $states = [];
        foreach ($statuses as $key => $status) {
            if ($source->isConstant()) {
                $states[$key] = SecretSource::Constant === $source ? self::SECRET_CONSTANT : self::SECRET_CONSTANT_INVALID;
                continue;
            }
            $own = $this->secrets->itemSecretState((string) $key, $status->mapping->repo->full());
            $state = match ($own) {
                SecretSource::Database => self::SECRET_OWN,
                SecretSource::Undecryptable => self::SECRET_UNDECRYPTABLE,
                default => $global ? self::SECRET_SHARED : self::SECRET_NONE,
            };
            // Nothing can be stored with weak salts: the panel says so instead of offering a button.
            $states[$key] = self::SECRET_OWN !== $state && ! $this->secrets->canStore() ? $state . self::WEAK_SALTS : $state;
        }

        return $states;
    }

    /**
     * The items whose row offers "Webhook setup…" in the Themes table: no hook of this site is known yet (the stored
     * outcome counts, not its 48-hour display age), or the item has no secret of its own (unless the constant
     * verifies all). The Plugins table follows the same rule.
     *
     * @param array<string, ItemStatus> $statuses
     * @param array<string, string>      $states
     * @return list<string> keys
     */
    public function links(array $statuses, array $states): array
    {
        $links = [];
        foreach ($statuses as $key => $status) {
            $stored = $this->state->delivery($status->mapping->repo);
            $hookKnown = null !== $stored && $stored->knowsHook();
            $state = $states[$key] ?? '';
            $ownOrConstant = in_array($state, [self::SECRET_OWN, self::SECRET_CONSTANT, self::SECRET_CONSTANT_INVALID], true);
            if (! $hookKnown || ! $ownOrConstant) {
                $links[] = (string) $key;
            }
        }

        return $links;
    }

    /**
     * The time of the last valid signed delivery each item's panel shows (0: none), by the one rule of the summary card
     * (Health::itemDelivery(), e2e notes N2).
     *
     * @param array<string, ItemStatus> $statuses
     * @return array<string, int> key => receive time
     */
    public function received(array $statuses): array
    {
        $times = [];
        foreach ($statuses as $key => $status) {
            $times[(string) $key] = $this->health->itemDelivery($status->mapping)[1];
        }

        return $times;
    }

    /**
     * The secret generated for this user that waits to be shown once, and its item; at most one is taken (and so
     * deleted) per page, the one whose panel this page opens.
     *
     * @param array<string, ItemStatus> $statuses
     * @return array{0: string, 1: string} key, secret ('' and '' when none)
     */
    public function shown(array $statuses): array
    {
        $user = get_current_user_id();
        foreach ($statuses as $key => $status) {
            $secret = $this->secrets->takeForDisplay($user, (string) $key, $status->mapping->repo->full());
            if (null !== $secret) {
                return [(string) $key, $secret];
            }
        }

        return ['', ''];
    }

    /**
     * The panel, as the inline row under the item: four numbered steps in the order the admin works (webhook setup
     * steps spec): 1. the item's secret here (generated, shown once, copied); 2. the link that opens GitHub's Add
     * webhook page in a new tab (only once a working secret exists); 3. what to fill in on that page, in GitHub's
     * order; 4. GitHub's Add webhook button and its ping. Then Close, a secondary `button` like the other panels' Cancel
     * (owner). The only submit buttons are the secret's own POST forms; the GitHub link is a plain link.
     * Copy buttons appear only with JavaScript; the read-only fields can always be selected and copied by hand.
     */
    public static function renderRow(Tab $tab, ItemStatus $status, string $name, int $colspan, string $state, string $shown, bool $confirm, int $receivedAt): void
    {
        $mapping = $status->mapping;
        $ready = self::hasWorkingSecret($state, $shown);
        echo '<tr class="pctr-inline-row" id="pctr-inline-edit"><td colspan="' . esc_attr((string) $colspan) . '" class="colspanchange">';
        /* translators: %s: theme or plugin name. */
        echo '<p><strong>' . esc_html(sprintf(__('Webhook setup for %s', 'pc-theme-release'), $name)) . '</strong></p>'
            . '<p>' . esc_html__('Follow the steps in order: step 1 here, steps 2 to 4 on GitHub. Only an owner or admin of the repository can add a webhook.', 'pc-theme-release') . '</p>'
            . '<ol class="pctr-steps">';

        // 1. The secret, here.
        echo '<li><p><strong>' . ('' === $shown ? esc_html__('Secret', 'pc-theme-release') : '<label for="pctr-item-secret">' . esc_html__('Secret', 'pc-theme-release') . '</label>') . '</strong></p>';
        self::renderSecretCell($tab, $mapping->type, $mapping->key, $state, $shown, $confirm);
        echo '</li>';

        // 2. Open GitHub: a link, styled as one, never as a button; it says it opens a new tab (WCAG technique G201).
        $waiting = __('Waiting for step 1: there is no working secret yet.', 'pc-theme-release');
        echo '<li><p><strong>' . esc_html__('Open GitHub', 'pc-theme-release') . '</strong></p>';
        if ($ready) {
            echo '<p><a href="' . esc_url(Health::hooksPage($mapping->repo) . '/new') . '" target="_blank" rel="noopener">'
                . esc_html__('Open GitHub: Add webhook', 'pc-theme-release') . '<span aria-hidden="true"> ↗</span>'
                . '<span class="screen-reader-text"> ' . esc_html__('(opens in a new tab)', 'pc-theme-release') . '</span></a></p>'
                . '<p class="description">' . esc_html__('The repository\'s Settings → Webhooks → Add webhook page opens in a new tab; keep this one open.', 'pc-theme-release') . '</p>';
        } else {
            echo '<p class="description">' . esc_html($waiting) . '</p>';
        }
        echo '</li>';

        // 3. GitHub's form, in its own order.
        echo '<li><p><strong>' . esc_html__('Fill in GitHub\'s form', 'pc-theme-release') . '</strong></p>'
            . '<table class="form-table" role="presentation"><tbody><tr><th scope="row"><label for="pctr-payload-url">' . esc_html__('Payload URL', 'pc-theme-release') . '</label></th><td>';
        self::renderCopyField('pctr-payload-url', rest_url(Keys::REST_NAMESPACE . '/webhook'), __('Copy payload URL', 'pc-theme-release'));
        echo '</td></tr><tr><th scope="row">' . esc_html__('Content type', 'pc-theme-release') . '</th><td><code>application/json</code></td></tr>'
            . '<tr><th scope="row">' . esc_html__('Secret', 'pc-theme-release') . '</th><td>' . esc_html($ready ? self::secretSourceText($mapping->type, $state, $shown) : $waiting) . '</td></tr>'
            . '<tr><th scope="row">' . esc_html__('Events', 'pc-theme-release') . '</th><td>'
            . esc_html__('Choose "Let me select individual events", then tick Branch or tag creation and Pushes.', 'pc-theme-release') . '</td></tr></tbody></table></li>';

        // 4. Add it on GitHub.
        echo '<li><p><strong>' . esc_html__('Add the webhook', 'pc-theme-release') . '</strong></p>'
            . '<p>' . esc_html__('Keep Active ticked and press Add webhook at the bottom of GitHub\'s form. GitHub then sends a ping to this site; the Health & log tab shows whether its deliveries arrive.', 'pc-theme-release') . '</p>'
            . (0 < $receivedAt ? '<p>' . esc_html(Screen::lastReceivedText($receivedAt)) . '.</p>' : '') . '</li>'
            . '</ol><p><a class="button" href="' . esc_url($tab->url()) . '">' . esc_html__('Close', 'pc-theme-release') . '</a></p></td></tr>';
        self::renderCopyScript();
    }

    /** A secret GitHub can be given: shown now, the item's own, the shared one, or a valid wp-config constant. */
    private static function hasWorkingSecret(string $state, string $shown): bool
    {
        return '' !== $shown || in_array(self::baseState($state), [self::SECRET_OWN, self::SECRET_SHARED, self::SECRET_CONSTANT], true);
    }

    /** Step 3's Secret row: where the secret to paste comes from. */
    private static function secretSourceText(PackageType $type, string $state, string $shown): string
    {
        if ('' !== $shown) {
            return __('Paste the secret from step 1.', 'pc-theme-release');
        }

        return match (self::baseState($state)) {
            self::SECRET_SHARED => __('Paste the shared secret from the Channel & GitHub tab.', 'pc-theme-release'),
            self::SECRET_CONSTANT => __('Paste the value of PC_THEME_RELEASE_WEBHOOK_SECRET from wp-config.php.', 'pc-theme-release'),
            default => PackageType::Plugin === $type
                ? __('Paste this plugin\'s secret, copied when it was generated. Lost it? Generate a new one in step 1.', 'pc-theme-release')
                : __('Paste this theme\'s secret, copied when it was generated. Lost it? Generate a new one in step 1.', 'pc-theme-release'),
        };
    }

    private static function baseState(string $state): string
    {
        return str_ends_with($state, self::WEAK_SALTS) ? substr($state, 0, -strlen(self::WEAK_SALTS)) : $state;
    }

    /** The secret line of the panel for the item's state; the confirm step when `confirm=1` asks to replace it. */
    private static function renderSecretCell(Tab $tab, PackageType $type, string $key, string $state, string $shown, bool $confirm): void
    {
        if ('' !== $shown) {
            self::renderCopyField('pctr-item-secret', $shown, __('Copy secret', 'pc-theme-release'));
            echo '<p class="description">' . esc_html__('Shown only this once: copy it now, you paste it on GitHub in step 3. If it is lost, generate a new one.', 'pc-theme-release') . '</p>';
            return;
        }
        $weak = str_ends_with($state, self::WEAK_SALTS);
        $state = self::baseState($state);
        $plugin = PackageType::Plugin === $type;
        $text = match ($state) {
            self::SECRET_OWN => __('Secret set.', 'pc-theme-release'),
            self::SECRET_UNDECRYPTABLE => __('Stored but cannot be decrypted (salts changed). Generate a new one and edit the webhook on GitHub.', 'pc-theme-release'),
            self::SECRET_SHARED => $plugin
                ? __('Shared secret (the global one from the Channel & GitHub tab). Give this plugin its own secret, then edit the webhook on GitHub: the shared secret no longer works for this plugin after that.', 'pc-theme-release')
                : __('Shared secret (the global one from the Channel & GitHub tab). Give this theme its own secret, then edit the webhook on GitHub: the shared secret no longer works for this theme after that.', 'pc-theme-release'),
            self::SECRET_CONSTANT => __('The secret comes from wp-config.php (PC_THEME_RELEASE_WEBHOOK_SECRET); every theme and plugin uses it.', 'pc-theme-release'),
            self::SECRET_CONSTANT_INVALID => __('PC_THEME_RELEASE_WEBHOOK_SECRET in wp-config.php is invalid, so every delivery is refused. Fix it there.', 'pc-theme-release'),
            default => __('No webhook secret yet.', 'pc-theme-release'),
        };
        echo '<p>' . esc_html($text) . '</p>';
        if (in_array($state, [self::SECRET_CONSTANT, self::SECRET_CONSTANT_INVALID], true)) {
            return;
        }
        if ($weak) {
            echo '<p class="description">' . esc_html__('A secret cannot be stored here: AUTH_KEY / SECURE_AUTH_KEY in wp-config.php are missing or weak. Define PC_THEME_RELEASE_WEBHOOK_SECRET in wp-config.php instead.', 'pc-theme-release') . '</p>';
            return;
        }
        if (self::SECRET_NONE === $state) {
            self::renderGenerateForm($key, __('Generate secret', 'pc-theme-release'));
            return;
        }
        $label = self::SECRET_SHARED === $state ? __('Generate own secret', 'pc-theme-release') : __('Generate new secret', 'pc-theme-release');
        if (! $confirm) {
            echo '<p><a href="' . esc_url($tab->url(['webhook' => $key, 'confirm' => '1'])) . '">' . esc_html($label . '…') . '</a></p>';
            if (in_array($state, [self::SECRET_OWN, self::SECRET_UNDECRYPTABLE], true)) {
                self::renderDeleteForm($key, $plugin);
            }
            return;
        }
        echo '<div class="notice notice-warning inline"><p>' . esc_html(
            $plugin
                ? __('This replaces the secret of this plugin. Deliveries from GitHub are refused until you edit the webhook on GitHub and paste the new secret.', 'pc-theme-release')
                : __('This replaces the secret of this theme. Deliveries from GitHub are refused until you edit the webhook on GitHub and paste the new secret.', 'pc-theme-release')
        ) . '</p></div>';
        self::renderGenerateForm($key, $label, $tab->url(['webhook' => $key]));
    }

    /** One POST button for the item's Generate action, with an optional Cancel link back to the panel. */
    private static function renderGenerateForm(string $key, string $label, string $cancel = ''): void
    {
        View::formStart(Action::GenerateItemSecret);
        View::hidden('item', $key);
        echo '<p>';
        View::submit($label, 'secondary', false);
        if ('' !== $cancel) {
            echo ' <a class="button" href="' . esc_url($cancel) . '">' . esc_html__('Cancel', 'pc-theme-release') . '</a>';
        }
        echo '</p></form>';
    }

    /** Delete the item's own secret (e2e fixes #1): deliveries then use the shared secret, or are refused without one. */
    private static function renderDeleteForm(string $key, bool $plugin): void
    {
        View::formStart(Action::DeleteItemSecret);
        View::hidden('item', $key);
        echo '<p>';
        View::submit(__('Delete secret', 'pc-theme-release'), 'link-delete', false);
        echo '</p><p class="description">' . esc_html(
            $plugin
                ? __('Deleting it makes this plugin use the shared secret from the Channel & GitHub tab; without one, its deliveries are refused.', 'pc-theme-release')
                : __('Deleting it makes this theme use the shared secret from the Channel & GitHub tab; without one, its deliveries are refused.', 'pc-theme-release')
        ) . '</p></form>';
    }

    /**
     * A read-only field sized to its value with its Copy button on the same line (the button is hidden until the
     * script below shows it), and a status line next to the button that announces the result of that copy.
     */
    private static function renderCopyField(string $id, string $value, string $copyLabel): void
    {
        echo '<input type="text" class="code" id="' . esc_attr($id) . '" value="' . esc_attr($value) . '" size="' . esc_attr((string) max(20, strlen($value) + 2)) . '" readonly autocomplete="off" spellcheck="false"> '
            . '<button type="button" class="button" data-pctr-copy="' . esc_attr($id) . '" aria-label="' . esc_attr($copyLabel) . '" hidden>' . esc_html__('Copy', 'pc-theme-release') . '</button> '
            . '<span id="' . esc_attr($id . '-status') . '" class="description" role="status" aria-live="polite"></span>';
    }

    /**
     * Copy with the Clipboard API where the page is a secure context; else (plain http, or a refusal) the field's text
     * is selected so Ctrl+C / Cmd+C copies it. The result shows on the button ("Copied" for two seconds) and is
     * announced in that field's own status line.
     */
    private static function renderCopyScript(): void
    {
        $copied = wp_json_encode(__('Copied.', 'pc-theme-release'));
        $label = wp_json_encode(__('Copied', 'pc-theme-release'));
        $manual = wp_json_encode(__('Selected: press Ctrl+C (Cmd+C on a Mac) to copy.', 'pc-theme-release'));
        echo '<script>(function(){var done=' . $copied . ',label=' . $label . ',manual=' . $manual . ';' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-encoded fixed strings.
            . 'document.querySelectorAll("[data-pctr-copy]").forEach(function(b){var id=b.getAttribute("data-pctr-copy"),text=b.textContent;b.hidden=false;b.addEventListener("click",function(){'
            . 'var f=document.getElementById(id),s=document.getElementById(id+"-status");'
            . 'function sel(){f.focus();f.select();s.textContent=manual;}'
            . 'function ok(){s.textContent=done;b.textContent=label;setTimeout(function(){b.textContent=text;s.textContent="";},2000);}'
            . 'if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(f.value).then(ok,sel);}else{sel();}'
            . '});});})();</script>';
    }
}
