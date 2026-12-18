<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Update;

use ProCoders\ThemeRelease\Core\Support\Environment;
use ProCoders\ThemeRelease\Core\Support\Hooks;
use ProCoders\ThemeRelease\Core\Support\PackageType;
use ProCoders\ThemeRelease\Domain\Package\Plugins;

/**
 * Whether the site still works with an item's installed code (spec D9, D14, D19): the front page and (in an admin
 * request) wp-admin are fetched through core's scrape protocol (the one the plugin and theme editors use), plus, on a
 * network, up to MAX_SITES other sites where the item is active, all within BUDGET seconds. It only observes; the
 * Verifier decides what a result means.
 */
final class SiteProbe
{
    public const string MARK_START = '###### wp_scraping_result_start:';
    public const string MARK_END = '###### wp_scraping_result_end:';
    /** Probes start only within this many seconds after the first one (D19). */
    public const int BUDGET = 60;
    /** Sites probed besides the main site on a network (D14). */
    public const int MAX_SITES = 10;
    /** Pages of this site the `pc_theme_release_probe_urls` filter may add. */
    public const int MAX_EXTRA_URLS = 10;
    /** How bad each verdict is: a filter may move a verdict right, never left. */
    private const array SEVERITY = ['pass' => 0, 'unknown' => 1, 'fatal' => 2];

    public function __construct(
        private readonly LoopbackClient $client,
        private readonly Environment $env,
        private readonly Plugins $plugins,
    ) {
    }

    /**
     * Probes every target of the item within the budget: 'pass' (all true), 'fatal' (one reported an error type) or
     * 'unknown' (anything else), with the error's short detail and the number of targets skipped. The
     * `pc_theme_release_probe_result` filter may then make the verdict worse (a smoke test of its own), never better.
     *
     * @return array{state: string, detail: string, skipped: int}
     */
    public function probe(string $key, PackageType $type): array
    {
        return self::worsened($this->observe($key, $type), $key, $type);
    }

    /**
     * The verdict a `pc_theme_release_probe_result` listener returned, when it is at least as bad as the probe's own:
     * "pass" may become "unknown" or "fatal", "unknown" may become "fatal", "fatal" stays. The skipped count stays.
     *
     * @param array{state: string, detail: string, skipped: int} $verdict
     * @return array{state: string, detail: string, skipped: int}
     */
    private static function worsened(array $verdict, string $key, PackageType $type): array
    {
        $filtered = Hooks::filter(Hooks::PROBE_RESULT, $verdict, $key, $type->value);
        if (! is_array($filtered)) {
            return $verdict;
        }
        $state = is_string($filtered['state'] ?? null) ? $filtered['state'] : '';
        if (! isset(self::SEVERITY[$state]) || self::SEVERITY[$state] <= self::SEVERITY[$verdict['state']]) {
            return $verdict;
        }
        $detail = is_string($filtered['detail'] ?? null) ? $filtered['detail'] : '';

        return ['state' => $state, 'detail' => substr(trim($detail), 0, 100), 'skipped' => $verdict['skipped']];
    }

