<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Update;

use ProCoders\ThemeRelease\Core\Support\FileTree;
use ProCoders\ThemeRelease\Core\Config\SiteContext;
use ProCoders\ThemeRelease\Core\GitHub\GitHubClient;
use ProCoders\ThemeRelease\Core\Support\Environment;
use ProCoders\ThemeRelease\Core\Support\Hooks;
use ProCoders\ThemeRelease\Core\Support\PackageType;
use ProCoders\ThemeRelease\Domain\Package\Plugins;
use ProCoders\ThemeRelease\Domain\Release\ChannelRelease;
use ProCoders\ThemeRelease\Domain\Release\Checker;
use ProCoders\ThemeRelease\Domain\Release\StatusLog;
use ProCoders\ThemeRelease\Domain\Release\UpdateTransient;
use ProCoders\ThemeRelease\Domain\Status\Offers;
use ProCoders\ThemeRelease\Domain\Status\ItemStatus;
use ProCoders\ThemeRelease\Domain\Package\MappingRepository;
use ProCoders\ThemeRelease\Domain\Package\ProgressStore;
use ProCoders\ThemeRelease\Domain\Package\Themes;

/**
 * Feeds managed themes into WordPress core's own theme-update flow, keeps wordpress.org and automatic
 * updates out of it, and supplies the packages core installs (Installer). The plugin screen's rollback
 * and switch go through installs().
 */
final class Module
{
    /** @var (\Closure(): self)|null Builds this module (and the services it needs) on first use. */
    private static ?\Closure $factory = null;
    private static ?self $instance = null;

    private readonly Installer $installer;
    private readonly InstallFlow $installs;
    private readonly CoreUpgrader $core;

    public function __construct(
        private readonly SiteContext $site,
        private readonly MappingRepository $mappings,
        private readonly Offers $offers,
        GitHubClient $github,
        Themes $themes,
        private readonly StatusLog $log,
        private readonly Environment $env,
        Checker $checker,
        CoreUpgrader $core,
        private readonly Plugins $plugins,
        private readonly Verifier $verifier,
        ProgressStore $progress,
        ?callable $tempFile = null,
    ) {
        $this->installer = new Installer($site, $mappings, $offers, $github, $core, $themes, $log, $env, $checker, $plugins, $verifier, $progress, $tempFile);
        $this->installs = new InstallFlow($mappings, $offers, $this->installer, $core, $checker, $log, $plugins);
        $this->core = $core;
    }

