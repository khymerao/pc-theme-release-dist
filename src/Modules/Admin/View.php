<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Admin;

use ProCoders\ThemeRelease\Core\Support\PackageType;
use ProCoders\ThemeRelease\Domain\Status\ItemStatus;

/**
 * The few markup patterns the screen repeats, in WordPress core admin classes only.
 */
final class View
{
    /** @param list<string> $details Further lines, one paragraph each. */
    public static function notice(string $type, string $message, bool $dismissible = true, array $details = []): void
    {
        $class = 'notice notice-' . $type . ($dismissible ? ' is-dismissible' : '');
        echo '<div class="' . esc_attr($class) . '"' . ('error' === $type ? ' role="alert"' : '') . '><p>' . esc_html($message) . '</p>';
        foreach ($details as $detail) {
            echo '<p>' . esc_html($detail) . '</p>';
        }
        echo '</div>';
    }

    /**
     * An error notice that receives the focus when the page loads (core's notice markup, focusable, no dismiss): the
     * `autofocus` attribute, no inline script (review #10). `inline` keeps core's common.js from moving it under the
     * heading, which would take the focus away again.
     */
    public static function errorSummary(string $message): void
    {
        echo '<div id="pctr-error-summary" class="notice notice-error inline" role="alert" tabindex="-1" autofocus><p>' . esc_html($message) . '</p></div>';
    }

    /**
     * The webhook delivery alert: one error notice (not dismissible while the failure lasts) listing every failing
     * repository with a link to its webhook on GitHub, then a link to the Health and log tab. Nothing when empty.
     *
     * @param list<array{label: string, link: string}> $alerts
     */
    public static function deliveryAlert(array $alerts): void
    {
        if ([] === $alerts) {
            return;
        }
        echo '<div class="notice notice-error pctr-delivery-alert"><p><strong>' . esc_html__('ProCoders Release:', 'pc-theme-release') . '</strong> '
            . esc_html__('GitHub cannot deliver webhooks to this site, so new tags arrive only with the 12-hour check.', 'pc-theme-release') . '</p><ul>';
        foreach ($alerts as $alert) {
            echo '<li>' . esc_html($alert['label']) . ' <a href="' . esc_url($alert['link']) . '">' . esc_html__('Webhook settings on GitHub', 'pc-theme-release') . '</a></li>';
        }
        echo '</ul><p><a href="' . esc_url(Tab::Health->url()) . '">' . esc_html__('Open Health & log', 'pc-theme-release') . '</a></p></div>';
    }

    /** Opens a POST form to admin-post.php with the action and its nonce (and an id for `form=` buttons). Caller closes it. */
    public static function formStart(Action $action, string $id = ''): void
    {
        echo '<form' . ('' === $id ? '' : ' id="' . esc_attr($id) . '"') . ' method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr($action->value) . '">';
        wp_nonce_field($action->value);
    }

    /** Opens a POST form to the plugin screen itself (on $tab) with the action and its nonce. Caller closes it. */
    public static function screenFormStart(Action $action, Tab $tab): void
    {
        echo '<form method="post" action="' . esc_url($tab->url()) . '">';
        wp_nonce_field($action->value);
        echo '<input type="hidden" name="action" value="' . esc_attr($action->value) . '">';
    }

    public static function hidden(string $name, string $value): void
    {
        echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
    }

    /** The label of every way back to the plugin's screen (spec call M1: the product is "ProCoders Release"). */
    public static function backText(): string
    {
        return __('Back to ProCoders Release', 'pc-theme-release');
    }

    /** "Back to ProCoders Release" (or another label) as a plain link, or as the primary button. */
    public static function backLink(Tab $tab, string $label, bool $button = false): void
    {
        echo '<p><a ' . ($button ? 'class="button button-primary" ' : '') . 'href="' . esc_url($tab->url()) . '">' . esc_html($label) . '</a></p>';
    }

    /**
     * The Cancel of an Add form, after its submit inside `<p class="submit">`: a core secondary button-styled link back
     * to $tab (e2e notes N1: Add theme, Add plugin and Install plugin share it). Returns the markup with its leading space.
     */
    public static function cancel(Tab $tab): string
    {
        return ' <a class="button" href="' . esc_url($tab->url()) . '">' . esc_html__('Cancel', 'pc-theme-release') . '</a>';
    }

    public static function submit(string $label, string $kind = 'primary', bool $wrap = true): void
    {
        $class = match ($kind) {
            'secondary' => 'button',
            'link-delete' => 'button-link button-link-delete',
            default => 'button button-primary',
        };
        $button = '<button type="submit" class="' . esc_attr($class) . '">' . esc_html($label) . '</button>';
        echo $wrap ? '<p class="submit">' . $button . '</p>' : $button; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
    }

