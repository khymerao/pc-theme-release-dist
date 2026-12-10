<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Core\Security;

use ProCoders\ThemeRelease\Core\Support\Keys;
use ProCoders\ThemeRelease\Core\Support\Storage;

/**
 * Which token one item's GitHub calls use (spec D4, D5, D15): the shared token, or the item's own. An own token that is
 * flagged but missing, undecryptable or bound to another host has no value, and the shared token is never used instead.
 * The id keys the token's rate-limit and expiry state (plan R8); the shared token keeps the 1.7.x keys.
 */
final readonly class TokenRef
{
    public const string SHARED = 'shared';
    /** No token at all: anonymous calls, which read public repositories only (60 an hour per server address). */
    public const string ANONYMOUS = 'anonymous';

    private function __construct(public string $id, public bool $own, public ?string $value)
    {
    }

    public static function shared(): self
    {
        return new self(self::SHARED, false, null);
    }

    /** No shared token is set and the item has no own token: its calls go to GitHub without a token. */
    public static function anonymous(): self
    {
        return new self(self::ANONYMOUS, false, null);
    }

    public function isAnonymous(): bool
    {
        return self::ANONYMOUS === $this->id;
    }

    public static function own(string $itemKey, ?string $value): self
    {
        return new self('item:' . $itemKey, true, $value);
    }

    /**
     * The one reader of a token's stored rate-limit and expiry state (plan R8): the shared token's in the 1.7.x STATE
     * entries, an own token's in TOKEN_STATE under its id; 0 when unset.
     */
    public static function readState(Storage $storage, string $id, string $key): int
    {
        if (self::SHARED === $id) {
            $value = $storage->getArray(Keys::STATE)[$key] ?? 0;
        } else {
            $entry = $storage->getArray(Keys::TOKEN_STATE)[$id] ?? [];
            $value = is_array($entry) ? ($entry[$key] ?? 0) : 0;
        }

        return is_int($value) ? $value : 0;
    }
}