    /**
     * Registers the hooks with named static callbacks; the module is built only when one of them needs it,
     * so a frontend request builds nothing (footprint 1). The `shutdown` lock release is registered by the
     * installer when a download takes the lock (footprint 3).
     *
     * @param \Closure(): self $factory
     */
    public static function hook(\Closure $factory): void
    {
        self::$factory = $factory;
        self::$instance = null;
        add_filter('pre_set_site_transient_update_themes', [self::class, 'onUpdateTransient'], 20);
        add_filter('http_request_args', [self::class, 'onHttpRequestArgs'], 10, 2);
        add_filter('auto_update_theme', [self::class, 'onAutoUpdate'], 20, 2);
        add_filter('theme_auto_update_setting_html', [self::class, 'onAutoUpdateHtml'], 20, 2);
        add_filter('theme_auto_update_setting_template', [self::class, 'onAutoUpdateTemplate'], 20);
        add_filter('pre_set_site_transient_update_plugins', [self::class, 'onPluginTransient'], 20);
        add_filter('auto_update_plugin', [self::class, 'onAutoUpdatePlugin'], 20, 2);
        if (self::updatesCanRun()) {
            // Admin screens, cron and WP-CLI (where updates run): late, after other updaters' read filters, their
            // entries for a mapped plugin are dropped (spec R5b), and View details of a mapped plugin comes from its
            // repository. A frontend request reads no option for them (footprint 1).
            add_filter('site_transient_update_plugins', [self::class, 'onPluginTransientRead'], PHP_INT_MAX - 10);
            add_filter('plugin_auto_update_setting_html', [self::class, 'onPluginAutoUpdateHtml'], 20, 2);
            add_filter('plugins_api', [self::class, 'onPluginsApi'], 19, 3);
        }
        if (is_admin()) {
            add_action('after_plugin_row', [self::class, 'onAfterPluginRow'], 20, 3);
        }
        add_filter('upgrader_pre_download', [self::class, 'onPreDownload'], 10, 4);
        add_filter('upgrader_source_selection', [self::class, 'onSourceSelection'], 10, 4);
        add_filter('upgrader_post_install', [self::class, 'onPostInstall'], 20, 3);
        // Before core's own pre-install steps (it deactivates a plugin at 10): backup, baseline, pending (spec R2, R3).
        add_filter('upgrader_pre_install', [self::class, 'onPreInstall'], 5, 2);
        add_filter('upgrader_package_options', [self::class, 'onPackageOptions'], 10, 1);
        // After every check of the package (core's check_package() at 10 included): the backup, right before the copy.
        add_filter('upgrader_source_selection', [self::class, 'onSourceSelected'], 1000, 4);
        add_filter('upgrader_install_package_result', [self::class, 'onInstallPackageResult'], 10, 2);
        add_filter('upgrader_post_install', [self::class, 'onPostInstallVerify'], 30, 3);
        if (is_admin()) {
            add_action('admin_init', [self::class, 'onAdminInitVerify'], 20, 0);
        }
        // Before the active theme's code loads, on any request: a theme left half copied by a killed update fails every
        // request, the admin and cron included. One stat while no backup is kept (FileTree::anyBackup()).
        add_action('setup_theme', [self::class, 'onSetupTheme'], 1, 0);
        // From cron too, so a dead check is resolved without anyone opening the admin (review F2).
        add_action(\ProCoders\ThemeRelease\Core\Support\Keys::CRON_HOOK, [self::class, 'onCronVerify'], 20, 0);
        // A core update holds the upgrader lock from the download until the whole run ends (audit S6).
        add_action('upgrader_process_complete', [self::class, 'onProcessComplete'], 10, 0);
    }

    /** The module, built on the first hook that needs it. */
    private static function instance(): self
    {
        if (null === self::$instance) {
            $factory = self::$factory ?? throw new \LogicException('Module not hooked.');
            self::$instance = $factory();
        }

        return self::$instance;
    }

    /** Whether anything in this request needed the module (frontend requests never do). */
    public static function built(): bool
    {
        return null !== self::$instance;
    }

    public static function onUpdateTransient(mixed $transient): mixed
    {
        return self::instance()->filterTransient($transient);
    }

    /** Looks at the URL first: any request but wordpress.org's theme or plugin update check builds nothing. */
    public static function onHttpRequestArgs(mixed $args, mixed $url = ''): mixed
    {
        if (! is_array($args)) {
            return $args;
        }
        if (self::isWpOrgThemeCheck($url)) {
            return self::instance()->stripWpOrgRequest($args, (string) $url);
        }
        if (UpdateTransient::isWpOrgCheck($url, UpdateTransient::WPORG_PLUGIN_CHECK) && is_array($args['body'] ?? null) && is_string($args['body']['plugins'] ?? null)) {
            return UpdateTransient::stripPluginCheck($args, array_map('strval', array_keys(self::instance()->mappings->ofType(PackageType::Plugin))));
        }

        return $args;
    }

    /** Whether this request can install or update: an admin screen, cron or WP-CLI, never a frontend page. */
    public static function updatesCanRun(): bool
    {
        if (is_admin() || wp_doing_cron()) {
            return true;
        }
        return defined('WP_CLI') && true === constant('WP_CLI');
    }

    public static function onPluginTransient(mixed $transient): mixed
    {
        return self::instance()->filterPluginTransient($transient);
    }

