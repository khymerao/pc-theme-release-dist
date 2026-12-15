<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Domain\Package;

use ProCoders\ThemeRelease\Core\Support\Keys;
use ProCoders\ThemeRelease\Core\Support\Storage;

/**
 * The per-mapping fields 1.7.x did not have, by item key, in their own option (plan R9: the 1.7.x theme option stays
 * byte-identical and 1.7.x code, which drops unknown fields, never sees these):
 *
 * - `own_token`: the item uses its own token (D4). Lasting: it survives a cloned database's wiped token (D15).
 * - `failed`: the tag and commit an automatic rollback refused (C19, R11); not cleared by strict mode.
 * - `verify`: the last post-update check that did not pass: `not_verified` (D10) or `rolled_back` (D9), when, the tag,
 *   a short detail and how many sites were not probed (D19).
 *
 * Every write changes one item on a fresh read of the option (as StateStore does, audit S10).
 *
 * @phpstan-type Verification array{state: string, at: int, tag: string, detail: string, skipped: int}
 */
final class ItemStore
{
    public const string NOT_VERIFIED = 'not_verified';
    public const string ROLLED_BACK = 'rolled_back';
    /** The detail of a ROLLED_BACK verification whose update never finished copying its files. */
    public const string UNFINISHED = 'unfinished';
    /** The detail prefix of a FATAL verification whose backup could not be put back (`restore_failed:<backup path>`). */
    public const string RESTORE_FAILED = 'restore_failed';
    /** "Check again" after the update found a fatal: no backup is left, the row offers a manual rollback (R11). */
    public const string FATAL = 'fatal';

    public function __construct(private readonly Storage $storage)
    {
    }

    public function ownToken(string $key): bool
    {
        return true === ($this->item($key)['own_token'] ?? null);
    }

    public function setOwnToken(string $key, bool $own): void
    {
        $this->change($key, 'own_token', $own ? true : null);
    }

    /** @return array{tag: string, sha: string}|null */
    public function failed(string $key): ?array
    {
        $failed = $this->item($key)['failed'] ?? null;
        if (! is_array($failed) || ! is_string($failed['tag'] ?? null) || ! is_string($failed['sha'] ?? null)) {
            return null;
        }

        return ['tag' => $failed['tag'], 'sha' => $failed['sha']];
    }

    public function setFailed(string $key, string $tag, string $sha): void
    {
        $this->change($key, 'failed', ['tag' => $tag, 'sha' => $sha]);
    }

    public function clearFailed(string $key): void
    {
        $this->change($key, 'failed', null);
    }

    /** @return Verification|null */
    public function verification(string $key): ?array
    {
        $verify = $this->item($key)['verify'] ?? null;
        if (! is_array($verify) || ! in_array($verify['state'] ?? null, [self::NOT_VERIFIED, self::ROLLED_BACK, self::FATAL], true)) {
            return null;
        }

        return [
            'state' => (string) $verify['state'],
            'at' => is_int($verify['at'] ?? null) ? $verify['at'] : 0,
            'tag' => is_string($verify['tag'] ?? null) ? $verify['tag'] : '',
            'detail' => is_string($verify['detail'] ?? null) ? $verify['detail'] : '',
            'skipped' => is_int($verify['skipped'] ?? null) ? $verify['skipped'] : 0,
        ];
    }

    public function setVerification(string $key, string $state, int $at, string $tag, string $detail = '', int $skipped = 0): void
    {
        $this->change($key, 'verify', ['state' => $state, 'at' => $at, 'tag' => $tag, 'detail' => $detail, 'skipped' => $skipped]);
    }

    public function clearVerification(string $key): void
    {
        $this->change($key, 'verify', null);
    }

    /** Everything stored for the item (unmapped, deleted). */
    public function forget(string $key): void
    {
        $this->storage->removeEntry(Keys::ITEMS, $key);
    }

    /** @return array<string, mixed> */
    private function item(string $key): array
    {
        $item = $this->storage->getArray(Keys::ITEMS)[$key] ?? null;

        return is_array($item) ? $item : [];
    }

    /** Sets (or, with null, removes) one field of one item, on a fresh read; an item left empty is removed. */
    private function change(string $key, string $field, mixed $value): void
    {
        $stored = $this->storage->freshArray(Keys::ITEMS)[$key] ?? null;
        $item = is_array($stored) ? $stored : [];
        if (null === $value) {
            if (! array_key_exists($field, $item)) {
                return;
            }
            unset($item[$field]);
        } else {
            $item[$field] = $value;
        }
        if ([] === $item) {
            $this->storage->removeEntry(Keys::ITEMS, $key);

            return;
        }
        $this->storage->putEntry(Keys::ITEMS, $key, $item);
    }
}
