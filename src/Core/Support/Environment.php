<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Core\Support;

/**
 * The small WordPress facade: wp-config constants, the site host, the current time, site-timezone
 * dates and keeping a request running while files change. The calls to time(), defined() and constant() stay unqualified: the tests resolve them to
 * namespaced stand-ins (tests/Support/overrides.php).
 */
final class Environment
{
    /** How long a request that changes files may run: the install lock's lifetime. */
    public const int RUN_SECONDS = 600;

    /** Value of a defined constant as string, or null when it is not defined. */
    public function constant(string $name): ?string
    {
        if (! defined($name)) {
            return null;
        }
        $value = constant($name);

        return is_scalar($value) ? (string) $value : null;
    }

    public function isTrue(string $name): bool
    {
        return defined($name) && true === (bool) constant($name);
    }

    /** Host of home_url(), as WordPress reports it. */
    public function siteHost(): string
    {
        $host = wp_parse_url(home_url(), PHP_URL_HOST);

        return is_string($host) ? $host : '';
    }

    /** Current time as a UTC Unix timestamp. */
    public function now(): int
    {
        return time();
    }

    /**
     * Keeps this request running while files change: a closed browser connection (a proxy's timeout, CloudFront
     * answers 504 after about 60 s) no longer stops PHP at its next output, and the time limit is raised to
     * RUN_SECONDS, never lowered (0, no limit, stays).
     */
    public static function keepRunning(): void
    {
        if (function_exists('ignore_user_abort')) {
            ignore_user_abort(true);
        }
        $limit = (int) ini_get('max_execution_time');
        if (function_exists('set_time_limit') && 0 !== $limit && $limit < self::RUN_SECONDS) {
            set_time_limit(self::RUN_SECONDS);
        }
    }

    /** A site-timezone date for display; empty when WordPress cannot format it. */
    public static function date(string $format, int $timestamp): string
    {
        $formatted = wp_date($format, $timestamp);

        return is_string($formatted) ? $formatted : '';
    }
}
