<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Core\Support;

/**
 * Every option, transient, hook and constant name the plugin owns, in one place.
 */
final class Keys
{
    public const string PREFIX = 'pc_theme_release_';
    public const string SETTINGS = 'pc_theme_release_settings';
    public const string SECRETS = 'pc_theme_release_secrets';
    /** Set once every stored secret is bound to its slot; kept when the secrets are deleted (audit S9). */
    public const string SECRETS_FORMAT = 'pc_theme_release_secrets_format';
    public const string THEMES = 'pc_theme_release_themes';
    /** Plugin mappings (basename => the same shape as a theme mapping); a new key, so 1.7.x code never sees them (plan R9). */
    public const string PLUGINS = 'pc_theme_release_plugins';
    /** Per-mapping fields that 1.7.x did not have (own-token flag, failed-tag memory, verification mark), by item key. */
    public const string ITEMS = 'pc_theme_release_items';
    /** Per-item GitHub tokens (encrypted, bound to the item, its repository and the site host), by item key. */
    public const string ITEM_TOKENS = 'pc_theme_release_item_tokens';
    /** Rate limit and expiry of each per-item token (the shared token keeps its entries in STATE). */
    public const string TOKEN_STATE = 'pc_theme_release_token_state';
    /** Per-plugin webhook secrets (encrypted, bound to the plugin and its repository), by basename. */
    public const string PLUGIN_SECRETS = 'pc_theme_release_plugin_secrets';
    /** Updates whose post-update check has not given its verdict yet, by item key (plan R3). */
    public const string PENDING = 'pc_theme_release_pending';
    /**
     * The progress record of an item's latest update (step, state, times, messages), one option per item: this prefix
     * plus md5 of the item key. Its own option, so a step write never races the ITEMS or PENDING options.
     */
    public const string PROGRESS_PREFIX = 'pc_theme_release_progress_';
    /**
     * The storage schema (2 since plugins); 1.7.x had none. The upgrade is additive (plan R9): every 1.7.x option keeps
     * its bytes and meaning, so nothing is converted; the marker is written with the first value of a schema-2 option.
     */
    public const string SCHEMA = 'pc_theme_release_schema';
    public const int SCHEMA_VERSION = 2;
    public const string STATE = 'pc_theme_release_state';
    public const string LOG = 'pc_theme_release_log';
    public const string RATE_WINDOW = 'pc_theme_release_webhook_window';
    public const string DELIVERY_PREFIX = 'pc_theme_release_dlv_';
    public const string COMPARE_PREFIX = 'pc_theme_release_cmp_';
    /** A just-generated theme webhook secret (encrypted), per user and theme, for one display (removed with the PREFIX transients). */
    public const string SECRET_SHOWN_PREFIX = 'pc_theme_release_whsec_';
    /** The plugin's own update lookup (site option, network-wide; deleted on uninstall). */
    public const string SELF_UPDATE = 'pc_theme_release_self_update';
    public const string CRON_HOOK = 'pc_theme_release_check';
    public const string LOCK = 'pc_theme_release';
    /** The old Appearance → Theme Release page; now the top-level menu's first page (Themes) keeps this slug. */
    public const string PAGE_SLUG = 'pc-theme-release';
    public const string REST_NAMESPACE = 'pc-theme-release/v1';

    /** Scalar entries of the STATE option, next to its "repos" map. */
    public const string RATE_LIMITED_UNTIL = 'rate_limited_until';
    public const string TOKEN_EXPIRES_AT = 'token_expires_at';
    public const string LAST_CRON_AT = 'last_cron_at';
    public const string LAST_WEBHOOK_AT = 'last_webhook_at';
    public const string LAST_CHECK_AT = 'last_check_at';

    public const string CONST_CHANNEL = 'PC_THEME_RELEASE_CHANNEL';
    public const string CONST_TOKEN = 'PC_THEME_RELEASE_GITHUB_TOKEN';
    public const string CONST_WEBHOOK_SECRET = 'PC_THEME_RELEASE_WEBHOOK_SECRET';

    /** @return list<string> The options schema 2 added; writing one records the schema. */
    public static function schemaOptions(): array
    {
        return [self::PLUGINS, self::ITEMS, self::ITEM_TOKENS, self::TOKEN_STATE, self::PLUGIN_SECRETS, self::PENDING];
    }

    /** @return list<string> Options removed on uninstall. */
    public static function options(): array
    {
        return [
            self::SETTINGS, self::SECRETS, self::SECRETS_FORMAT, self::THEMES, self::STATE, self::LOG,
            self::PLUGINS, self::ITEMS, self::ITEM_TOKENS, self::TOKEN_STATE, self::PLUGIN_SECRETS, self::PENDING, self::SCHEMA,
        ];
    }
}
