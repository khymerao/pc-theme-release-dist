<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Domain\Release;

use ProCoders\ThemeRelease\Core\Support\Environment;
use ProCoders\ThemeRelease\Core\Support\Hooks;
use ProCoders\ThemeRelease\Core\Support\Keys;
use ProCoders\ThemeRelease\Core\Support\Storage;

/**
 * The last events, for the admin screen. Only event code, repo, tag, HTTP status, time and a short detail
 * (e.g. "style.css 1.5.6"; stored only when there is one, so older rows read it as empty).
 */
final class StatusLog
{
    /** Rows kept by default; the `pc_theme_release_log_size` filter may set 10 to 500. */
    public const int CAP = 50;

    public function __construct(private readonly Storage $storage, private readonly Environment $env)
    {
    }

    public const int DETAIL_MAX = 128;

    public function add(string $event, string $repo = '', string $tag = '', int $httpStatus = 0, string $detail = ''): void
    {
        // Stored rows carry "detail" only when they have one (older rows stay byte-identical).
        $entries = array_map(static fn (array $entry): array => '' === $entry['detail'] ? array_diff_key($entry, ['detail' => true]) : $entry, $this->entries());
        $row = [
            'time' => $this->env->now(),
            'event' => self::clean($event, 64),
            'repo' => self::clean($repo, 201),
            'tag' => self::clean($tag, 128),
            'http' => $httpStatus,
        ];
        $detail = self::cleanDetail($detail);
        if ('' !== $detail) {
            $row['detail'] = $detail;
        }
        array_unshift($entries, $row);
        $this->storage->set(Keys::LOG, array_slice($entries, 0, Hooks::int(Hooks::LOG_SIZE, self::CAP, 10, 500)), false);
        // The row as stored (cleaned), for monitoring and notifications: never a token or a secret.
        Hooks::action(Hooks::LOG_EVENT, $row['event'], $row['repo'], $row['tag'], $row['http'], $detail);
        if ('' !== $row['event']) {
            Hooks::action(Hooks::LOG_EVENT_PREFIX . $row['event'], $row['repo'], $row['tag'], $row['http'], $detail);
        }
    }

    /** @return list<array{time: int, event: string, repo: string, tag: string, http: int, detail: string}> Newest first. */
    public function entries(): array
    {
        $entries = [];
        foreach ($this->storage->getArray(Keys::LOG) as $row) {
            if (is_array($row) && is_int($row['time'] ?? null)) {
                $entries[] = [
                    'time' => $row['time'],
                    'event' => is_string($row['event'] ?? null) ? $row['event'] : '',
                    'repo' => is_string($row['repo'] ?? null) ? $row['repo'] : '',
                    'tag' => is_string($row['tag'] ?? null) ? $row['tag'] : '',
                    'http' => is_int($row['http'] ?? null) ? $row['http'] : 0,
                    'detail' => is_string($row['detail'] ?? null) ? $row['detail'] : '',
                ];
            }
        }

        return $entries;
    }

    /** Letters, digits, spaces and `._/+:-`, at most DETAIL_MAX characters, trimmed. */
    private static function cleanDetail(string $value): string
    {
        return trim(substr((string) preg_replace('/[^A-Za-z0-9 _.\/+:-]/', '', $value), 0, self::DETAIL_MAX));
    }

    private static function clean(string $value, int $max): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9_.\/+-]/', '', $value), 0, $max);
    }
}