    /** Nothing is built while no plugin is mapped and the value holds no entry of the plugin. */
    public static function onPluginTransientRead(mixed $transient): mixed
    {
        if (! $transient instanceof \stdClass) {
            return $transient;
        }

        return self::instance()->dropForeignPluginEntries($transient);
    }

    public static function onAutoUpdatePlugin(mixed $update, mixed $item = null): mixed
    {
        $basename = is_object($item) && isset($item->plugin) && is_string($item->plugin) ? $item->plugin : '';

        return '' !== $basename && null !== self::instance()->mappings->get($basename) ? false : $update;
    }

    public static function onPluginAutoUpdateHtml(mixed $html, mixed $basename = ''): mixed
    {
        return is_string($basename) && null !== self::instance()->mappings->get($basename) ? esc_html(self::pluginManagedText()) : $html;
    }

    /** Action `after_plugin_row` (Plugins screen): a mapped plugin's warning or error under its row (spec D8, R7). */
    public static function onAfterPluginRow(mixed $file = '', mixed $data = [], mixed $status = ''): void
    {
        if (! is_string($file) || PackageType::Plugin !== PackageType::ofKey($file)) {
            return;
        }
        echo self::instance()->pluginRow($file); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in pluginRow().
    }

    /** The extra row under a mapped plugin on the Plugins screen; '' when there is nothing to say. */
    public function pluginRow(string $basename): string
    {
        $status = $this->offers->ofType(PackageType::Plugin)[$basename] ?? null;
        $notice = $status?->pluginRowNotice();
        if (null === $notice) {
            return '';
        }
        $active = $this->plugins->isActive($basename) ? ' active' : '';

        return '<tr class="plugin-update-tr' . esc_attr($active) . '"><td colspan="4" class="plugin-update colspanchange">'
            . '<div class="notice inline notice-' . esc_attr($notice[0]) . ' notice-alt"><p>' . esc_html($notice[1]) . '</p></div></td></tr>';
    }

    public static function onPluginsApi(mixed $result, mixed $action = '', mixed $args = null): mixed
    {
        if ('plugin_information' !== $action || ! is_object($args) || ! isset($args->slug) || ! is_string($args->slug) || false !== $result) {
            return $result;
        }

        return self::instance()->pluginInformation($args->slug) ?? $result;
    }

    public static function onAutoUpdate(mixed $update, mixed $item = null): mixed
    {
        return self::instance()->disableAutoUpdate($update, $item);
    }

    public static function onAutoUpdateHtml(mixed $html, mixed $stylesheet = ''): mixed
    {
        return is_string($html) && is_string($stylesheet) ? self::instance()->autoUpdateHtml($html, $stylesheet) : $html;
    }

    public static function onAutoUpdateTemplate(mixed $template): mixed
    {
        return is_string($template) ? self::instance()->autoUpdateTemplate($template) : $template;
    }

    public static function onPreDownload(mixed $reply, mixed $package, mixed $upgrader = null, mixed $hookExtra = []): mixed
    {
        return self::instance()->installer->preDownload($reply, $package, $upgrader, is_array($hookExtra) ? $hookExtra : []);
    }

    /** Only a package this request's installer supplied is looked at; nothing is built for others. */
    public static function onSourceSelection(mixed $source, mixed $remoteSource = null, mixed $upgrader = null, mixed $hookExtra = []): mixed
    {
        if (null === self::$instance || ! is_array($hookExtra)) {
            return $source;
        }

        return self::$instance->installer->select($source, $remoteSource, $upgrader, $hookExtra);
    }

    public static function onPostInstall(mixed $response, mixed $hookExtra = [], mixed $result = null): mixed
    {
        return null === self::$instance ? $response : self::$instance->installer->afterInstall($response, $hookExtra, $result);
    }

    /** Only a run this request's installer supplied is looked at; nothing is built for others. */
    public static function onPreInstall(mixed $return, mixed $hookExtra = []): mixed
    {
        if (null === self::$instance || ! is_array($hookExtra) || is_wp_error($return)) {
            return $return;
        }

        self::$instance->installer->beforeInstall($hookExtra);

        return $return;
    }

