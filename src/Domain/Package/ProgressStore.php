<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Domain\Package;

use ProCoders\ThemeRelease\Core\Support\Keys;
use ProCoders\ThemeRelease\Core\Support\Storage;

/**
 * The progress of an item's latest update (Update now dialog, owner 2026-12-18): which steps it has, which one runs,
 * whether it finished, failed or is still going, and the messages WordPress and the plugin printed meanwhile. One
 * option per item (Keys::PROGRESS_PREFIX), written by the upgrader hooks of every run of the item, whoever started it,
 * and read by the screen and the dialog's poll. Kept after the run until the next run of the item replaces it, or for a
 * day. No personal data, no token: messages are plain text without URL query strings.
 *
 * @phpstan-type Record array{key: string, run: string, tag: string, steps: array<string, string>, state: string, started: int, changed: int, error: string, messages: list<string>}
 */
final class ProgressStore
{
    public const string RUNNING = 'running';
    public const string DONE = 'done';
    public const string FAILED = 'failed';
    /** Derived on read, never stored: a running record whose request holds no lock any more. */
    public const string STOPPED = 'stopped';
    public const string PENDING = 'pending';

    /** The steps in the order core and the plugin run them (WP_Upgrader::run(), Installer). */
    public const array ORDER = ['download', 'baseline', 'package', 'backup', 'install', 'verify', 'done'];

    /** A record whose last change is at least this old (seconds) is dropped. */
    public const int KEEP_SECONDS = 86400;

    private const int MAX_MESSAGES = 60;
    private const int MAX_LENGTH = 400;

    public function __construct(private readonly Storage $storage)
    {
    }

    public static function option(string $key): string
    {
        return Keys::PROGRESS_PREFIX . md5($key);
    }

    /** The step labels, in the owner's words (decision 2). */
    public static function label(string $step): string
    {
        return match ($step) {
            'download' => __('Downloading the package from GitHub', 'pc-theme-release'),
            'baseline' => __('Checking the site before the update', 'pc-theme-release'),
            'package' => __('Checking the package', 'pc-theme-release'),
            'backup' => __('Backup', 'pc-theme-release'),
            'install' => __('Installing', 'pc-theme-release'),
            'verify' => __('Checking the site after the update', 'pc-theme-release'),
            'done' => __('Done', 'pc-theme-release'),
            default => $step,
        };
    }

    /**
     * A new run of $key replaces the record: the planned steps, the first one running. Records of other items a day
     * old or older are dropped here, on this write (reads never delete; removal and uninstall delete theirs).
     *
     * @param list<string> $steps
     */
    public function begin(string $key, string $run, string $tag, array $steps, int $now): void
    {
        foreach ($this->storage->namesWithPrefix(Keys::PROGRESS_PREFIX) as $name) {
            $changed = $this->storage->freshArray($name)['changed'] ?? null;
            if (! is_int($changed) || $now - $changed >= self::KEEP_SECONDS) {
                $this->storage->delete($name);
            }
        }
        $planned = [];
        foreach (self::ORDER as $step) {
            if (in_array($step, $steps, true)) {
                $planned[$step] = [] === $planned ? self::RUNNING : self::PENDING;
            }
        }
        $this->write(['key' => $key, 'run' => $run, 'tag' => $tag, 'steps' => $planned, 'state' => self::RUNNING, 'started' => $now, 'changed' => $now, 'error' => '', 'messages' => []]);
    }

    /** $step starts: every step before it is done. A step the run did not plan is ignored. */
    public function step(string $key, string $step, int $now): void
    {
        $record = $this->runningRecord($key);
        if (null === $record || ! isset($record['steps'][$step])) {
            return;
        }
        foreach ($record['steps'] as $id => $state) {
            if ($id === $step) {
                break;
            }
            $record['steps'][$id] = self::DONE;
        }
        $record['steps'][$step] = self::RUNNING;
        $record['changed'] = $now;
        $this->write($record);
    }

    /** One line of what WordPress or the plugin said, as plain text. */
    public function message(string $key, string $text, int $now): void
    {
        $record = $this->runningRecord($key);
        $line = self::plain($text);
        if (null === $record || '' === $line) {
            return;
        }
        $record['messages'][] = $line;
        $record['messages'] = array_slice($record['messages'], -self::MAX_MESSAGES);
        $record['changed'] = $now;
        $this->write($record);
    }

    /** The run stopped at its current step; $error is the reason when it is not the Status column's ('' then). */
    public function fail(string $key, string $error, int $now): void
    {
        $record = $this->runningRecord($key);
        if (null === $record) {
            return;
        }
        $marked = false;
        foreach ($record['steps'] as $id => $state) {
            if (self::RUNNING === $state) {
                $record['steps'][$id] = self::FAILED;
                $marked = true;
            }
        }
        if (! $marked && [] !== $record['steps']) {
            $record['steps'][(string) array_key_first($record['steps'])] = self::FAILED;
        }
        $record['state'] = self::FAILED;
        $record['error'] = self::plain($error);
        $record['changed'] = $now;
        $this->write($record);
    }

    /** Every step done. */
    public function finish(string $key, int $now): void
    {
        $record = $this->runningRecord($key);
        if (null === $record) {
            return;
        }
        foreach (array_keys($record['steps']) as $id) {
            $record['steps'][$id] = self::DONE;
        }
        $record['state'] = self::DONE;
        $record['changed'] = $now;
        $this->write($record);
    }

