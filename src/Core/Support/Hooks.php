<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Core\Support;

/**
 * Every action and filter the plugin offers to other code, in one place (HOOKS.md documents each), and the few helpers
 * that fire them. The helpers make a third-party callback harmless to the plugin's own guarantees:
 *
 * - an action listener that throws never stops an update, a check or a webhook: the error is reported to the PHP error
 *   log (WP_DEBUG) and the plugin carries on;
 * - a filtered number is clamped to its range, a filtered flag is a real bool, and a value of the wrong type is ignored
 *   (the default stays);
 * - the filters that guard trust (offers, installs, access) can only narrow what the plugin allows, never widen it.
 *
 * No hook can change a token, a webhook secret, the update source or the GitHub hosts: those stay code and wp-config only.
 */
final class Hooks
{
    /** Prefix of every hook name. */
    public const string PREFIX = 'pc_theme_release_';

    // Actions.

    /** The plugin registered its hooks on this site (not fired on a network's other sites, where it stays inert). */
    public const string LOADED = 'pc_theme_release_loaded';
    /** Activation (args: none) and deactivation (args: bool network-wide). */
    public const string ACTIVATED = 'pc_theme_release_activated';
    public const string DEACTIVATED = 'pc_theme_release_deactivated';
    /** Uninstall, before the plugin's data is deleted. */
    public const string UNINSTALL = 'pc_theme_release_uninstall';
    /** Every row written to the Health & log list (args: event, repo, tag, http status, detail). */
    public const string LOG_EVENT = 'pc_theme_release_log_event';
    /** The same row, per event code: `pc_theme_release_log_event_{event}` (args: repo, tag, http status, detail). */
    public const string LOG_EVENT_PREFIX = 'pc_theme_release_log_event_';
    /** A round over every repository starts / ended (args: trigger; after: trigger, number of repositories checked). */
    public const string BEFORE_CHECK = 'pc_theme_release_before_check';
    public const string AFTER_CHECK = 'pc_theme_release_after_check';
    /** One repository was checked (args: Mapping, RepoState, trigger). */
    public const string REPO_CHECKED = 'pc_theme_release_repo_checked';
    /** One repository could not be checked (args: Mapping, error code, http status, trigger). */
    public const string REPO_CHECK_FAILED = 'pc_theme_release_repo_check_failed';
    /** A check found a newer channel release than the one known before (args: Mapping, ChannelRelease, ?ChannelRelease previous, trigger). */
    public const string RELEASE_FOUND = 'pc_theme_release_release_found';
    /** GitHub's rate limit was reached (args: unix time it ends, bool anonymous). */
    public const string GITHUB_RATE_LIMITED = 'pc_theme_release_github_rate_limited';
    /** A GitHub answer arrived (args: URL without credentials, HTTP status). */
    public const string GITHUB_RESPONSE = 'pc_theme_release_github_response';
    /** A signed, first-seen webhook delivery was accepted (args: GitHub event, decoded payload, Mapping). */
    public const string WEBHOOK_RECEIVED = 'pc_theme_release_webhook_received';
    /** A webhook delivery was refused (args: HTTP status, WP_REST_Request). */
    public const string WEBHOOK_REFUSED = 'pc_theme_release_webhook_refused';
    /** Core is about to replace an item's files (args: key, type, tag, sha, mode). */
    public const string BEFORE_INSTALL = 'pc_theme_release_before_install';
    /** An item was installed, updated, rolled back or switched (args: key, type, tag, sha, mode, repo). */
    public const string INSTALLED = 'pc_theme_release_installed';
    /** Core could not install an item's package (args: key, type, tag, repo). */
    public const string INSTALL_FAILED = 'pc_theme_release_install_failed';
    /** The post-update check gave its verdict (args: key, type, state "pass"|"fatal"|"unknown", tag, detail). */
    public const string VERIFIED = 'pc_theme_release_verified';
    /** A fatal error after an update put the previous version back (args: key, type, tag, detail). */
    public const string AUTO_ROLLED_BACK = 'pc_theme_release_auto_rolled_back';
    /** A theme or plugin was added to / removed from the plugin (args: Mapping). */
    public const string ITEM_ADDED = 'pc_theme_release_item_added';
    public const string ITEM_REMOVED = 'pc_theme_release_item_removed';
    /** An admin action of the plugin's screen succeeded (args: action, message code, item key or ""). */
    public const string ADMIN_ACTION = 'pc_theme_release_admin_action';
    /** An admin action was refused with a validation error (args: action, reason, item key or ""). */
    public const string ADMIN_ACTION_FAILED = 'pc_theme_release_admin_action_failed';
    /** Around the content of a tab of the plugin's screen (args: tab slug). Output must be escaped by the listener. */
    public const string ADMIN_TAB_BEFORE = 'pc_theme_release_admin_tab_before';
    public const string ADMIN_TAB_AFTER = 'pc_theme_release_admin_tab_after';

    // Filters.

