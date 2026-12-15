<?php

/**
 * Plugin Name:       ProCoders Theme Release
 * Description:       Offers channel tags of private or public GitHub theme and plugin repositories as standard WordPress updates (staging or production), with webhook, rollback and freeze.
 * Version:           1.7.11
 * Requires at least: 6.4
 * Requires PHP:      8.3
 * Author:            ProCoders
 * License:           GPL-2.0-or-later
 * Text Domain:       pc-theme-release
 * Update URI:        https://github.com/khymerao/pc-theme-release-dist
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

/**
 * `admin_notices` when vendor/autoload.php is missing (broken upload): explains, never fatals.
 */
function pc_theme_release_missing_autoload_notice(): void
{
    if (! current_user_can('manage_options')) {
        return;
    }
    echo '<div class="notice notice-error"><p>'
        . esc_html__('ProCoders Theme Release is incomplete: vendor/autoload.php is missing. Upload the release ZIP again.', 'pc-theme-release')
        . '</p></div>';
}

if (! is_readable(__DIR__ . '/vendor/autoload.php')) {
    add_action('admin_notices', 'pc_theme_release_missing_autoload_notice');
    return;
}

require_once __DIR__ . '/vendor/autoload.php';

/**
 * Filter `upgrader_pre_install`: before any upgrade replaces files, load every class of this plugin (src/) into memory.
 *
 * WordPress keeps running the plugin code it loaded at the start of the request after the new files are copied in:
 * hooks such as `upgrader_process_complete` and the update transients still call it. A class the old code had not
 * loaded yet would then be read from the new files, and a class renamed or removed in the new version is gone
 * ("Class ... not found", a fatal error on the update screen). With everything loaded up front, the old code finishes
 * the request on its own classes. Runs once per request; the response is returned unchanged.
 *
 * @param mixed $response Installation response so far (true or WP_Error).
 * @return mixed
 */
function pc_theme_release_preload_classes($response)
{
    static $loaded = false;
    if ($loaded || ! is_dir(__DIR__ . '/src')) {
        return $response;
    }
    $loaded = true;
    // The two list tables extend WP_List_Table, which an upgrade request has not loaded.
    if (! class_exists('WP_List_Table', false) && is_readable(ABSPATH . 'wp-admin/includes/class-wp-list-table.php')) {
        require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
    }
    // Every file of src/ by its PSR-4 name (composer.json): src/Domain/Package/InstallRecord.php is
    // ProCoders\ThemeRelease\Domain\Package\InstallRecord.
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/src', FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if (! $file instanceof SplFileInfo || 'php' !== $file->getExtension()) {
            continue;
        }
        $relative = substr($file->getPathname(), strlen(__DIR__ . '/src/'), -4);
        try {
            class_exists('ProCoders\\ThemeRelease\\' . str_replace('/', '\\', $relative));
        } catch (\Throwable $error) {
            unset($error); // A class that cannot load now is loaded later as before.
        }
    }

    return $response;
}

add_filter('upgrader_pre_install', 'pc_theme_release_preload_classes', 1);

register_activation_hook(__FILE__, [\ProCoders\ThemeRelease\Modules\Lifecycle\Module::class, 'onActivate']);
register_deactivation_hook(__FILE__, [\ProCoders\ThemeRelease\Modules\Lifecycle\Module::class, 'onDeactivate']);
add_action('plugins_loaded', [\ProCoders\ThemeRelease\Plugin::class, 'boot']);
