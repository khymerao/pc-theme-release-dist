<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Admin;

use ProCoders\ThemeRelease\Core\Support\Environment;
use ProCoders\ThemeRelease\Core\Support\Keys;
use ProCoders\ThemeRelease\Core\Support\PackageType;
use ProCoders\ThemeRelease\Domain\Release\ChannelRelease;
use ProCoders\ThemeRelease\Domain\Status\ItemStatus;

/**
 * The Change version inline row of a theme or plugin (e2e fixes #4): every tag of the site's channel but the installed
 * one, in a select, sent to the item's confirmation (`view=rollback`). A newer tag is labelled newer, so nothing calls
 * it a rollback; whichever is installed, the item is frozen afterwards. One class for both list tables.
 */
final class ChangeVersion
{
    /** The Change version row action of an item. */
    public static function rowAction(Tab $tab, string $key, string $name): string
    {
        /* translators: %s: theme or plugin name. */
        return View::rowLink($tab->url(['edit' => $key]), __('Change version', 'pc-theme-release'), sprintf(__('Change version of %s', 'pc-theme-release'), $name));
    }

    /** The inline row: a GET form to the item's confirmation, with a Cancel back to its tab. */
    public static function renderRow(Tab $tab, ItemStatus $status, string $name, int $colspan): void
    {
        $key = $status->mapping->key;
        $plugin = PackageType::Plugin === $status->mapping->type;
        // A plain cell (core's padding and type), not core's Quick Edit row: its CSS uppercases, floats and re-pads.
        echo '<tr class="pctr-inline-row" id="pctr-inline-edit"><td colspan="' . esc_attr((string) $colspan) . '" class="colspanchange">';
        echo '<form method="get" action="' . esc_url(Tab::base()) . '">';
        View::hidden('page', Keys::PAGE_SLUG);
        $tab->hiddenFields();
        View::hidden('view', 'rollback');
        View::hidden('item', $key);
        /* translators: %s: theme or plugin name. */
        echo '<p><label for="pctr-inline-tag"><strong>' . esc_html(sprintf(__('Install another version of %s', 'pc-theme-release'), $name)) . '</strong></label><br>'
            . '<select id="pctr-inline-tag" name="tag">';
        // Newer and older targets in two labelled groups (not a suffix on each option: the select must fit a phone).
        $groups = ['newer' => [], 'older' => []];
        foreach ($status->rollbackTargets as $release) {
            $groups[$status->isNewer($release) ? 'newer' : 'older'][] = $release;
        }
        $labels = ['newer' => __('Newer than installed', 'pc-theme-release'), 'older' => __('Older than installed', 'pc-theme-release')];
        foreach ($groups as $group => $releases) {
            if ([] === $releases) {
                continue;
            }
            echo '<optgroup label="' . esc_attr($labels[$group]) . '">';
            foreach ($releases as $release) {
                echo '<option value="' . esc_attr($release->tag) . '">' . esc_html(self::optionLabel($release)) . '</option>';
            }
            echo '</optgroup>';
        }
        echo '</select> ';
        View::submit(__('Review…', 'pc-theme-release'), 'primary', false);
        echo ' <a class="button" href="' . esc_url($tab->url()) . '">' . esc_html__('Cancel', 'pc-theme-release') . '</a></p>'
            . '<p class="description">' . esc_html(
                $plugin
                    ? __('Only tags of this site\'s channel are listed. Installing one of them freezes the plugin until you unfreeze it.', 'pc-theme-release')
                    : __('Only tags of this site\'s channel are listed. Installing one of them freezes the theme until you unfreeze it.', 'pc-theme-release')
            ) . '</p></form></td></tr>';
    }

    /** "tag — sha7 — Y-m-d", the date left out when unknown. */
    public static function optionLabel(ChannelRelease $release): string
    {
        $label = $release->tag . ' — ' . substr($release->sha, 0, 7);

        return null === $release->date ? $label : $label . ' — ' . Environment::date('Y-m-d', $release->date);
    }
}
