<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Admin;

use ProCoders\ThemeRelease\Core\Config\SiteContext;
use ProCoders\ThemeRelease\Domain\Status\Offers;
use ProCoders\ThemeRelease\Domain\Status\ItemStatus;
use ProCoders\ThemeRelease\Core\Support\PackageType;
use ProCoders\ThemeRelease\Domain\Package\Themes;
use ProCoders\ThemeRelease\Domain\Release\Tokens;

/**
 * The Themes tab: the managed-themes list table and the Add theme sub-view. The rollback / switch confirmation a
 * theme or plugin row leads to is ConfirmationView.
 */
final class ThemesTab
{
    public function __construct(
        private readonly Offers $offers,
        private readonly Themes $themes,
        private readonly WebhookSetup $webhooks,
        private readonly Tokens $tokens,
        private readonly SiteContext $site,
    ) {
    }

    /**
     * The Themes section of Themes & Plugins: the managed-themes list table, or the Add theme sub-view (`view=add`).
     *
     * @param array{0: string, 1: string} $shown The page's shown-once secret (WebhookSetup::shown(), taken once per page)
     */
    public function render(array $shown): void
    {
        $statuses = $this->offers->ofType(PackageType::Theme);
        if ('add' === Screen::query('view')) {
            $this->renderAddView($statuses);
            return;
        }
        if (! class_exists('WP_List_Table', false)) {
            // Core's list table is loaded only here, right before the table is built (not on other tabs or views).
            require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
        }
        $states = $this->webhooks->states($statuses);
        $table = new ThemesListTable($statuses, $this->themes, $this->tokens, View::installsAllowed(PackageType::Theme), $this->addUrlFor($statuses), $states, $this->webhooks->links($statuses), $this->webhooks->received($statuses), $shown, Screen::query('edit'), Screen::query('mode'), Screen::query('webhook'), Screen::openItem(TokenSetup::ARG), '1' === Screen::query('confirm'), Screen::openItem(BranchSetup::ARG), $this->site->settings(), Screen::openItem(ThemeFolder::ARG));
        $table->prepare_items();
        $table->display();
        if (! View::installsAllowed(PackageType::Theme)) {
            echo '<p class="description">' . esc_html(View::installsDisabledText(PackageType::Theme)) . '</p>';
        }
    }

    /** Where "Add theme" in the heading row leads, or '' when every installed theme is already managed. */
    public function addUrl(): string
    {
        return $this->addUrlFor($this->offers->ofType(PackageType::Theme));
    }

    /**
     * Where "Add theme" leads, or '' when every installed theme is already managed.
     *
     * @param array<string, ItemStatus> $statuses
     */
    private function addUrlFor(array $statuses): string
    {
        return [] === array_diff_key($this->themes->installed(), $statuses) ? '' : Tab::Themes->url(['view' => 'add']);
    }

    /**
     * The Add theme sub-view; a refused add comes back here with the message and the kept fields.
     *
     * @param array<string, ItemStatus> $statuses
     */
    private function renderAddView(array $statuses): void
    {
        $available = array_diff_key($this->themes->installed(), $statuses);
        echo '<h2>' . esc_html__('Add a theme', 'pc-theme-release') . '</h2>';
        if ([] === $available) {
            echo '<p>' . esc_html__('Every installed theme is already managed.', 'pc-theme-release') . '</p>';
            View::backLink(Tab::Themes, View::backText());
            return;
        }
        View::formStart(Action::AddMapping);
        echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row"><label for="pctr-theme">' . esc_html__('Installed theme', 'pc-theme-release') . '</label></th><td><select id="pctr-theme" name="theme" required>';
        $keptTheme = Screen::query('pctr_theme');
        foreach ($available as $stylesheet => $name) {
            echo '<option value="' . esc_attr((string) $stylesheet) . '"' . selected($keptTheme, (string) $stylesheet, false) . '>' . esc_html($name . ' (' . $stylesheet . ')') . '</option>';
        }
        echo '</select></td></tr>';
        View::textRow('pctr-repo', 'repo', __('Repository (owner/repo)', 'pc-theme-release'), Screen::query('pctr_repo'), __('A GitHub URL works too: it is trimmed to owner/repo.', 'pc-theme-release'), true);
        BranchSetup::formRows('pctr-branch', $this->site->settings(), ...BranchSetup::kept('add') ?? ['', '']);
        echo '</tbody></table><p class="submit">';
        View::submit(__('Add theme', 'pc-theme-release'), 'primary', false);
        echo View::cancel(Tab::Themes) . '</p></form>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in View::cancel().
    }
}
