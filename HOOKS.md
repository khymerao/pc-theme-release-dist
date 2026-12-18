# Hooks

Actions and filters ProCoders Release offers to other code (a must-use plugin, the theme's `functions.php`, a
site plugin). Every name starts with `pc_theme_release_`; the constants are in `src/Core/Support/Hooks.php`.

Rules that hold for every hook:

- **A listener's error never stops the plugin.** An action listener or filter callback that throws is skipped (the
  message goes to the PHP error log while `WP_DEBUG` is on) and an update, check or webhook carries on; a filter then
  keeps its default.
- **Filtered numbers are clamped** to the range given below, flags must be real `bool`s, and a value of the wrong type
  keeps the default.
- **Trust stays with the plugin.** The filters that guard offers, installs and access (`offer_allowed`, `pre_install`,
  `can_manage`, `probe_result`) can only narrow what the plugin allows, never widen it. No hook can change a token, a
  webhook secret, the update source, the GitHub hosts, the package URL or the signature check.
- Arguments named *type* are `theme` or `plugin`; *key* is a theme's stylesheet (folder) or a plugin's basename
  (`folder/file.php`); *repo* is `owner/name`; *mode* is `update`, `rollback`, `switch` or `install`.
- `Mapping`, `RepoState`, `ChannelRelease` and `ItemStatus` arguments are the plugin's read-only value objects
  (`ProCoders\ThemeRelease\Domain\…`): read their public properties (`$mapping->key`, `$mapping->repo->full()`,
  `$mapping->type->value`, `$release->tag`, `$release->sha`), never store them.

## Actions