    /** Builds the module only for a package of ours (WP-CLI and REST updates may not have built it yet). */
    public static function onPackageOptions(mixed $options): mixed
    {
        if (! is_array($options) || ! is_string($options['package'] ?? null) || 1 !== preg_match(\ProCoders\ThemeRelease\Core\GitHub\GitHubClient::PACKAGE_PATTERN, $options['package'])) {
            return $options;
        }

        return self::instance()->installer->packageOptions($options);
    }

    public static function onSourceSelected(mixed $source, mixed $remoteSource = null, mixed $upgrader = null, mixed $hookExtra = []): mixed
    {
        return null === self::$instance || ! is_array($hookExtra) ? $source : self::$instance->installer->backupBeforeCopy($source, $hookExtra);
    }

    public static function onInstallPackageResult(mixed $result, mixed $hookExtra = []): mixed
    {
        return null === self::$instance || ! is_array($hookExtra) ? $result : self::$instance->installer->installResult($result, $hookExtra);
    }

    public static function onPostInstallVerify(mixed $response, mixed $hookExtra = [], mixed $result = null): mixed
    {
        if (null !== self::$instance && is_array($hookExtra)) {
            self::$instance->installer->verifyInstall($response, $hookExtra);
        }

        return $response;
    }

    /**
     * `admin_init`: a check left pending by a request that died is resolved now (R3), only for a user who may update
     * themes or plugins (never an anonymous admin-ajax / admin-post request, review F2). Builds nothing without one.
     */
    public static function onAdminInitVerify(): void
    {
        if (! self::pendingExists() || ! self::mayResolve() || ! self::instance()->verifier->hasDue()) {
            return;
        }
        self::instance()->resolveDead();
    }

    /**
     * `setup_theme`: puts back the backup of an update whose request died while it copied files, before the theme
     * loads. Only on the main site, whose options hold the pending checks of the network's updates.
     */
    public static function onSetupTheme(): void
    {
        if (! FileTree::anyBackup(WP_CONTENT_DIR, FileTree::itemParents()) || ! is_main_site() || ! self::pendingExists() || ! self::instance()->verifier->hasRestorable()) {
            return;
        }
        self::instance()->restoreEarly();
    }

    /** restoreDeadUnfinished() under the install lock, like resolveDead(). */
    public function restoreEarly(): void
    {
        if (! $this->core->acquireLock()) {
            return;
        }
        try {
            // Putting files back must not stop half way.
            $this->core->keepRunning();
            $this->verifier->restoreDeadUnfinished();
        } finally {
            $this->core->releaseLock();
        }
    }

    /** The scheduled check (cron): the same, without a user. */
    public static function onCronVerify(): void
    {
        // Also when only a backup is left: resolveDead() deletes the backups no pending check names.
        if (FileTree::anyBackup(WP_CONTENT_DIR, FileTree::itemParents()) || (self::pendingExists() && self::instance()->verifier->hasDue())) {
            self::instance()->resolveDead();
        }
    }

    /**
     * Resolves dead checks under the install lock, so two requests never probe and restore the same entry twice, and
     * never while an update or rollback runs (that request decides its own entry). Locked: the next request tries.
     */
    public function resolveDead(): void
    {
        if (! $this->core->acquireLock()) {
            return;
        }
        try {
            // A dead check may put files back, which must not stop half way.
            $this->core->keepRunning();
            $this->verifier->resolveDead();
        } finally {
            $this->core->releaseLock();
        }
    }

    private static function pendingExists(): bool
    {
        $pending = get_option(\ProCoders\ThemeRelease\Core\Support\Keys::PENDING, []);

        return is_array($pending) && [] !== $pending;
    }

    /** The plugin's capability rule for updates: a super admin on a network; update_themes or update_plugins. */
    private static function mayResolve(): bool
    {
        if (is_multisite() && ! is_super_admin()) {
            return false;
        }

        return current_user_can('update_themes') || current_user_can('update_plugins');
    }

