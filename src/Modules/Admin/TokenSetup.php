<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Admin;

use ProCoders\ThemeRelease\Core\Support\PackageType;

/**
 * The own-token view of a theme or a plugin (spec D4, e2e fixes #10), one implementation for both tables, as
 * WebhookSetup is for the webhook: the row shows only a short status and a "Token…" link (`token=<key>`); the link
 * opens this inline row with the form, Save or Replace, Remove (back to the shared token) and Cancel.
 *
 * Which token an item uses (the same order for both types, Domain\Release\Tokens::ref()): its own token when one is
 * saved for it, else the shared token (wp-config.php constant, else the one saved on the Channel & GitHub tab). An item with an
 * own token never falls back to the shared one: when the own token fails or the site address changed, its row says so.
 */
final class TokenSetup
{
    /** The display-only query arg that opens the view, and the error view of a refused save (Action::errorView()). */
    public const string ARG = 'token';

    /** The short status of the row: "Shared token", "Own token ••••abcd" or "Own token (enter it again)". */
    public static function statusText(bool $own, ?string $hint): string
    {
        if (! $own) {
            return __('Shared token', 'pc-theme-release');
        }
        if (null === $hint) {
            return __('Own token (enter it again)', 'pc-theme-release');
        }

        /* translators: %s: last four characters of the token */
        return sprintf(__('Own token ••••%s', 'pc-theme-release'), $hint);
    }

    /** The "Token…" link that opens the view. */
    public static function link(Tab $tab, string $key, string $name): string
    {
        /* translators: %s: theme or plugin name. */
        return View::rowLink($tab->url([self::ARG => $key]), __('Token…', 'pc-theme-release'), sprintf(__('Token for %s', 'pc-theme-release'), $name));
    }

    /** The view, as the inline row under the item: status, form, Remove when an own token is set, Cancel. */
    public static function renderRow(Tab $tab, PackageType $type, string $key, string $name, int $colspan, bool $own, ?string $hint): void
    {
        $plugin = PackageType::Plugin === $type;
        $id = 'pctr-item-token-' . md5($key);
        echo '<tr class="pctr-inline-row" id="pctr-inline-edit"><td colspan="' . esc_attr((string) $colspan) . '" class="colspanchange">';
        /* translators: %s: theme or plugin name. */
        echo '<p><strong>' . esc_html(sprintf(__('Token for %s', 'pc-theme-release'), $name)) . '</strong></p>';
        echo '<p>' . esc_html(
            $plugin
                ? __('Optional: a fine-grained token (github_pat_…) for this plugin\'s repository only, with Contents: Read-only on it. Without one, the plugin uses the shared token from the Channel & GitHub tab. With one, it uses only its own: if that token fails, the row says so and the shared token is not tried.', 'pc-theme-release')
                : __('Optional: a fine-grained token (github_pat_…) for this theme\'s repository only, with Contents: Read-only on it. Without one, the theme uses the shared token from the Channel & GitHub tab. With one, it uses only its own: if that token fails, the row says so and the shared token is not tried.', 'pc-theme-release')
        ) . '</p>';
        /* translators: %s: Shared token, or Own token and its last characters. */
        echo '<p>' . esc_html(sprintf(__('Now: %s', 'pc-theme-release'), self::statusText($own, $hint))) . '</p>';
        View::formStart(Action::SaveItemToken);
        View::hidden('item', $key);
        echo '<p><label for="' . esc_attr($id) . '">' . esc_html__('Own token', 'pc-theme-release') . '</label><br>'
            . '<input type="password" id="' . esc_attr($id) . '" name="item_token" maxlength="255" autocomplete="off" spellcheck="false" class="regular-text" required> ';
        View::submit($own ? __('Replace token', 'pc-theme-release') : __('Save token', 'pc-theme-release'), 'primary', false);
        echo ' <a class="button" href="' . esc_url($tab->url()) . '">' . esc_html__('Cancel', 'pc-theme-release') . '</a></p></form>';
        if ($own) {
            View::formStart(Action::DeleteItemToken);
            View::hidden('item', $key);
            echo '<p>';
            View::submit(__('Remove token', 'pc-theme-release'), 'link-delete', false);
            echo '</p><p class="description">' . esc_html(
                $plugin
                    ? __('Removing it makes the plugin use the shared token again.', 'pc-theme-release')
                    : __('Removing it makes the theme use the shared token again.', 'pc-theme-release')
            ) . '</p></form>';
        }
        echo '</td></tr>';
    }
}
