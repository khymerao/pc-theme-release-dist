<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Admin;

use ProCoders\ThemeRelease\Domain\Package\Mapping;

/**
 * Theme folder (owner, 2026-12-15): points a managed theme at another installed theme folder, for a site switched to a
 * copy of the theme installed by hand (a zip upload lands in another folder). The repository, its token, its webhook
 * secret and its branches move with it, so nothing changes on GitHub. An inline row opened by "Theme folder…" under
 * the theme's folder name (`folder=` and the theme's folder); themes only.
 */
final class ThemeFolder
{
    /** The display-only query arg that opens the view, and the error view of a refused move (Action::errorView()). */
    public const string ARG = 'folder';

    /** The form field: the stylesheet of the theme folder to move to. */
    public const string FIELD = 'folder';

    /**
     * The installed themes the mapping can move to: every installed theme no mapping holds, by stylesheet, with its
     * name.
     *
     * @param array<string, string> $installed stylesheet => name (Themes::installed())
     * @param array<string, mixed>  $managed   Keyed by the stylesheets that are managed.
     * @return array<string, string> stylesheet => "Name (stylesheet)"
     */
    public static function choices(array $installed, array $managed): array
    {
        $choices = [];
        foreach (array_diff_key($installed, $managed) as $stylesheet => $name) {
            $choices[(string) $stylesheet] = '' !== $name ? sprintf('%s (%s)', $name, $stylesheet) : (string) $stylesheet;
        }
        asort($choices, SORT_NATURAL | SORT_FLAG_CASE);

        return $choices;
    }

    /** The "Theme folder…" link that opens the view. */
    public static function link(Tab $tab, string $key, string $name): string
    {
        /* translators: %s: theme name. */
        return View::rowLink($tab->url([self::ARG => $key]), __('Theme folder…', 'pc-theme-release'), sprintf(__('Theme folder of %s', 'pc-theme-release'), $name));
    }

    /**
     * The view, as the inline row under the theme: what moves and what does not, the folder select, Move and Cancel.
     *
     * @param array<string, string> $choices stylesheet => label (choices()).
     * @param string                $kept    The folder chosen in a refused move.
     */
    public static function renderRow(Tab $tab, Mapping $mapping, string $name, int $colspan, array $choices, string $kept): void
    {
        $id = 'pctr-theme-folder-' . md5($mapping->key);
        echo '<tr class="pctr-inline-row" id="pctr-inline-edit"><td colspan="' . esc_attr((string) $colspan) . '" class="colspanchange">';
        /* translators: %s: theme name. */
        echo '<p><strong>' . esc_html(sprintf(__('Theme folder of %s', 'pc-theme-release'), $name)) . '</strong></p>';
        /* translators: 1: theme folder, 2: owner/repo. */
        echo '<p>' . esc_html(sprintf(__('Now: %1$s, updated from %2$s.', 'pc-theme-release'), $mapping->key, $mapping->repo->full())) . '</p>';
        echo '<p>' . esc_html__('Use this when the site runs a copy of the theme in another folder, for example one uploaded as a zip. The repository, its own token, its webhook secret and its branches move to the chosen folder, so nothing changes on GitHub. The installed tag is recorded again for the new folder, and the old folder is no longer updated. No files are changed and no theme is activated.', 'pc-theme-release') . '</p>';
        if ([] === $choices) {
            echo '<p>' . esc_html__('No other installed theme is free: every installed theme is already managed. Install the theme in another folder first.', 'pc-theme-release') . '</p>';
            echo '<p><a class="button" href="' . esc_url($tab->url()) . '">' . esc_html__('Cancel', 'pc-theme-release') . '</a></p>';
            echo '</td></tr>';
            return;
        }
        View::formStart(Action::ChangeThemeFolder);
        View::hidden('item', $mapping->key);
        echo '<p><label for="' . esc_attr($id) . '">' . esc_html__('Move to the theme folder', 'pc-theme-release') . '</label> ';
        echo '<select id="' . esc_attr($id) . '" name="' . esc_attr(self::FIELD) . '">';
        foreach ($choices as $stylesheet => $label) {
            echo '<option value="' . esc_attr($stylesheet) . '"' . selected($kept, $stylesheet, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></p><p>';
        View::submit(__('Move', 'pc-theme-release'), 'primary', false);
        echo ' <a class="button" href="' . esc_url($tab->url()) . '">' . esc_html__('Cancel', 'pc-theme-release') . '</a></p></form>';
        echo '</td></tr>';
    }
}