    /** Releases the lock a core update of this request took; nothing to do when nothing was built. */
    public static function onProcessComplete(): void
    {
        self::$instance?->installer->releaseLock();
    }

    /** The rollback and switch installs, for the plugin screen. */
    public function installs(): InstallFlow
    {
        return $this->installs;
    }

    public function installer(): Installer
    {
        return $this->installer;
    }

    /**
     * Filter `pre_set_site_transient_update_themes`: own the entries of managed themes.
     */
    public function filterTransient(mixed $transient): mixed
    {
        if (! $transient instanceof \stdClass) {
            return $transient;
        }
        $response = isset($transient->response) && is_array($transient->response) ? $transient->response : [];
        $noUpdate = isset($transient->no_update) && is_array($transient->no_update) ? $transient->no_update : [];
        $statuses = $this->offers->ofType(PackageType::Theme);
        $repos = array_values(array_map(static fn (ItemStatus $status): string => $status->mapping->repo->full(), $statuses));

        // An entry this plugin wrote for a theme it no longer manages is withdrawn; other updaters' are kept.
        $keep = static fn (mixed $entry, mixed $stylesheet): bool => isset($statuses[$stylesheet]) || ! UpdateTransient::isOwnEntry($entry, $repos);
        $response = array_filter($response, $keep, ARRAY_FILTER_USE_BOTH);
        $noUpdate = array_filter($noUpdate, $keep, ARRAY_FILTER_USE_BOTH);

        return $this->writeOwnEntries($transient, PackageType::Theme, $statuses, $response, $noUpdate);
    }

    /**
     * The one body both transient filters end in: every managed item gets the plugin's own entry, its offer (when a
     * channel is in force and one is offered) or its "no update" entry, in place of any other entry under its key.
     *
     * @param array<array-key, ItemStatus> $statuses
     * @param array<array-key, mixed> $response
     * @param array<array-key, mixed> $noUpdate
     */
    private function writeOwnEntries(\stdClass $transient, PackageType $type, array $statuses, array $response, array $noUpdate): \stdClass
    {
        $operational = null !== $this->site->channel();
        foreach ($statuses as $key => $status) {
            $key = (string) $key;
            unset($response[$key], $noUpdate[$key]);
            $url = 'https://github.com/' . $status->mapping->repo->full();
            if ($operational && null !== $status->offer) {
                $package = GitHubClient::packageUrl($status->mapping->repo, $status->offer->sha);
                $response[$key] = self::withExtras(UpdateTransient::entryFor($type, $key, $status->offer->versionLabel(), $url, $package), $type, $key, $status);
                continue;
            }
            $noUpdate[$key] = self::withExtras(UpdateTransient::entryFor($type, $key, $status->installedLabel, $url, ''), $type, $key, $status);
        }
        $transient->response = $response;
        $transient->no_update = $noUpdate;

        return $transient;
    }

    /**
     * The `pc_theme_release_update_entry_extras` filter: icons, banners, "tested up to" and the like on an entry. Only
     * the fields of Hooks::ENTRY_EXTRAS, each a string or a list of strings; the version, package, URL, keys and
     * marker stay the plugin's, so no filter can point core at another package.
     *
     * @param array<string, mixed>|\stdClass $entry
     * @return array<string, mixed>|\stdClass
     */
    private static function withExtras(array|\stdClass $entry, PackageType $type, string $key, ItemStatus $status): array|\stdClass
    {
        $extras = Hooks::filter(Hooks::UPDATE_ENTRY_EXTRAS, [], $type->value, $key, $status);
        if (! is_array($extras)) {
            return $entry;
        }
        foreach (Hooks::ENTRY_EXTRAS as $field) {
            $value = $extras[$field] ?? null;
            $valid = is_string($value) || (is_array($value) && [] === array_filter($value, static fn (mixed $part): bool => ! is_string($part)));
            if (! $valid) {
                continue;
            }
            if (is_array($entry)) {
                $entry[$field] = $value;
            } else {
                $entry->{$field} = $value;
            }
        }

        return $entry;
    }

