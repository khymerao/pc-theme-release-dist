<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Admin;

use ProCoders\ThemeRelease\Core\Config\SiteContext;
use ProCoders\ThemeRelease\Domain\Package\ItemStore;
use ProCoders\ThemeRelease\Core\Support\PackageType;
use ProCoders\ThemeRelease\Domain\Package\Plugins;
use ProCoders\ThemeRelease\Domain\Release\Tokens;
use ProCoders\ThemeRelease\Domain\Status\Offers;
use ProCoders\ThemeRelease\Domain\Status\ItemStatus;
use ProCoders\ThemeRelease\Domain\Package\MappingRepository;

/**
 * The Plugins tab (spec D2, C21, C22, U1, U2): the mapped plugins with their repository, branch, installed and latest
 * channel tag, warnings, own token and actions; and the Add plugin sub-view (adopt an installed plugin, or install one
 * from its repository). Plugin names and versions come from headers: untrusted, always escaped.
 */
final class PluginsTab
{
    public function __construct(
        private readonly Offers $offers,
        private readonly Plugins $plugins,
        private readonly MappingRepository $mappings,
        private readonly Tokens $tokens,
        private readonly WebhookSetup $webhooks,
        private readonly SiteContext $site,
    ) {
    }

    /**
     * The Plugins section of Themes & Plugins: the managed-plugins list table, or the Add plugin sub-view (`view=add`).
     *
     * @param array{0: string, 1: string} $shown The page's shown-once secret (WebhookSetup::shown(), taken once per page)
     */
    public function render(array $shown): void
    {
        if ('add' === Screen::query('view')) {
            $this->renderAddView();
            return;
        }
        $statuses = $this->offers->ofType(PackageType::Plugin);
        if (! class_exists('WP_List_Table', false)) {
            // Core's list table is loaded only here, right before the table is built.
            require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
        }
        $states = $this->webhooks->states($statuses);
        $table = new PluginsListTable(
            $statuses,
            $this->plugins,
            $this->tokens,
            View::installsAllowed(PackageType::Plugin),
            $states,
            $this->webhooks->links($statuses, $states),
            $this->webhooks->received($statuses),
            $shown,
            Screen::query('edit'),
            Screen::query('mode'),
            Screen::query('webhook'),
            Screen::openItem(TokenSetup::ARG),
            '1' === Screen::query('confirm'),
            Screen::openItem(BranchSetup::ARG),
            $this->site->settings(),
        );
        $table->prepare_items();
        $table->display();
        if (! View::installsAllowed(PackageType::Plugin)) {
            echo '<p class="description">' . esc_html(View::installsDisabledText(PackageType::Plugin)) . '</p>';
        }
    }

    /**
     * What the two forms of Add plugin do (e2e fixes #11): when to use which, what each one does, the branch override,
     * the tag format and the token. Plain core markup: paragraphs and a core `ul-disc` list.
     */
    private static function renderAddIntro(): void
    {
        echo '<p>' . esc_html__('Two ways to manage a custom plugin whose code is in a GitHub repository (private, or public):', 'pc-theme-release') . '</p><ul class="ul-disc">'
            . '<li><strong>' . esc_html__('Installed custom plugin', 'pc-theme-release') . '</strong> — ' . esc_html__('the plugin is already on this site. Only the link to its repository is saved; nothing is downloaded now. Its updates then come from the repository\'s tags.', 'pc-theme-release') . '</li>'
            . '<li><strong>' . esc_html__('Install from repository', 'pc-theme-release') . '</strong> — ' . esc_html__('the plugin is not on this site yet. The newest tag of this site\'s channel is downloaded and installed into a folder named after the repository, and left inactive; it is managed from then on.', 'pc-theme-release') . '</li>'
            . '</ul>'
            . '<p>' . esc_html__('Releases are tags named vX.Y.Z (production), or vX.Y.Z with a suffix such as v1.2.3-rc.1 (staging). Only tags on the channel\'s branch count: the staging or production branch from the Channel & GitHub tab, or this plugin\'s own branch for that channel, if it releases from another branch.', 'pc-theme-release') . '</p>'
            . '<p>' . esc_html__('GitHub is read with the token from the Channel & GitHub tab. A plugin can get its own token later: Token… on its row.', 'pc-theme-release') . '</p>';
    }

