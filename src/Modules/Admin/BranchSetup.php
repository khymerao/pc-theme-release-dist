<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Admin;

use ProCoders\ThemeRelease\Core\Config\Channel;
use ProCoders\ThemeRelease\Core\Config\Settings;
use ProCoders\ThemeRelease\Core\Support\ValidationError;
use ProCoders\ThemeRelease\Domain\Package\BranchOverrides;
use ProCoders\ThemeRelease\Domain\Package\Mapping;

/**
 * The two branch fields of a theme or a plugin (item channel branches spec D2, M2), one implementation for both
 * tables and every form: the fields of Add theme, Add plugin and Install plugin, and the edit view, an inline row
 * opened by "Branches…" on the Repository cell's branch line (`branches=<key>`). An empty field means the site's branch
 * for that channel; the placeholder and the description both name it (the placeholder alone is not read as a hint).
 */
final class BranchSetup
{
    /** The display-only query arg that opens the edit view, and the error view of a refused save. */
    public const string ARG = 'branches';

    /** The form fields and the kept-input keys of a refusal. */
    public const string STAGING = 'branch_staging';
    public const string PRODUCTION = 'branch_production';

    /**
     * The typed values of a refused form on $view (`branches`: the edit view; `add`: the add forms), from
     * `pctr_branch_staging` and `pctr_branch_production`; null when the page is not that view.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function kept(string $view = self::ARG): ?array
    {
        if ($view !== Screen::query('view')) {
            return null;
        }

        return [Screen::query('pctr_' . self::STAGING), Screen::query('pctr_' . self::PRODUCTION)];
    }

    /**
     * The two fields of a submitted form. A form of an older page that still posts one `branch` field sets both.
     *
     * @throws ValidationError invalid_branch
     */
    public static function fromInput(Input $input): BranchOverrides
    {
        $staging = $input->text(self::STAGING);
        $production = $input->text(self::PRODUCTION);
        if ('' === $staging && '' === $production && '' !== $input->text('branch')) {
            return BranchOverrides::fromInput($input->text('branch'), $input->text('branch'));
        }

        return BranchOverrides::fromInput($staging, $production);
    }

    /**
     * The two `form-table` rows: "Staging branch (optional)" and "Production branch (optional)", each with the site's
     * branch as placeholder and a description naming it. $idPrefix keeps the ids unique on a page with two forms.
     */
    public static function formRows(string $idPrefix, Settings $settings, string $staging, string $production): void
    {
        foreach ([Channel::Staging, Channel::Production] as $channel) {
            $site = $settings->branchFor($channel);
            $staged = Channel::Staging === $channel;
            View::textRow(
                $idPrefix . ($staged ? '-staging' : '-production'),
                $staged ? self::STAGING : self::PRODUCTION,
                $staged ? __('Staging branch (optional)', 'pc-theme-release') : __('Production branch (optional)', 'pc-theme-release'),
                $staged ? $staging : $production,
                $staged
                    /* translators: %s: the site's staging branch. */
                    ? sprintf(__('Empty: the site\'s staging branch (%s).', 'pc-theme-release'), $site)
                    /* translators: %s: the site's production branch. */
                    : sprintf(__('Empty: the site\'s production branch (%s).', 'pc-theme-release'), $site),
                false,
                $site,
            );
        }
    }

    /** The "Branches…" link that opens the edit view. */
    public static function link(Tab $tab, string $key, string $name): string
    {
        /* translators: %s: theme or plugin name. */
        return View::rowLink($tab->url([self::ARG => $key]), __('Branches…', 'pc-theme-release'), sprintf(__('Branches for %s', 'pc-theme-release'), $name));
    }

    /**
     * The Repository cell's branch line (M2): the current channel's branch, "(override)" when this item's field for
     * that channel is set, else "(site default)", then Branches…. With no channel set nothing is in force: only the link.
     */
    public static function cellLine(Tab $tab, Mapping $mapping, ?Channel $channel, string $branch, string $name): string
    {
        $parts = [];
        if (null !== $channel && '' !== $branch) {
            $parts[] = esc_html(
                '' !== $mapping->branches->forChannel($channel)
                    /* translators: %s: branch. */
                    ? sprintf(__('branch: %s (override)', 'pc-theme-release'), $branch)
                    /* translators: %s: branch. */
                    : sprintf(__('branch: %s (site default)', 'pc-theme-release'), $branch)
            );
        }
        $parts[] = self::link($tab, $mapping->key, $name);

        return View::note(implode(' · ', $parts));
    }

    /**
     * The edit view, as the inline row under the item: the two fields with the stored values (or the typed values of
     * a refused save), Save branches and Cancel.
     *
     * @param array{0: string, 1: string}|null $kept The typed values of a refused save.
     */
    public static function renderRow(Tab $tab, Mapping $mapping, string $name, int $colspan, Settings $settings, ?array $kept): void
    {
        echo '<tr class="pctr-inline-row" id="pctr-inline-edit"><td colspan="' . esc_attr((string) $colspan) . '" class="colspanchange">';
        /* translators: %s: theme or plugin name. */
        echo '<p><strong>' . esc_html(sprintf(__('Branches for %s', 'pc-theme-release'), $name)) . '</strong></p>';
        echo '<p>' . esc_html__('Only tags whose commit is in the branch of the site\'s channel are offered: staging takes tags with a suffix (v1.2.3-rc.1), production takes v1.2.3. Set a branch here when this repository releases from another branch than the site\'s.', 'pc-theme-release') . '</p>';
        View::formStart(Action::SaveItemBranches);
        View::hidden('item', $mapping->key);
        echo '<table class="form-table" role="presentation"><tbody>';
        self::formRows('pctr-item-branch', $settings, $kept[0] ?? $mapping->branches->staging, $kept[1] ?? $mapping->branches->production);
        echo '</tbody></table><p>';
        View::submit(__('Save branches', 'pc-theme-release'), 'primary', false);
        echo ' <a class="button" href="' . esc_url($tab->url()) . '">' . esc_html__('Cancel', 'pc-theme-release') . '</a></p></form>';
        echo '</td></tr>';
    }
}
