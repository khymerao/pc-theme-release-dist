<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Domain\Package;

/**
 * Read access to the installed plugins (get_plugins(), the active lists) for the plugins the plugin can manage:
 * regular plugins in a folder of their own. Must-use plugins, drop-ins, single-file plugins and this plugin itself are
 * never manageable (spec C11, R12).
 */
final class Plugins
{
    /** Git Updater's own header: a plugin carrying it is managed by Git Updater (spec R7). */
    private const string GIT_UPDATER_HEADER = 'GitHub Plugin URI';

    private const string GIT_UPDATER_PLUGIN = 'git-updater/git-updater.php';

    /** @param string $selfBasename This plugin's own basename: never a candidate for management (C11). */
    public function __construct(private readonly string $selfBasename)
    {
    }

    /** @return array<string, array<string, string>> basename → core's header array (Name, Version, UpdateURI, …) */
    public function all(): array
    {
        if (! function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $list = [];
        foreach (get_plugins() as $basename => $headers) {
            $list[(string) $basename] = array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', (array) $headers);
        }

        return $list;
    }

    /** @return array<string, string> Manageable installed basename → display name. */
    public function installed(): array
    {
        $list = [];
        foreach ($this->all() as $basename => $headers) {
            if ($this->manageable($basename)) {
                $list[$basename] = $headers['Name'] ?? $basename;
            }
        }

        return $list;
    }

    /** A plugin in a folder of its own that is not this plugin (C11, R12). */
    public function manageable(string $basename): bool
    {
        return str_contains($basename, '/') && $basename !== $this->selfBasename;
    }

    public function exists(string $basename): bool
    {
        return isset($this->all()[$basename]);
    }

    public function version(string $basename): string
    {
        return $this->all()[$basename]['Version'] ?? '';
    }

    public function name(string $basename): string
    {
        return $this->all()[$basename]['Name'] ?? '';
    }

    /** The `Update URI` header, '' when absent. */
    public function updateUri(string $basename): string
    {
        return trim($this->all()[$basename]['UpdateURI'] ?? '');
    }

    /**
     * Why another updater manages the plugin, or null: Git Updater (active, and the plugin carries its header: the one
     * rule themes follow too, review #9), or an `Update URI` that is not https://github.com/{owner}/{repo} of the
     * mapped repository (spec C26, R7).
     *
     * @return 'git_updater'|'foreign_update_uri'|null
     */
    public function otherUpdater(string $basename, string $repo): ?string
    {
        if (self::gitUpdaterActive() && '' !== $this->gitUpdaterUri($basename)) {
            return 'git_updater';
        }
        $uri = $this->updateUri($basename);
        if ('' === $uri) {
            return null;
        }

        return self::isRepositoryUri($uri, $repo) ? null : 'foreign_update_uri';
    }

    /** `Update URI` names exactly this repository on github.com (case-insensitive, an optional trailing slash or .git). */
    public static function isRepositoryUri(string $uri, string $repo): bool
    {
        $parts = wp_parse_url($uri);
        if (! is_array($parts) || 'github.com' !== strtolower($parts['host'] ?? '') || ! in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true)) {
            return false;
        }
        $path = strtolower(trim((string) ($parts['path'] ?? ''), '/'));
        if (str_ends_with($path, '.git')) {
            $path = substr($path, 0, -4);
        }

        return strtolower($repo) === $path;
    }

    /** @return list<string> Basenames of installed plugins inside $folder. */
    public function inFolder(string $folder): array
    {
        return array_values(array_filter(
            array_map('strval', array_keys($this->all())),
            static fn (string $basename): bool => str_starts_with($basename, $folder . '/'),
        ));
    }

    /** Whether the plugin is network-active (multisite) or active on the current site. */
    public function isActive(string $basename): bool
    {
        return $this->networkActive($basename) || in_array($basename, self::list(get_option('active_plugins', [])), true);
    }

    /** Whether ProCoders Release itself is network-activated (on a single site: false). */
    public function selfNetworkActive(): bool
    {
        return '' !== $this->selfBasename && $this->networkActive($this->selfBasename);
    }

    public function networkActive(string $basename): bool
    {
        if (! is_multisite()) {
            return false;
        }
        $sitewide = get_site_option('active_sitewide_plugins', []);

        return is_array($sitewide) && array_key_exists($basename, $sitewide);
    }

    /**
     * Git Updater is active here, on this site or network-wide: the condition of its header counting, for themes and
     * plugins alike (review #9, one rule).
     */
    public static function gitUpdaterActive(): bool
    {
        if (in_array(self::GIT_UPDATER_PLUGIN, self::list(get_option('active_plugins', [])), true)) {
            return true;
        }
        $sitewide = is_multisite() ? get_site_option('active_sitewide_plugins', []) : [];

        return is_array($sitewide) && array_key_exists(self::GIT_UPDATER_PLUGIN, $sitewide);
    }

    private function gitUpdaterUri(string $basename): string
    {
        $file = WP_PLUGIN_DIR . '/' . $basename;
        if (! is_readable($file)) {
            return '';
        }
        $headers = get_file_data($file, ['uri' => self::GIT_UPDATER_HEADER]);

        return trim((string) ($headers['uri'] ?? ''));
    }

    /** @return list<string> */
    private static function list(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }
}
