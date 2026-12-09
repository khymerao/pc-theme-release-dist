<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Domain\Release;

use ProCoders\ThemeRelease\Core\GitHub\GitHubClient;
use ProCoders\ThemeRelease\Core\GitHub\RepoName;
use ProCoders\ThemeRelease\Core\Support\Keys;
use ProCoders\ThemeRelease\Core\Support\PackageType;
use ProCoders\ThemeRelease\Core\Support\Storage;
use ProCoders\ThemeRelease\Core\Support\ValidationError;

/**
 * Core's `update_themes` site transient, as far as the plugin's own entries are concerned: the entry
 * shape, which entries are the plugin's, re-saving and stripping them.
 */
final class UpdateTransient
{
    /** Set on every `update_themes` entry this plugin writes, so only those are ever withdrawn (audit S5). */
    public const string ENTRY_MARKER = 'pc_theme_release_managed';
    /** wordpress.org's update checks, as `host/path/` (matched on the parsed URL, review F3). */
    public const string WPORG_THEME_CHECK = 'api.wordpress.org/themes/update-check/';
    public const string WPORG_PLUGIN_CHECK = 'api.wordpress.org/plugins/update-check/';
    private const string FILTER = 'pre_set_site_transient_update_themes';
    private const string PLUGINS_FILTER = 'pre_set_site_transient_update_plugins';

    /** @var list<string> repositories of the stored mappings while stripOwnEntries() runs */
    private static array $stripRepos = [];

    /**
     * One theme's entry as core reads it.
     *
     * @return array<string, mixed>
     */
    public static function entry(string $stylesheet, string $version, string $url, string $package, bool $marked): array
    {
        $entry = [
            'theme' => $stylesheet,
            'new_version' => $version,
            'url' => $url,
            'package' => $package,
            'requires' => '',
            'requires_php' => '',
        ];
        if ($marked) {
            $entry[self::ENTRY_MARKER] = true;
        }

        return $entry;
    }

    /**
     * The update entry of one item for its type's transient: an array for themes, an object for plugins.
     *
     * @return array<string, mixed>|\stdClass
     */
    public static function entryFor(PackageType $type, string $key, string $version, string $url, string $package): array|\stdClass
    {
        return PackageType::Plugin === $type ? self::pluginEntry($key, $version, $url, $package, true) : self::entry($key, $version, $url, $package, true);
    }

    /** One of wordpress.org's update checks (`host/path/`), by the parsed URL, never by a substring of the whole URL. */
    public static function isWpOrgCheck(mixed $url, string $check): bool
    {
        if (! is_string($url)) {
            return false;
        }
        $parts = parse_url($url);
        [$host, $path] = explode('/', $check, 2);

        return is_array($parts)
            && in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            && $host === strtolower($parts['host'] ?? '')
            && ! isset($parts['user'])
            && ! isset($parts['port'])
            && str_starts_with($parts['path'] ?? '', '/' . $path);
    }

    /**
     * wordpress.org's plugin update check without the mapped plugins (spec R5c, R1): no private plugin name leaves the
     * site, and no same-slug plugin or translation is offered for them. The caller checked the URL.
     *
     * @param array<mixed> $args
     * @param list<string> $mapped
     * @return array<mixed>
     */
    public static function stripPluginCheck(array $args, array $mapped): array
    {
        if ([] === $mapped || ! is_array($args['body'] ?? null) || ! is_string($args['body']['plugins'] ?? null)) {
            return $args;
        }
        $request = json_decode($args['body']['plugins'], true);
        if (! is_array($request)) {
            return $args;
        }
        if (is_array($request['plugins'] ?? null)) {
            $request['plugins'] = array_diff_key($request['plugins'], array_flip($mapped));
        }
        if (is_array($request['active'] ?? null)) {
            $request['active'] = array_values(array_diff($request['active'], $mapped));
        }
        $args['body']['plugins'] = (string) wp_json_encode($request);

        return $args;
    }

    public static function pluginEntry(string $basename, string $version, string $url, string $package, bool $marked): \stdClass
    {
        $entry = new \stdClass();
        $entry->id = $url;
        $entry->slug = dirname($basename);
        $entry->plugin = $basename;
        $entry->new_version = $version;
        $entry->url = $url;
        $entry->package = $package;
        $entry->icons = [];
        $entry->banners = [];
        $entry->banners_rtl = [];
        $entry->tested = '';
        $entry->requires_php = '';
        $entry->compatibility = new \stdClass();
        if ($marked) {
            $entry->{self::ENTRY_MARKER} = true;
        }

        return $entry;
    }