    /**
     * Filter `http_request_args`: managed themes are never sent to wordpress.org (no name leak, no collision).
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function stripWpOrgRequest(array $args, string $url): array
    {
        if (! self::isWpOrgThemeCheck($url) || ! is_array($args['body'] ?? null) || ! is_string($args['body']['themes'] ?? null)) {
            return $args;
        }
        $request = json_decode($args['body']['themes'], true);
        if (! is_array($request)) {
            return $args;
        }
        foreach (array_keys($this->mappings->ofType(PackageType::Theme)) as $stylesheet) {
            if (is_array($request['themes'] ?? null)) {
                unset($request['themes'][$stylesheet]);
            }
            if (($request['active'] ?? null) === $stylesheet) {
                $request['active'] = '';
            }
        }
        $args['body']['themes'] = (string) wp_json_encode($request);

        return $args;
    }

    /**
     * wordpress.org's theme update check, by the parsed host and path (review F3), never by a substring
     * of the whole URL: https://api.wordpress.org/themes/update-check/… only.
     */
    public static function isWpOrgThemeCheck(mixed $url): bool
    {
        return UpdateTransient::isWpOrgCheck($url, UpdateTransient::WPORG_THEME_CHECK);
    }

    /**
     * Filter `pre_set_site_transient_update_plugins` (spec R5a, R6): for every mapped plugin, every entry under its
     * basename that is not the plugin's own (wordpress.org, another updater) is dropped and the plugin's own offer, or
     * its "no update" entry, is written. An entry this plugin wrote for a plugin it no longer manages is withdrawn;
     * other plugins' entries, this plugin's self-update included, are untouched.
     */
    public function filterPluginTransient(mixed $transient): mixed
    {
        if (! $transient instanceof \stdClass) {
            return $transient;
        }
        $statuses = $this->offers->ofType(PackageType::Plugin);
        $response = isset($transient->response) && is_array($transient->response) ? $transient->response : [];
        $noUpdate = isset($transient->no_update) && is_array($transient->no_update) ? $transient->no_update : [];
        $keep = static fn (mixed $entry, mixed $basename): bool => isset($statuses[$basename]) || ! UpdateTransient::isMarked($entry);
        $response = array_filter($response, $keep, ARRAY_FILTER_USE_BOTH);
        $noUpdate = array_filter($noUpdate, $keep, ARRAY_FILTER_USE_BOTH);
        foreach ($statuses as $basename => $status) {
            if ($status->otherUpdater) {
                // Another updater manages it now (R7): its entries are left alone, nothing of ours is offered.
                foreach ([&$response, &$noUpdate] as &$list) {
                    if (isset($list[$basename]) && UpdateTransient::isMarked($list[$basename])) {
                        unset($list[$basename]);
                    }
                }
                unset($list);
                unset($statuses[$basename]);
                continue;
            }
            $foreign = (isset($response[$basename]) && ! UpdateTransient::isMarked($response[$basename])) || (isset($noUpdate[$basename]) && ! UpdateTransient::isMarked($noUpdate[$basename]));
            if ($foreign) {
                $this->log->add('offer_removed', $status->mapping->repo->full(), '', 0, PackageType::Plugin->value);
            }
        }

        return $this->writeOwnEntries($transient, PackageType::Plugin, $statuses, $response, $noUpdate);
    }

    /**
     * Filter `site_transient_update_plugins`, late (spec R5b): an entry another updater injects at read time for a
     * mapped plugin is dropped. Only reads the mapping keys.
     */
    public function dropForeignPluginEntries(\stdClass $transient): \stdClass
    {
        $mapped = $this->managedPluginKeys();
        if ([] === $mapped) {
            return $transient;
        }
        foreach (['response', 'no_update'] as $list) {
            if (! isset($transient->$list) || ! is_array($transient->$list)) {
                continue;
            }
            foreach ($mapped as $basename) {
                if (isset($transient->$list[$basename]) && ! UpdateTransient::isMarked($transient->$list[$basename])) {
                    $entries = $transient->$list;
                    unset($entries[$basename]);
                    $transient->$list = $entries;
                }
            }
        }

        return $transient;
    }

