<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Update;

use ProCoders\ThemeRelease\Core\Support\Environment;
use ProCoders\ThemeRelease\Core\Support\FileTree;
use ProCoders\ThemeRelease\Core\Support\Keys;
use ProCoders\ThemeRelease\Core\Support\PackageType;

/**
 * Core's Theme_Upgrader and Plugin_Upgrader with their standard skins (so output, maintenance mode and the temp-backup restore
 * are exactly what Dashboard → Updates does), core's option-based upgrader lock (theme upgrades take
 * none themselves, WP 6.4 class-wp-upgrader.php:1007) and WP_Filesystem.
 */
final class WpCoreUpgrader implements CoreUpgrader
{
    private const int LOCK_TIMEOUT = Environment::RUN_SECONDS;

    public function upgrade(string $key, PackageType $type, string $title): bool|\WP_Error
    {
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        if (PackageType::Plugin === $type) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
            $upgrader = new \Plugin_Upgrader(new \Bulk_Plugin_Upgrader_Skin(['title' => $title]));
            $results = $upgrader->bulk_upgrade([$key]);
            $result = is_array($results) ? ($results[$key] ?? false) : $results;

            return $result instanceof \WP_Error ? $result : (is_array($result) || true === $result);
        }
        require_once ABSPATH . 'wp-admin/includes/theme.php';
        $stylesheet = $key;

        $skin = new \Theme_Upgrader_Skin([
            'theme' => $stylesheet,
            'title' => $title,
        ]);
        $result = (new \Theme_Upgrader($skin))->upgrade($stylesheet);