| Action | Arguments | When |
|---|---|---|
| `pc_theme_release_loaded` | – | The plugin registered its hooks (`plugins_loaded`). Not on a network's other sites, where it stays inert. |
| `pc_theme_release_activated` | – | The plugin was activated (main site). |
| `pc_theme_release_deactivated` | `bool $network_wide` | The plugin was deactivated. |
| `pc_theme_release_uninstall` | – | Uninstall, **before** the plugin's options and backups are deleted. |
| `pc_theme_release_log_event` | `string $event, string $repo, string $tag, int $http, string $detail` | A row was written to **Health & log** (every event of the plugin: `updated`, `rolled_back`, `auto_rollback`, `cron_checked`, `check_now_failed`, `webhook_ping`, `mapping_added`, …). The values are the cleaned ones that were stored: never a token or a secret. |
| `pc_theme_release_log_event_{event}` | `string $repo, string $tag, int $http, string $detail` | The same row, for one event code, e.g. `pc_theme_release_log_event_auto_rollback`. |
| `pc_theme_release_before_check` | `string $trigger` | A round over every repository starts (`cron`, `check_now`). |
| `pc_theme_release_after_check` | `string $trigger, int $checked` | That round ended; the update notices are rebuilt. |
| `pc_theme_release_repo_checked` | `Mapping $item, RepoState $state, string $trigger` | One repository was checked (also `webhook`, `mapping_added`, `branches_saved`, `theme_folder_changed`). `$state->offerable` is the newest release of the channel (or `null`). |
| `pc_theme_release_repo_check_failed` | `Mapping $item, string $error, int $http, string $trigger` | One repository could not be checked: `$error` is a code such as `rate_limited`, `not_found`, `transport`, `repo_replaced`. |
| `pc_theme_release_release_found` | `Mapping $item, ChannelRelease $release, ChannelRelease $previous, string $trigger` | A check found a **newer** channel release than the one known before (not on a repository's first check, nor after a channel or branch change). Whether it is offered still depends on the installed version, freeze and the other rules. |
| `pc_theme_release_github_response` | `string $url, int $status` | A GitHub answer arrived. The URL has no query string (codeload's temporary token stays out). |
| `pc_theme_release_github_rate_limited` | `int $until, bool $anonymous` | GitHub's rate limit was reached; calls wait until `$until` (Unix time). |
| `pc_theme_release_webhook_received` | `string $event, array $payload, Mapping $item` | A delivery signed with the item's secret, seen for the first time (pings and every other event included). Runs before the plugin's own handling. |
| `pc_theme_release_webhook_refused` | `int $status, WP_REST_Request $request` | A delivery was refused (`401` bad signature or unknown repository, `405`, `413`, `415`, `400`, `429`). Treat the request as untrusted. |
| `pc_theme_release_before_install` | `string $key, string $type, string $tag, string $sha, string $mode` | Core is about to replace the item's files (after the backup, before the copy). |
| `pc_theme_release_installed` | `string $key, string $type, string $tag, string $sha, string $mode, string $repo` | An item was updated, rolled back, switched or (plugins) installed from its repository, and recorded. For updates the post-update check still follows. |
| `pc_theme_release_install_failed` | `string $key, string $type, string $tag, string $repo` | Core could not install the package. |
| `pc_theme_release_verified` | `string $key, string $type, string $state, string $tag, string $detail` | The post-update check's verdict: `pass`, `fatal` (rolled back, or no backup to restore) or `unknown` (not verified). `$detail` is the short error (`E_ERROR in file.php`). |
| `pc_theme_release_auto_rolled_back` | `string $key, string $type, string $tag, string $detail` | The previous version was put back automatically (a fatal error, or an update that never finished). |
| `pc_theme_release_item_added` | `Mapping $item` | A theme or plugin was added (or a plugin installed from its repository). |
| `pc_theme_release_item_removed` | `Mapping $item` | A theme or plugin was removed from the plugin (its files stay), or a mapped plugin was deleted. |
| `pc_theme_release_admin_action` | `string $action, string $message, string $key` | An action of the plugin's screen succeeded (`pctr_save_settings`, `pctr_check_now`, `pctr_unfreeze`, …; `pctr_update_now` with `update_done` or `update_failed` for the Update now window's run); `$message` is its result code, `$key` the item or `""`. Tokens and secrets are never passed. |
| `pc_theme_release_admin_action_failed` | `string $action, string $reason, string $key` | The action was refused (`invalid_branch`, `mapping_gone`, `host_changed`, …). |
| `pc_theme_release_admin_tab_before` | `string $tab` | Above a tab's content on the plugin's screen (`themes`, `settings`, `health`). Escape what you print. |
| `pc_theme_release_admin_tab_after` | `string $tab` | Below it. |

## Filters

| Filter | Value | Arguments | Default and bounds |
|---|---|---|---|
| `pc_theme_release_offer_allowed` | `bool` | `string $tag, string $key, string $type, string $repo` | `true`. Return `false` to hold an available release back (a change freeze, office hours). It cannot add an offer. **Change version** stays available; use `pre_install` to stop that too. |
| `pc_theme_release_pre_install` | `null` | `string $key, string $type, string $tag, string $sha, string $mode` | Return a `WP_Error` to stop the run before the lock, the download or any file change (logged as `install_vetoed`); its message is shown on the update screen. Anything else lets it go on. Applies to updates, rollbacks, switches and installs. |
| `pc_theme_release_update_entry_extras` | `array` | `string $type, string $key, ItemStatus $status` | `[]`. Extra fields of the item's update notice entry: only `icons`, `banners`, `banners_rtl`, `tested`, `requires`, `requires_php`, `upgrade_notice`, each a string or a list of strings. The version, package and URL stay the plugin's. |
| `pc_theme_release_plugin_information` | `stdClass` | `string $basename, ItemStatus $status` | The **View details** sheet of a managed plugin (add `sections`, `banners`, `requires`, …). Anything but an object keeps the sheet. |
| `pc_theme_release_probe_urls` | `string[]` | `string $key, string $type` | `[]`. More pages of **this site** the post-update check loads (and the check before the update, so a rollback needs them to have worked before): http(s) on the host of `home_url()` only, at most 10, within the check's 60 s budget. |
| `pc_theme_release_probe_result` | `array{state, detail, skipped}` | `string $key, string $type` | The verdict of the check (before and after an update). A listener may only make it worse: `pass` → `unknown`/`fatal`, `unknown` → `fatal`; `fatal` after an update rolls back. Its `detail` (100 characters) goes to the log. |
| `pc_theme_release_github_api_timeout` | `int` | – | 15 s, 5–120. |
| `pc_theme_release_github_download_timeout` | `int` | – | 300 s, 30–3600. |
| `pc_theme_release_webhook_rate_limit` | `int` | – | 30 signed deliveries a minute, site-wide; 1–1000. |
| `pc_theme_release_webhook_check_interval` | `int` | – | 60 s between two webhook-triggered checks of one repository; 0 (no pause) to 3600. |
| `pc_theme_release_webhook_triggers_check` | `bool` | `string $event, array $payload, Mapping $item` | `true` for tag events (`create` of a tag, `push` of a tag). Return `true` to let other verified events (a `release`, a branch `push`) check the repository too: a check only reads GitHub, and the interval above still applies. |
| `pc_theme_release_can_manage` | `bool` | `int $user_id` | Whether the user may use the plugin's screen and actions. Only narrows: users without `manage_options` and `update_themes` (and, on a network, super admin) stay out. |
| `pc_theme_release_log_size` | `int` | – | 50 rows in **Health & log**; 10–500. |
| `pc_theme_release_health_items` | `HealthItem[]` | `string $test` | The lines of one Site Health test (`pc_theme_release_config`, `_cron`, `_repos`, `_webhook`). Add `new ProCoders\ThemeRelease\Domain\Status\HealthItem( 'good'\|'recommended'\|'critical', 'code', 'Text.' )`; other values are dropped. |

## Examples

Slack message when a release is installed or rolled back:

```php
add_action( 'pc_theme_release_installed', function ( $key, $type, $tag, $sha, $mode, $repo ) {
    wp_remote_post( MY_SLACK_WEBHOOK, [ 'body' => wp_json_encode( [ 'text' => "{$repo} {$tag} ({$mode}) on " . home_url() ] ) ] );
}, 10, 6 );

add_action( 'pc_theme_release_auto_rolled_back', function ( $key, $type, $tag, $detail ) {
    wp_mail( get_option( 'admin_email' ), "Rolled back {$key} {$tag}", $detail );
}, 10, 4 );
```

No updates on Fridays, and nothing installed outside 18:00–23:00:

```php
add_filter( 'pc_theme_release_offer_allowed', fn ( $allowed ) => $allowed && 'Fri' !== wp_date( 'D' ) );

add_filter( 'pc_theme_release_pre_install', function ( $veto ) {
    $hour = (int) wp_date( 'G' );
    return ( $hour >= 18 && $hour < 23 ) ? $veto : new WP_Error( 'window', 'Updates run between 18:00 and 23:00.' );
} );
```

Check the shop's checkout after every update, and roll back when it has no form:

```php
add_filter( 'pc_theme_release_probe_urls', fn ( $urls ) => array_merge( $urls, [ home_url( '/checkout/' ) ] ) );

add_filter( 'pc_theme_release_probe_result', function ( $verdict ) {
    $page = wp_remote_retrieve_body( wp_remote_get( home_url( '/checkout/' ) ) );
    return str_contains( $page, 'woocommerce-checkout' ) ? $verdict : [ 'state' => 'fatal', 'detail' => 'checkout form missing' ] + $verdict;
} );
```

Only two named admins may use the screen:

```php
add_filter( 'pc_theme_release_can_manage', fn ( $allowed, $user_id ) => $allowed && in_array( $user_id, [ 1, 7 ], true ), 10, 2 );
```

A GitHub release (not only its tag) refreshes the offers:

```php
add_filter( 'pc_theme_release_webhook_triggers_check', fn ( $check, $event ) => $check || 'release' === $event, 10, 2 );
```