    /**
     * The record as stored (fresh from the database), or null; a record a day old or older reads as absent. A pure
     * read (the progress poll is a GET): the next run's begin() drops it.
     *
     * @return Record|null
     */
    public function get(string $key, int $now): ?array
    {
        $record = self::valid($this->storage->freshArray(self::option($key)), $key);
        if (null === $record) {
            return null;
        }
        return $now - $record['changed'] >= self::KEEP_SECONDS ? null : $record;
    }

    /**
     * The record as the screen shows it: a running record whose run holds no live lock is "stopped".
     *
     * @return Record|null
     */
    public function view(string $key, int $now, bool $lockAlive): ?array
    {
        $record = $this->get($key, $now);
        if (null !== $record && self::RUNNING === $record['state'] && ! $lockAlive) {
            $record['state'] = self::STOPPED;
        }

        return $record;
    }

    public function delete(string $key): void
    {
        $this->storage->delete(self::option($key));
    }

    /**
     * Plain text for the record: no tags, entities decoded. Inside URL-like tokens (`://`, or starting with `/`)
     * percent-encoded `?`, `=`, `&`, `#` count as themselves; other text keeps its percent signs. No userinfo
     * (`scheme://user:secret@host`, `//user@host`) wherever the URL stands; no `Bearer` value nor an Authorization
     * header's `Basic`/`token` value; no query or fragment on a URL (a token that starts with a scheme, `//` or `/`)
     * nor a `?key=value` query on a bare host; no value of a secret key (`_wpnonce`, `token`, `access_token`,
     * `X-Amz-*`, `password`, `secret`, `authorization`) as `key=value`, `key: value`, `"key":"value"` or
     * `'key':'value'`. Other text keeps its `?` and `#` ("1.2.3?", "style.css#2"). At most 400 characters.
     */
    public static function plain(string $text): string
    {
        $secret = '_wpnonce|access_token|token|x-amz-[a-z-]+|password|secret|authorization';
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace_callback(
            '#\S+#',
            static fn (array $token): string => str_contains($token[0], '://') || str_starts_with($token[0], '/')
                ? (string) preg_replace_callback('/%(3f|3d|26|23)/i', static fn (array $code): string => rawurldecode($code[0]), $token[0])
                : $token[0],
            $text
        );
        $text = (string) preg_replace('#([a-z][a-z0-9+.-]*://|//)[^\s/@]+@#i', '$1', $text);
        $text = (string) preg_replace('#\b(Bearer)\s+\S+#i', '$1 [removed]', $text);
        $text = (string) preg_replace('#\b(Authorization:\s*)(Basic|token)\s+\S+#i', '$1$2 [removed]', $text);
        $text = (string) preg_replace('#(?<![^\s(\["\'])((?:[a-z][a-z0-9+.-]*://|//|/)[^\s?\#]*)[?\#]\S*#i', '$1', $text);
        $text = (string) preg_replace('#(?<![^\s(\["\'])([^\s?\#]*[/.][^\s?\#]*)\?[^\s=&?\#]+=\S*#', '$1', $text);
        $text = (string) preg_replace('#(["\'])(' . $secret . ')\1(\s*:\s*)(["\'])[^"\']*\4#i', '$1$2$1$3$4$4', $text);
        $text = (string) preg_replace('#\b(' . $secret . ')=[^\s&,;"\'}]*#i', '$1=', $text);
        $text = (string) preg_replace('#\b(' . $secret . ')(:\s*)(?!(?:Bearer|Basic|token) )[^\s&,;"\'}]+#i', '$1$2', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_substr($text, 0, self::MAX_LENGTH);
    }

    /** @return Record|null */
    private function runningRecord(string $key): ?array
    {
        $record = self::valid($this->storage->freshArray(self::option($key)), $key);

        return null !== $record && self::RUNNING === $record['state'] ? $record : null;
    }

    /** @param Record $record */
    private function write(array $record): void
    {
        $this->storage->set(self::option($record['key']), $record, false);
    }

    /**
     * @param array<string, mixed> $raw
     * @return Record|null
     */
    private static function valid(array $raw, string $key): ?array
    {
        if (($raw['key'] ?? null) !== $key || ! is_string($raw['run'] ?? null) || ! is_array($raw['steps'] ?? null) || ! is_string($raw['state'] ?? null)) {
            return null;
        }
        $steps = [];
        foreach ($raw['steps'] as $id => $state) {
            if (in_array($id, self::ORDER, true) && is_string($state)) {
                $steps[(string) $id] = $state;
            }
        }
        $messages = is_array($raw['messages'] ?? null) ? array_values(array_filter($raw['messages'], 'is_string')) : [];

        return [
            'key' => $key,
            'run' => $raw['run'],
            'tag' => is_string($raw['tag'] ?? null) ? $raw['tag'] : '',
            'steps' => $steps,
            'state' => $raw['state'],
            'started' => is_int($raw['started'] ?? null) ? $raw['started'] : 0,
            'changed' => is_int($raw['changed'] ?? null) ? $raw['changed'] : 0,
            'error' => is_string($raw['error'] ?? null) ? $raw['error'] : '',
            'messages' => $messages,
        ];
    }
}
