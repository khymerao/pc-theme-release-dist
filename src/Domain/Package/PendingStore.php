<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Domain\Package;

use ProCoders\ThemeRelease\Core\Support\Keys;
use ProCoders\ThemeRelease\Core\Support\Storage;

/**
 * Updates of an active item whose post-update check has not given its verdict yet (plan R3), by item key. Written
 * before the files are replaced, cleared on the verdict; an entry left by a request that died is resolved on the next
 * admin request. An entry holds what a restore needs: the tag and commit being installed, the previous install record
 * and frozen flag, the backup folder, the activation before the update and when it started. No secret, no personal data.
 */
final class PendingStore
{
    public function __construct(private readonly Storage $storage)
    {
    }

    /** @param array<string, mixed> $entry */
    public function add(string $key, array $entry): void
    {
        $this->storage->putEntry(Keys::PENDING, $key, $entry);
    }

    /** @return array<string, mixed>|null */
    public function get(string $key): ?array
    {
        $entry = $this->storage->freshArray(Keys::PENDING)[$key] ?? null;

        return is_array($entry) ? $entry : null;
    }

    /** @return array<string, array<string, mixed>> */
    public function all(): array
    {
        return array_filter($this->storage->freshArray(Keys::PENDING), 'is_array');
    }

    public function remove(string $key): void
    {
        $this->storage->removeEntry(Keys::PENDING, $key);
    }
}