    /**
     * Pages of this site the `pc_theme_release_probe_urls` filter adds to the check (a shop's checkout, a landing
     * page): http(s) URLs on the host of home_url() only, at most MAX_EXTRA_URLS, none twice.
     *
     * @param list<string> $known
     * @return list<string>
     */
    private static function extraUrls(string $key, PackageType $type, array $known): array
    {
        $urls = Hooks::filter(Hooks::PROBE_URLS, [], $key, $type->value);
        $host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        $extra = [];
        foreach (is_array($urls) ? $urls : [] as $url) {
            if (! is_string($url) || in_array($url, $known, true) || in_array($url, $extra, true)) {
                continue;
            }
            $scheme = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));
            if (in_array($scheme, ['http', 'https'], true) && '' !== $host && strtolower((string) wp_parse_url($url, PHP_URL_HOST)) === $host) {
                $extra[] = $url;
            }
        }

        return array_slice($extra, 0, self::MAX_EXTRA_URLS);
    }

    /**
     * The probes themselves (see probe()).
     *
     * @return array{state: string, detail: string, skipped: int}
     */
    private function observe(string $key, PackageType $type): array
    {
        $targets = [[0, home_url('/')]];
        if (is_admin() && ! wp_doing_cron() && ! (defined('WP_CLI') && true === constant('WP_CLI'))) {
            $targets[] = [0, admin_url()];
        }
        foreach (self::extraUrls($key, $type, array_column($targets, 1)) as $url) {
            $targets[] = [0, $url];
        }
        // On a network: the other sites where the item is active, at most MAX_SITES; the rest count "not verified" (D19).
        [$sites, $more] = $this->otherSites($key, $type);
        foreach ($sites as $siteId) {
            $targets[] = [$siteId, get_home_url($siteId, '/')];
        }
        $start = $this->env->now();
        $state = $more > 0 ? 'unknown' : 'pass';
        $skipped = $more;
        foreach ($targets as [$siteId, $url]) {
            $elapsed = $this->env->now() - $start;
            if ($elapsed >= self::BUDGET) {
                $skipped++;
                $state = 'unknown';
                continue;
            }
            $result = $this->probeOne($url, max(1, min(10, self::BUDGET - $elapsed)), $siteId);
            if ('fatal' === $result['state']) {
                return ['state' => 'fatal', 'detail' => $result['detail'], 'skipped' => $skipped];
            }
            if ('pass' !== $result['state']) {
                $state = 'unknown';
            }
        }

        return ['state' => $state, 'detail' => '', 'skipped' => $skipped];
    }

    /**
     * The other sites of the network where the item is active (a network-active plugin: every site; a plugin: the
     * sites whose active_plugins hold it; a theme: the sites whose stylesheet or template it is), the main site
     * excluded: the first MAX_SITES ids, and how many more there are.
     *
     * @return array{0: list<int>, 1: int}
     */
    public function otherSites(string $key, PackageType $type): array
    {
        if (! is_multisite()) {
            return [[], 0];
        }
        $plugin = PackageType::Plugin === $type;
        $network = $plugin && $this->plugins->networkActive($key);
        $ids = get_sites(['fields' => 'ids', 'number' => 0, 'site__not_in' => [get_main_site_id()], 'archived' => 0, 'deleted' => 0, 'spam' => 0]);
        $active = [];
        foreach ((array) $ids as $id) {
            $id = (int) $id;
            if ($network || self::activeOn($id, $key, $plugin)) {
                $active[] = $id;
            }
        }

        return [array_slice($active, 0, self::MAX_SITES), max(0, count($active) - self::MAX_SITES)];
    }

    private static function activeOn(int $siteId, string $key, bool $plugin): bool
    {
        if ($plugin) {
            $active = get_blog_option($siteId, 'active_plugins', []);

            return is_array($active) && in_array($key, $active, true);
        }

        return get_blog_option($siteId, 'stylesheet', '') === $key || get_blog_option($siteId, 'template', '') === $key;
    }

    /**
     * One probe; $siteId 0 is this site. Another site's load.php reads the scrape key from its own transients, so the
     * key is stored there (switch_to_blog) for the probe and removed after it.
     *
     * @return array{state: string, detail: string}
     */
    private function probeOne(string $url, int $timeout, int $siteId = 0): array
    {
        $upgrading = self::maintenanceStart();
        // During core's maintenance (bulk run) only key md5($upgrading) / nonce $upgrading passes it (load.php).
        $key = null === $upgrading ? md5(wp_generate_password(32, false)) : md5((string) $upgrading);
        $nonce = null === $upgrading ? wp_generate_password(32, false) : (string) $upgrading;
        self::onSite($siteId, static fn (): bool => set_transient('scrape_key_' . $key, $nonce, 60));
        $admin = str_starts_with($url, admin_url());
        $args = ['timeout' => $timeout, 'redirection' => 0, 'cookies' => $admin ? self::authCookies() : [], 'headers' => ['Cache-Control' => 'no-cache']];
        $response = $this->client->get(add_query_arg(['wp_scrape_key' => $key, 'wp_scrape_nonce' => $nonce], $url), $args);
        self::onSite($siteId, static fn (): bool => delete_transient('scrape_key_' . $key));
        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        if (null === $response || 200 !== $response['status'] || strtolower($response['host']) !== $host) {
            return ['state' => 'unknown', 'detail' => ''];
        }
        $startMark = self::MARK_START . $key . ' ######';
        $endMark = self::MARK_END . $key . ' ######';
        $from = strpos($response['body'], $startMark);
        $to = strpos($response['body'], $endMark);
        if (false === $from || false === $to || $to < $from) {
            return ['state' => 'unknown', 'detail' => ''];
        }
        $json = json_decode(substr($response['body'], $from + strlen($startMark), $to - $from - strlen($startMark)), true);
        if (true === $json) {
            return ['state' => 'pass', 'detail' => ''];
        }
        if (is_array($json) && isset($json['type'])) {
            $file = is_string($json['file'] ?? null) ? basename($json['file']) : '';

            return ['state' => 'fatal', 'detail' => self::errorName((int) $json['type']) . ('' === $file ? '' : ' in ' . $file)];
        }

        return ['state' => 'unknown', 'detail' => ''];
    }

    /** Runs $write on another site of the network ($siteId > 0), or here. */
    private static function onSite(int $siteId, \Closure $write): void
    {
        if (0 === $siteId || ! is_multisite()) {
            $write();
            return;
        }
        switch_to_blog($siteId);
        try {
            $write();
        } finally {
            restore_current_blog();
        }
    }

    private static function errorName(int $type): string
    {
        return match ($type) {
            E_ERROR => 'E_ERROR',
            E_PARSE => 'E_PARSE',
            E_COMPILE_ERROR => 'E_COMPILE_ERROR',
            E_CORE_ERROR => 'E_CORE_ERROR',
            E_USER_ERROR => 'E_USER_ERROR',
            E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
            default => 'error ' . $type,
        };
    }

    /** The `$upgrading` time core's maintenance file holds now, or null when the site is not in maintenance. */
    private static function maintenanceStart(): ?int
    {
        $file = ABSPATH . '.maintenance';
        if (! is_file($file)) {
            return null;
        }
        $content = (string) file_get_contents($file);

        return 1 === preg_match('/\$upgrading\s*=\s*(\d+)/', $content, $m) ? (int) $m[1] : null;
    }

    /** @return array<string, string> The current user's WordPress cookies, for the same-host admin probe only. */
    private static function authCookies(): array
    {
        $cookies = [];
        foreach ($_COOKIE as $name => $value) {
            if (is_string($value) && (str_starts_with((string) $name, 'wordpress_') || str_starts_with((string) $name, 'wp-'))) {
                $cookies[(string) $name] = $value;
            }
        }

        return $cookies;
    }
}
