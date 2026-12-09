<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Update;

/**
 * The HTTP boundary of the check after an update: one GET of this site's own front page or wp-admin (a loopback
 * request), with the scrape key in its query. Tested against a fake; WpLoopbackClient in production.
 */
interface LoopbackClient
{
    /**
     * @param array<string, mixed> $args wp_remote_get() arguments (timeout, no redirects, the admin's cookies).
     * @return array{status: int, body: string, host: string}|null The answer and the host it came from; null on a
     *         transport error.
     */
    public function get(string $url, array $args): ?array;
}