    /** Whether an available release may be offered now (bool; args: tag, key, type, repo). Can only withhold. */
    public const string OFFER_ALLOWED = 'pc_theme_release_offer_allowed';
    /** Last word before a package is downloaded (null, or a WP_Error that stops it; args: key, type, tag, sha, mode). */
    public const string PRE_INSTALL = 'pc_theme_release_pre_install';
    /** Extra fields of an update notice entry (array; args: type, key, ItemStatus). Only the keys of ENTRY_EXTRAS. */
    public const string UPDATE_ENTRY_EXTRAS = 'pc_theme_release_update_entry_extras';
    /** The View details sheet of a managed plugin (stdClass; args: basename, ItemStatus). */
    public const string PLUGIN_INFORMATION = 'pc_theme_release_plugin_information';
    /** Extra pages of this site the post-update check loads (list of URLs; args: key, type). Same host only. */
    public const string PROBE_URLS = 'pc_theme_release_probe_urls';
    /** The post-update check's verdict (array state/detail/skipped; args: key, type). Can only make it worse. */
    public const string PROBE_RESULT = 'pc_theme_release_probe_result';
    /** Seconds a GitHub API call may take (int, 5-120, default 15). */
    public const string GITHUB_API_TIMEOUT = 'pc_theme_release_github_api_timeout';
    /** Seconds a package download may take (int, 30-3600, default 300). */
    public const string GITHUB_DOWNLOAD_TIMEOUT = 'pc_theme_release_github_download_timeout';
    /** Signed deliveries accepted per minute, site-wide (int, 1-1000, default 30). */
    public const string WEBHOOK_RATE_LIMIT = 'pc_theme_release_webhook_rate_limit';
    /** Seconds between two webhook-triggered checks of one repository (int, 0-3600, default 60). */
    public const string WEBHOOK_CHECK_INTERVAL = 'pc_theme_release_webhook_check_interval';
    /** Whether a verified delivery starts a check of its repository (bool; args: GitHub event, payload, Mapping). */
    public const string WEBHOOK_TRIGGERS_CHECK = 'pc_theme_release_webhook_triggers_check';
    /** Whether the current user may use the plugin's screen (bool; args: user id). Can only refuse. */
    public const string CAN_MANAGE = 'pc_theme_release_can_manage';
    /** Rows kept in the Health & log list (int, 10-500, default 50). */
    public const string LOG_SIZE = 'pc_theme_release_log_size';
    /** The items of one of the plugin's Site Health tests (list of HealthItem; args: test id). */
    public const string HEALTH_ITEMS = 'pc_theme_release_health_items';

    /** The update notice fields UPDATE_ENTRY_EXTRAS may add; the version, package, URL and keys stay the plugin's. */
    public const array ENTRY_EXTRAS = ['icons', 'banners', 'banners_rtl', 'tested', 'requires', 'requires_php', 'upgrade_notice'];

    /**
     * Fires an action; a listener that throws is reported and skipped, never stops the plugin's own work.
     *
     * @param non-empty-string $hook
     */
    public static function action(string $hook, mixed ...$args): void
    {
        try {
            do_action($hook, ...$args);
        } catch (\Throwable $error) {
            self::report($hook, $error);
        }
    }

    /**
     * A filtered value, or $default when a listener throws.
     *
     * @param non-empty-string $hook
     */
    public static function filter(string $hook, mixed $default, mixed ...$args): mixed
    {
        try {
            return apply_filters($hook, $default, ...$args);
        } catch (\Throwable $error) {
            self::report($hook, $error);

            return $default;
        }
    }

    /**
     * A filtered integer within [$min, $max]; anything that is not an integer (or a digit string) keeps the default.
     *
     * @param non-empty-string $hook
     */
    public static function int(string $hook, int $default, int $min, int $max, mixed ...$args): int
    {
        $value = self::filter($hook, $default, ...$args);
        if (is_string($value) && 1 === preg_match('/^-?\d+$/', $value)) {
            $value = (int) $value;
        }

        return is_int($value) ? max($min, min($max, $value)) : $default;
    }

    /**
     * A filtered flag; anything but a bool keeps the default.
     *
     * @param non-empty-string $hook
     */
    public static function bool(string $hook, bool $default, mixed ...$args): bool
    {
        $value = self::filter($hook, $default, ...$args);

        return is_bool($value) ? $value : $default;
    }

    /**
     * A filter that can only say no: true only while the plugin itself allows it and no listener returned false.
     *
     * @param non-empty-string $hook
     */
    public static function allows(string $hook, bool $allowed, mixed ...$args): bool
    {
        return $allowed && self::bool($hook, true, ...$args);
    }

    /** A listener's error, for the PHP error log while WP_DEBUG is on (nothing is shown to visitors). */
    private static function report(string $hook, \Throwable $error): void
    {
        if (defined('WP_DEBUG') && true === constant('WP_DEBUG')) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a third-party listener's failure, for the developer.
            error_log(sprintf('ProCoders Release: a callback of %s failed: %s', $hook, $error->getMessage()));
        }
    }
}