    /** @return array{0: string, 1: string} The kept staging and production branch, for the submitted form only. */
    private static function keptBranches(bool $submitted): array
    {
        if (! $submitted) {
            return ['', ''];
        }

        return BranchSetup::kept('add') ?? ['', ''];
    }

    /** Add plugin: adopt an installed custom plugin, or install one from its repository (U2). */
    private function renderAddView(): void
    {
        $available = array_diff_key($this->plugins->installed(), $this->mappings->ofType(PackageType::Plugin));
        echo '<h2>' . esc_html__('Add a plugin', 'pc-theme-release') . '</h2>';
        self::renderAddIntro();
        // After a refusal only the submitted form gets its values back (e2e fixes 2 #4).
        $form = Screen::query('pctr_form');
        $adopt = 'adopt' === $form;
        $install = 'install' === $form;
        $forms = false;
        echo '<h3>' . esc_html__('Installed custom plugin', 'pc-theme-release') . '</h3>';
        if ([] === $available) {
            echo '<p>' . esc_html__('No installed plugin can be added: every plugin in its own folder is managed already.', 'pc-theme-release') . '</p>';
        } else {
            View::formStart(Action::AddPlugin);
            echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row"><label for="pctr-plugin">' . esc_html__('Installed plugin', 'pc-theme-release') . '</label></th><td><select id="pctr-plugin" name="plugin" required>';
            $kept = $adopt ? Screen::query('pctr_plugin') : '';
            foreach ($available as $basename => $name) {
                echo '<option value="' . esc_attr((string) $basename) . '"' . selected($kept, (string) $basename, false) . '>' . esc_html($name . ' (' . $basename . ')') . '</option>';
            }
            echo '</select></td></tr>';
            View::textRow('pctr-repo', 'repo', __('Repository (owner/repo)', 'pc-theme-release'), $adopt ? Screen::query('pctr_repo') : '', __('A GitHub URL works too: it is trimmed to owner/repo.', 'pc-theme-release'), true);
            BranchSetup::formRows('pctr-branch', $this->site->settings(), ...self::keptBranches($adopt));
            echo '</tbody></table><p class="submit">';
            View::submit(__('Add plugin', 'pc-theme-release'), 'primary', false);
            echo View::cancel(Tab::Plugins) . '</p></form>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in View::cancel().
            $forms = true;
        }
        echo '<h3>' . esc_html__('Install from repository', 'pc-theme-release') . '</h3>';
        if (! View::installsAllowed(PackageType::Plugin) || ! current_user_can('install_plugins')) {
            echo '<p class="description">' . esc_html__('Installing is disabled: file modifications are not allowed on this site or your role cannot install plugins.', 'pc-theme-release') . '</p>';
        } else {
            View::formStart(Action::InstallPlugin);
            echo '<table class="form-table" role="presentation"><tbody>';
            View::textRow('pctr-install-repo', 'repo', __('Repository (owner/repo)', 'pc-theme-release'), $install ? Screen::query('pctr_repo') : '', __('The newest tag of this site\'s channel is installed into a folder named after the repository, and left inactive.', 'pc-theme-release'), true);
            BranchSetup::formRows('pctr-install-branch', $this->site->settings(), ...self::keptBranches($install));
            echo '</tbody></table><p class="submit">';
            View::submit(__('Install plugin', 'pc-theme-release'), 'secondary', false);
            echo View::cancel(Tab::Plugins) . '</p></form>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in View::cancel().
            $forms = true;
        }
        // Each form carries its own Cancel (e2e notes N1); without a form the view keeps one way back.
        if (! $forms) {
            echo '<p>' . trim(View::cancel(Tab::Plugins)) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in View::cancel().
        }
    }
}
