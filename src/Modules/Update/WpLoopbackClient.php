<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Update;

/** The loopback probe through core's HTTP API. */
final class WpLoopbackClient implements LoopbackClient
{
    public function get(string $url, array $args): ?array
    {
        $response = wp_remote_get($url, $args);
        if (is_wp_error($response)) {
            return null;
        }

        return ['status' => (int) wp_remote_retrieve_response_code($response), 'body' => (string) wp_remote_retrieve_body($response), 'host' => (string) wp_parse_url($url, PHP_URL_HOST)];
    }
}