    /** @return list<string> Basenames of mapped plugins that no other updater manages (R7 leaves those alone). */
    private function managedPluginKeys(): array
    {
        $keys = [];
        foreach ($this->mappings->ofType(PackageType::Plugin) as $basename => $mapping) {
            if (null === $this->plugins->otherUpdater($basename, $mapping->repo->full())) {
                $keys[] = (string) $basename;
            }
        }

        return $keys;
    }

    /**
     * Filter `plugins_api` (`plugin_information`) for a mapped plugin's slug: View details shows a sheet from the
     * stored release data, never wordpress.org's page of a same-slug plugin. Null: not a mapped plugin.
     */
    public function pluginInformation(string $slug): ?\stdClass
    {
        foreach ($this->offers->ofType(PackageType::Plugin) as $basename => $status) {
            if (dirname((string) $basename) !== $slug) {
                continue;
            }
            $repo = $status->mapping->repo->full();
            $version = null === $status->offer ? $status->installedLabel : $status->offer->versionLabel();
            $info = new \stdClass();
            $info->name = $this->plugins->name((string) $basename);
            $info->slug = $slug;
            $info->version = $version;
            $info->homepage = 'https://github.com/' . $repo;
            $info->author = '';
            $info->sections = [
                'description' => '<p>' . esc_html(sprintf(
                    /* translators: %s: owner/repo */
                    __('Managed by ProCoders Release from the repository %s (manual updates only).', 'pc-theme-release'),
                    $repo
                )) . '</p>',
                'changelog' => '<p>' . esc_html(implode(', ', array_map(static fn (ChannelRelease $release): string => $release->tag, $status->state->releases))) . '</p>',
            ];
            $info->external = true;
            // Other code may add sections (installation, FAQ), banners or requirements; anything but an object is ignored.
            $filtered = Hooks::filter(Hooks::PLUGIN_INFORMATION, $info, (string) $basename, $status);

            return $filtered instanceof \stdClass ? $filtered : $info;
        }

        return null;
    }

    /** Filter `auto_update_theme`: managed themes are updated manually only. */
    public function disableAutoUpdate(mixed $update, mixed $item): mixed
    {
        $stylesheet = is_object($item) && isset($item->theme) && is_string($item->theme) ? $item->theme : '';

        return null !== $this->mappings->get($stylesheet) ? false : $update;
    }

    /** Filter `theme_auto_update_setting_html` (list table and single theme screen). */
    public function autoUpdateHtml(string $html, string $stylesheet): string
    {
        return null !== $this->mappings->get($stylesheet) ? esc_html(self::managedText()) : $html;
    }

    /** Filter `theme_auto_update_setting_template` (Themes grid modal, Underscore template). */
    public function autoUpdateTemplate(string $template): string
    {
        $managed = array_values(array_filter(
            array_map('strval', array_keys($this->mappings->ofType(PackageType::Theme))),
            static fn (string $stylesheet): bool => 1 === preg_match('/^[A-Za-z0-9._-]+$/', $stylesheet),
        ));
        if ([] === $managed) {
            return $template;
        }
        $list = (string) wp_json_encode($managed, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return '<# if ( ' . $list . '.indexOf( data.id ) !== -1 ) { #><p>' . esc_html(self::managedText()) . '</p><# } else { #>'
            . $template . '<# } #>';
    }

    private static function pluginManagedText(): string
    {
        return __('Managed by ProCoders Release (manual updates only)', 'pc-theme-release');
    }

    private static function managedText(): string
    {
        return __('Managed by ProCoders Release (manual updates only)', 'pc-theme-release');
    }
}