        return $result instanceof \WP_Error ? $result : true === $result;
    }

    public function updateQuietly(string $key, PackageType $type, \Closure $onMessage): bool|\WP_Error
    {
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        require_once ABSPATH . 'wp-admin/includes/theme.php';
        // Core's automatic skin prints nothing (and hides a credentials form); each line it keeps goes on to the record.
        $skin = new class ($onMessage) extends \Automatic_Upgrader_Skin {
            /** @param \Closure(string): void $onMessage */
            public function __construct(private readonly \Closure $onMessage)
            {
                parent::__construct();
            }

            /** @param string|array<mixed>|\WP_Error $feedback */
            public function feedback($feedback, ...$args): void
            {
                $before = count($this->messages);
                parent::feedback($feedback, ...$args);
                foreach (array_slice($this->messages, $before) as $line) {
                    ($this->onMessage)((string) $line);
                }
            }

            /** The last line core kept (its error, when it stopped). */
            public function last(): string
            {
                $last = end($this->messages);

                return is_string($last) ? $last : '';
            }
        };
        $result = PackageType::Plugin === $type
            ? (new \Plugin_Upgrader($skin))->upgrade($key)
            : (new \Theme_Upgrader($skin))->upgrade($key);
        if ($result instanceof \WP_Error || true === $result) {
            return $result;
        }

        return new \WP_Error('pc_theme_release_not_updated', '' !== $skin->last() ? $skin->last() : __('Nothing was updated.', 'pc-theme-release'));
    }

    public function lockAlive(int $now): bool
    {
        wp_cache_delete(Keys::LOCK . '.lock', 'options');
        $at = get_option(Keys::LOCK . '.lock', false);

        // As core's create_lock() compares: still valid while the lock is younger than its lifetime.
        return is_numeric($at) && (int) $at > $now - self::LOCK_TIMEOUT;
    }

    public function installPlugin(string $package, string $title): bool|\WP_Error
    {
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        // Runs in admin-post.php, which redirects back to the Plugins tab with the outcome: a printing skin sends the
        // headers first (it also flushes every output buffer) and leaves the user on core's bare "Plugin installed"
        // page (found by 6n-plugins). The automatic skin prints nothing and asks for no credentials form.
        $result = (new \Plugin_Upgrader(new \Automatic_Upgrader_Skin()))->install($package);

        return $result instanceof \WP_Error ? $result : true === $result;
    }

    public function acquireLock(): bool
    {
        self::loadUpgrader();

        // Only the lock: keepRunning() is called where files are about to change.
        return \WP_Upgrader::create_lock(Keys::LOCK, self::LOCK_TIMEOUT);
    }

    public function keepRunning(): void
    {
        Environment::keepRunning();
    }

    public function feedback(mixed $upgrader, string $text): void
    {
        if ($upgrader instanceof \WP_Upgrader) {
            $upgrader->skin->feedback(esc_html($text));
        }
    }

    public function refreshLock(int $now): void
    {
        // The option core's create_lock() stores the lock's start time in.
        update_option(Keys::LOCK . '.lock', $now);
    }

    public function releaseLock(): void
    {
        self::loadUpgrader();
        \WP_Upgrader::release_lock(Keys::LOCK);
    }

    public function children(string $dir): array
    {
        $list = self::fs()?->dirlist($dir);

        return is_array($list) ? array_map('strval', array_keys($list)) : [];
    }

    public function isDir(string $path): bool
    {
        return true === self::fs()?->is_dir($path);
    }

    public function isFile(string $path): bool
    {
        return true === self::fs()?->is_file($path);
    }

    public function themeHeaders(string $styleCss): array
    {
        $headers = get_file_data(FileTree::localPath($styleCss, self::fs()), ['name' => 'Theme Name', 'text_domain' => 'Text Domain', 'version' => 'Version']);

        return [
            'name' => (string) ($headers['name'] ?? ''),
            'text_domain' => (string) ($headers['text_domain'] ?? ''),
            'version' => (string) ($headers['version'] ?? ''),
        ];
    }

    public function pluginHeaders(string $mainFile): array
    {
        $headers = get_file_data(FileTree::localPath($mainFile, self::fs()), ['name' => 'Plugin Name', 'version' => 'Version']);

        return [
            'name' => (string) ($headers['name'] ?? ''),
            'version' => (string) ($headers['version'] ?? ''),
        ];
    }

    public function move(string $from, string $to): bool
    {
        return true === self::fs()?->move($from, $to, true);
    }

    public function endMaintenance(mixed $upgrader, string $stylesheet): void
    {
        if (! $upgrader instanceof \Theme_Upgrader || true === $upgrader->bulk) {
            return;
        }
        if (get_stylesheet() !== $stylesheet) {
            return;
        }
        $upgrader->maintenance_mode(false);
    }

    public function startParentMaintenance(mixed $upgrader, string $stylesheet): bool
    {
        if (! $upgrader instanceof \Theme_Upgrader || true === $upgrader->bulk) {
            return false;
        }
        if (get_template() !== $stylesheet || get_stylesheet() === $stylesheet) {
            return false;
        }
        $upgrader->maintenance_mode(true);

        return true;
    }

    public function stopMaintenance(mixed $upgrader): void
    {
        if ($upgrader instanceof \WP_Upgrader) {
            $upgrader->maintenance_mode(false);
        }
    }

    public function deleteWorkingDir(string $remoteSource): void
    {
        $fs = self::fs();
        if (null === $fs) {
            return;
        }
        // Core's own upgrade folder, in the filesystem's paths (FTP and SSH included), as unpack_package() builds it.
        $upgrade = trailingslashit((string) $fs->wp_content_dir()) . 'upgrade/';
        $dir = rtrim($remoteSource, '/\\');
        $name = str_starts_with($dir, $upgrade) ? substr($dir, strlen($upgrade)) : '';
        // Only a direct child of the upgrade folder (one of core's working directories), never the folder itself:
        // no separator, and not a dots-only name such as "." or ".." (review 1, F2).
        if ('' === $name || basename($name) !== $name || '' === trim($name, '.')) {
            return;
        }
        $fs->delete($dir, true);
    }

    private static function loadUpgrader(): void
    {
        if (! class_exists('WP_Upgrader', false)) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        }
    }

    private static function fs(): ?\WP_Filesystem_Base
    {
        global $wp_filesystem;

        return $wp_filesystem instanceof \WP_Filesystem_Base ? $wp_filesystem : null;
    }
}
