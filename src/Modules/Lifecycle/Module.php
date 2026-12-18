<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Lifecycle;

use ProCoders\ThemeRelease\Core\GitHub\GitHubClient;
use ProCoders\ThemeRelease\Core\Support\FileTree;
use ProCoders\ThemeRelease\Core\Support\Hooks;
use ProCoders\ThemeRelease\Core\Support\Keys;
use ProCoders\ThemeRelease\Core\Support\PackageType;
use ProCoders\ThemeRelease\Core\Support\Storage;
use ProCoders\ThemeRelease\Domain\Release\Checker;
use ProCoders\ThemeRelease\Domain\Release\UpdateTransient;
use ProCoders\ThemeRelease\Domain\SelfUpdate\Lookup;
use ProCoders\ThemeRelease\Domain\SelfUpdate\Source;

/**
 * Activation, deactivation and uninstall (spec call 12), the 12-hour check's schedule, and the inert
 * mode of a multisite site other than the main site (audit S1): there the plugin offers nothing, handles
 * no package and only says so. The update transient is network-wide.
 */
final class Module
{
    /** @var (\Closure(): self)|null Builds this module (and the services it needs) on first use. */
    private static ?\Closure $factory = null;
    private static ?self $instance = null;

    public function __construct(private readonly Checker $checker)
    {
    }