    /** A labelled text field row; $placeholder only repeats what $help says (a placeholder is not read as a hint). */
    public static function textRow(string $id, string $name, string $label, string $value, string $help = '', bool $required = false, string $placeholder = ''): void
    {
        echo '<tr><th scope="row"><label for="' . esc_attr($id) . '">' . esc_html($label) . '</label></th><td>'
            . '<input type="text" class="regular-text" id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '"'
            . ('' === $placeholder ? '' : ' placeholder="' . esc_attr($placeholder) . '"')
            . ($required ? ' required' : '') . ' autocomplete="off" spellcheck="false">';
        if ('' !== $help) {
            echo '<p class="description">' . esc_html($help) . '</p>';
        }
        echo '</td></tr>';
    }

    public static function valueRow(string $label, string $value): void
    {
        echo '<tr><th scope="row">' . esc_html($label) . '</th><td>' . esc_html($value) . '</td></tr>';
    }

    /** A second line under a list-table cell value (core's `description` class). */
    public static function note(string $html): string
    {
        return '<br><span class="description">' . $html . '</span>';
    }

    /** A row-action link with an item-specific accessible name. */
    public static function rowLink(string $url, string $label, string $ariaLabel): string
    {
        return '<a href="' . esc_url($url) . '" aria-label="' . esc_attr($ariaLabel) . '">' . esc_html($label) . '</a>';
    }

    public static function formId(Action $action, string $key): string
    {
        // A hash, not a sanitised slug: "acme.old" and "acmeold" (or two non-ASCII slugs) must not share a form id.
        return 'pctr-' . str_replace('_', '-', substr($action->value, 5)) . '-' . md5($key);
    }

    /** An empty POST form (action, nonce, item) that a row-action button submits (shared by both list tables). */
    public static function postForm(Action $action, string $key): string
    {
        ob_start();
        self::formStart($action, self::formId($action, $key));
        self::hidden('item', $key);
        echo '</form>';

        return (string) ob_get_clean();
    }

    /** A row-action button that submits its item's postForm() (the form= attribute: no form nests in the table). */
    public static function formButton(Action $action, string $key, string $label, string $ariaLabel, string $class): string
    {
        return '<button type="submit" form="' . esc_attr(self::formId($action, $key)) . '" class="' . esc_attr($class) . '" aria-label="' . esc_attr($ariaLabel) . '">' . esc_html($label) . '</button>';
    }

    /**
     * Whether this user may install items of this type here (one rule for both tabs, review C5): file modifications
     * allowed, and core's update capability for the type (a super admin always has it).
     */
    public static function installsAllowed(PackageType $type): bool
    {
        return wp_is_file_mod_allowed('pc_theme_release_install') && (current_user_can($type->updateCapability()) || is_super_admin());
    }

    public static function installsDisabledText(PackageType $type): string
    {
        return PackageType::Plugin === $type
            ? __('Updates and rollbacks are disabled: file modifications are not allowed on this site (DISALLOW_FILE_MODS) or your role cannot update plugins.', 'pc-theme-release')
            : __('Updates and rollbacks are disabled: file modifications are not allowed on this site (DISALLOW_FILE_MODS) or your role cannot update themes.', 'pc-theme-release');
    }

    /**
     * The recovery buttons a theme or plugin row offers, in this order: Offer again, then Check again.
     * The conditions are ItemStatus::offersAgain() and ItemStatus::checksAgain(), for both tabs.
     *
     * @return list<Action>
     */
    public static function recoveryActions(ItemStatus $status): array
    {
        $actions = [];
        if ($status->offersAgain()) {
            $actions[] = Action::OfferAgain;
        }
        if ($status->checksAgain()) {
            $actions[] = Action::CheckAgain;
        }

        return $actions;
    }

    /**
     * The page-level buttons of the Themes & Plugins list view, in the right of the summary's dark band (owner,
     * 2026-12-09): "Add theme" and "Add plugin" (links to the add views; one whose URL is '' is left out) as core
     * `button`s, then "Check now" as the one `button-primary`, inside its own POST form (action and nonce; it answers
     * on Themes & Plugins). assets/summary.css recolours them for the band; without it they are core buttons.
     *
     * @param list<array{0: string, 1: string}> $adds URL and label of each Add action
     */
    public static function summaryActions(array $adds): void
    {
        echo '<div class="pctr-summary-actions">';
        foreach ($adds as [$url, $label]) {
            if ('' !== $url) {
                echo '<a href="' . esc_url($url) . '" class="button">' . esc_html($label) . '</a> ';
            }
        }
        self::formStart(Action::CheckNow, 'pctr-check-now');
        echo '<button type="submit" class="button button-primary">' . esc_html__('Check now', 'pc-theme-release') . '</button></form></div>';
    }
}