    /**
     * Re-runs the transients through core's set path so the plugin's filters re-inject; touches nothing but
     * `update_themes` and (when the plugin manages plugins) `update_plugins`.
     */
    public static function refresh(): void
    {
        $current = get_site_transient('update_themes');
        if (is_object($current)) {
            set_site_transient('update_themes', $current);
        }
        // Only while plugins are managed or an entry of the plugin is still listed: a themes-only site rewrites
        // nothing more than 1.7.x did.
        $plugins = get_site_transient('update_plugins');
        if (is_object($plugins) && (self::hasMarked($plugins) || [] !== get_option(Keys::PLUGINS, []))) {
            set_site_transient('update_plugins', $plugins);
        }
    }

    /**
     * Removes every entry this plugin wrote (deactivation, uninstall). The stored mappings tell which
     * unmarked (v1.0.0) entries are the plugin's, so this runs before the options are deleted.
     */
    public static function stripOwnEntries(Storage $storage): void
    {
        self::$stripRepos = self::storedRepos($storage);
        $current = get_site_transient('update_themes');
        if (is_object($current)) {
            // On deactivation the plugin is still loaded and its own filter rewrites this write: strip after it.
            add_filter(self::FILTER, [self::class, 'strip'], PHP_INT_MAX);
            set_site_transient('update_themes', $current);
            remove_filter(self::FILTER, [self::class, 'strip'], PHP_INT_MAX);
        }
        $plugins = get_site_transient('update_plugins');
        if (is_object($plugins) && self::hasMarked($plugins)) {
            add_filter(self::PLUGINS_FILTER, [self::class, 'strip'], PHP_INT_MAX);
            set_site_transient('update_plugins', $plugins);
            remove_filter(self::PLUGINS_FILTER, [self::class, 'strip'], PHP_INT_MAX);
        }
    }

    /** Whether a transient holds any entry this plugin marked (`update_plugins` is only rewritten then). */
    private static function hasMarked(object $transient): bool
    {
        foreach (['response', 'no_update'] as $list) {
            foreach (isset($transient->$list) && is_array($transient->$list) ? $transient->$list : [] as $entry) {
                if (self::isMarked($entry)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** An entry (array for themes, object for plugins) carrying the plugin's marker. */
    public static function isMarked(mixed $entry): bool
    {
        if (is_array($entry)) {
            return true === ($entry[self::ENTRY_MARKER] ?? null);
        }

        return is_object($entry) && true === ($entry->{self::ENTRY_MARKER} ?? null);
    }

    /** Filter callback while stripOwnEntries() rewrites the transient. */
    public static function strip(mixed $transient): mixed
    {
        return self::stripOwn($transient, self::$stripRepos);
    }

    /**
     * Removes every entry this plugin wrote from a transient value.
     *
     * @param list<string> $repos owner/repo of the stored mappings, to recognise unmarked entries of v1.0.0
     */
    public static function stripOwn(mixed $transient, array $repos = []): mixed
    {
        if (! $transient instanceof \stdClass) {
            return $transient;
        }
        foreach (['response', 'no_update'] as $list) {
            if (isset($transient->$list) && is_array($transient->$list)) {
                $transient->$list = array_filter($transient->$list, static fn (mixed $entry): bool => ! self::isOwnEntry($entry, $repos));
            }
        }

        return $transient;
    }

    /**
     * An entry this plugin wrote: marked, or (written by v1.0.0, before the marker) an own-form package
     * of a repository that is mapped here.
     *
     * @param list<string> $repos owner/repo, lower case
     */
    public static function isOwnEntry(mixed $entry, array $repos = []): bool
    {
        if (self::isMarked($entry)) {
            return true;
        }
        if (! is_array($entry)) {
            return false;
        }
        $package = is_string($entry['package'] ?? null) ? $entry['package'] : '';
        if ([] === $repos || 1 !== preg_match(GitHubClient::PACKAGE_PATTERN, $package, $m)) {
            return false;
        }

        return in_array(strtolower(rawurldecode($m[1]) . '/' . rawurldecode($m[2])), $repos, true);
    }

    /** @return list<string> */
    private static function storedRepos(Storage $storage): array
    {
        $repos = [];
        foreach ($storage->getArray(Keys::THEMES) as $data) {
            try {
                $repos[] = RepoName::fromString(is_array($data) && is_string($data['repo'] ?? null) ? $data['repo'] : '')->full();
            } catch (ValidationError) {
                continue;
            }
        }

        return $repos;
    }
}