    /**
     * Schedules the 12-hour check on admin requests where it is missing, so it does not depend on the
     * activation hook having fired (symlinked installs, activation before vendor/ existed) and costs a
     * frontend request nothing (footprint 2), and runs it. The checker is built only when the event fires.
     *
     * @param \Closure(): self $factory
     */
    public static function hook(\Closure $factory): void
    {
        self::$factory = $factory;
        self::$instance = null;
        add_action('admin_init', [self::class, 'heal']);
        add_action(Keys::CRON_HOOK, [self::class, 'onScheduledCheck']);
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

    /** The scheduled check (WP-Cron, ALTERNATE_WP_CRON, `wp cron event run`). */
    public static function onScheduledCheck(): void
    {
        self::instance()->checker->runScheduled();
    }

    /** `admin_init`: the missing schedule, and the settings row of older versions moved out of autoload. */
    public static function heal(): void
    {
        self::schedule();
        self::stopAutoloadingSettings();
    }

    /**
     * Older versions saved the settings autoloaded, so every request loaded them. Switched off once: a row
     * that is not autoloaded is not in core's cached alloptions, so later calls do no query (footprint 4).
     */
    public static function stopAutoloadingSettings(): void
    {
        if (array_key_exists(Keys::SETTINGS, wp_load_alloptions())) {
            wp_set_option_autoload(Keys::SETTINGS, false);
        }
    }

    public static function inert(): bool
    {
        return is_multisite() && ! is_main_site();
    }

    /** An inert site: a notice, and the plugin's own packages are refused (audit S1, S3). */
    public static function registerInert(): void
    {
        add_action('admin_notices', [self::class, 'renderInertNotice']);
        add_filter('upgrader_pre_download', [self::class, 'refuseOwnPackage'], 10, 4);
        // Core's plugin update list is network-wide: a subsite rebuilding it keeps the main site's offers for mapped
        // plugins, and never sends or installs them from elsewhere (spec R1). Read-only: nothing is written here.
        add_filter('pre_set_site_transient_update_plugins', [self::class, 'keepPluginOffers'], 20);
        add_filter('http_request_args', [self::class, 'stripPluginCheck'], 10, 2);
    }

    /** @return list<string> The plugins mapped on the main site (its option, read only). */
    private static function mappedPlugins(): array
    {
        // The plugin option holds only basenames; a stored key of another form is not a plugin and is skipped.
        $keys = array_map('strval', array_keys((new Storage())->mainSiteArray(Keys::PLUGINS)));

        return array_values(array_filter($keys, static fn (string $key): bool => PackageType::Plugin === PackageType::ofKey($key)));
    }

    /**
     * Filter `pre_set_site_transient_update_plugins` on a subsite: for a plugin mapped on the main site, the entry the
     * main site wrote (marked) stays and any other entry for it is dropped.
     */
    public static function keepPluginOffers(mixed $transient): mixed
    {
        if (! $transient instanceof \stdClass) {
            return $transient;
        }
        $mapped = self::mappedPlugins();
        if ([] === $mapped) {
            return $transient;
        }
        $stored = get_site_transient('update_plugins');
        foreach (['response', 'no_update'] as $list) {
            $entries = isset($transient->$list) && is_array($transient->$list) ? $transient->$list : [];
            $kept = is_object($stored) && isset($stored->$list) && is_array($stored->$list) ? $stored->$list : [];
            foreach ($mapped as $basename) {
                unset($entries[$basename]);
                if (isset($kept[$basename]) && UpdateTransient::isMarked($kept[$basename])) {
                    $entries[$basename] = $kept[$basename];
                }
            }
            $transient->$list = $entries;
        }

        return $transient;
    }

    /** Filter `http_request_args` on a subsite: wordpress.org's plugin check never hears of a mapped plugin. */
    public static function stripPluginCheck(mixed $args, mixed $url = ''): mixed
    {
        if (! is_array($args) || ! UpdateTransient::isWpOrgCheck($url, UpdateTransient::WPORG_PLUGIN_CHECK)) {
            return $args;
        }

        return UpdateTransient::stripPluginCheck($args, self::mappedPlugins());
    }

    public static function onActivate(): void
    {
        // On a multisite site other than the main site the plugin does nothing (audit S1).
        if (self::inert()) {
            return;
        }
        self::schedule();
        self::stopAutoloadingSettings();
        Hooks::action(Hooks::ACTIVATED);
    }

    /**
     * Unschedules the check and withdraws the plugin's entries from core's update lists (audit S3): the theme
     * entries, and its own plugin update, whose install check (self-update C5) is not loaded while it is inactive.
     * Core passes whether this is a network deactivation.
     */
    public static function onDeactivate(mixed $networkDeactivating = false): void
    {
        self::unschedule();
        UpdateTransient::stripOwnEntries(new Storage());
        $basename = plugin_basename(dirname(__DIR__, 3) . '/' . Source::MAIN_FILE);
        if (! self::offerStays($basename, true === $networkDeactivating)) {
            Lookup::withdrawOffer($basename);
        }
        Hooks::action(Hooks::DEACTIVATED, true === $networkDeactivating);
    }

    /**
     * Whether the network-wide plugin update offer stays valid after this deactivation (review R3): on a network the
     * plugin is still loaded where updates are installed, i.e. still network-active or active on the main site. Core
     * runs this hook before it writes the active lists, so the state after it is worked out here: a network
     * deactivation ends the network activation; any deactivation on the main site counts as ending its activation there
     * too (core's bool cannot tell whether that list is cleared as well; a withdrawn offer returns at the next check).
     */
    private static function offerStays(string $basename, bool $networkDeactivating): bool
    {
        if (! is_multisite()) {
            return false;
        }
        $network = ! $networkDeactivating && Lookup::networkActive($basename);
        $main = ! is_main_site() && Lookup::mainSiteActive($basename);

        return $network || $main;
    }

    /**
     * Removes every option, transient and cron event the plugin created, and its update entries.
     * Theme files are untouched.
     */
    public static function uninstall(): void
    {
        // Before anything is deleted: listeners can still read the plugin's options.
        Hooks::action(Hooks::UNINSTALL);
        $storage = new Storage();
        self::unschedule();
        // First, while the mappings still tell which unmarked (v1.0.0) entries are the plugin's.
        UpdateTransient::stripOwnEntries($storage);
        self::deleteBackups();
        foreach (Keys::options() as $option) {
            $storage->delete($option);
        }
        $storage->deleteSite(Keys::SELF_UPDATE);
        // One progress record per item (Update now), named by a hash of the item key: deleted by their prefix.
        $storage->deleteWithPrefix(Keys::PROGRESS_PREFIX);
        $storage->purgeTransients(Keys::PREFIX);
    }

    /**
     * The verifier's own backup folders, in wp-content/pc-release-backups and where 1.7.8 and earlier kept them
     * (wp-content/upgrade); never the plugins' or themes' files.
     */
    private static function deleteBackups(): void
    {
        foreach ([FileTree::BACKUP_DIR, FileTree::LEGACY_BACKUP_DIR] as $folder) {
            $dirs = glob(WP_CONTENT_DIR . '/' . $folder . '/' . FileTree::BACKUP_PREFIX . '*', GLOB_ONLYDIR);
            foreach (false === $dirs ? [] : $dirs as $dir) {
                FileTree::deleteBackup($dir);
            }
        }
        foreach (FileTree::itemParents() as $parent) {
            foreach (FileTree::siblings($parent) as $dir) {
                FileTree::deleteBackup($dir);
            }
        }
    }

    public static function schedule(): void
    {
        if (false === wp_next_scheduled(Keys::CRON_HOOK)) {
            wp_schedule_event(time() + 300, 'twicedaily', Keys::CRON_HOOK);
        }
    }

    public static function unschedule(): void
    {
        wp_clear_scheduled_hook(Keys::CRON_HOOK);
    }

    /** `admin_notices` on an inert site. */
    public static function renderInertNotice(): void
    {
        if (! current_user_can('manage_options')) {
            return;
        }
        echo '<div class="notice notice-warning"><p>'
            . esc_html__('ProCoders Release runs on the main site of this network only. It does nothing on this site.', 'pc-theme-release')
            . '</p></div>';
    }

    /**
     * Filter `upgrader_pre_download` on an inert site: a package of this plugin is never downloaded here,
     * not even by core without the token (fail closed, audit S3).
     *
     * @param array<string, mixed> $hookExtra
     */
    public static function refuseOwnPackage(mixed $reply, mixed $package, mixed $upgrader = null, array $hookExtra = []): mixed
    {
        if (false !== $reply || ! is_string($package)) {
            return $reply;
        }
        // A plugin mapped on the main site is installed there only, from no source (spec R1, R5d).
        if (is_string($hookExtra['plugin'] ?? null) && in_array($hookExtra['plugin'], self::mappedPlugins(), true)) {
            return new \WP_Error('pc_theme_release_main_site_only', __('ProCoders Release manages this plugin from the network admin only. Nothing was installed.', 'pc-theme-release'));
        }
        if (1 !== preg_match(GitHubClient::PACKAGE_PATTERN, $package)) {
            return $reply;
        }
        // Another updater's plugin zipball is not ours (plan O3), unless the plugin is mapped on the main site.
        if (! isset($hookExtra['theme']) && isset($hookExtra['plugin']) && ! in_array($hookExtra['plugin'], self::mappedPlugins(), true)) {
            return $reply;
        }

        return new \WP_Error('pc_theme_release_main_site_only', __('ProCoders Release installs themes on the main site of the network only. Nothing was installed.', 'pc-theme-release'));
    }
}
