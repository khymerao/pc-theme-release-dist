<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Core\Security;

use ProCoders\ThemeRelease\Core\Support\Keys;
use ProCoders\ThemeRelease\Core\Support\Storage;
use ProCoders\ThemeRelease\Core\Support\ValidationError;

/**
 * The optional own GitHub token of a theme or plugin (spec D4, C4): encrypted with the vault, bound to the item, its
 * repository and the site host (D20), in a non-autoloaded option of its own. Never logged, never shown after saving
 * (only its last four characters).
 */
final class ItemTokens
{
    public function __construct(private readonly Storage $storage, private readonly SecretVault $vault)
    {
    }

    /**
     * Stores the item's token; the same rule as the shared token (a fine-grained `github_pat_` token, 20–255 chars).
     *
     * @throws ValidationError invalid_token, weak_salts
     */
    public function save(string $key, string $repo, string $host, string $value): void
    {
        $value = trim($value);
        if (! SecretKind::Token->isValidNew($value)) {
            throw new ValidationError(SecretKind::Token->invalidReason());
        }
        $this->store($key, $repo, $host, $value);
    }

    /**
     * Stores a token that was already saved, under another item (a theme moved to another folder): bound to the new
     * key, not validated again.
     *
     * @throws ValidationError weak_salts
     */
    public function store(string $key, string $repo, string $host, string $value): void
    {
        $cipher = $this->vault->encrypt($value, SecretKind::Token, self::scope($key, $repo, $host));
        if (null === $cipher) {
            throw new ValidationError('weak_salts');
        }
        $this->storage->putEntry(Keys::ITEM_TOKENS, $key, $cipher);
    }

    /** The plaintext, or null when none is stored or it cannot be decrypted here (another host, item or repository). */
    public function value(string $key, string $repo, string $host): ?string
    {
        $cipher = $this->storage->getArray(Keys::ITEM_TOKENS)[$key] ?? null;

        return is_string($cipher) && '' !== $cipher ? $this->vault->decrypt($cipher, SecretKind::Token, self::scope($key, $repo, $host)) : null;
    }

    /** None, Database (usable here) or Undecryptable (salts changed, another host, item or repository). */
    public function state(string $key, string $repo, string $host): SecretSource
    {
        $cipher = $this->storage->getArray(Keys::ITEM_TOKENS)[$key] ?? null;
        if (! is_string($cipher) || '' === $cipher) {
            return SecretSource::None;
        }

        return null === $this->value($key, $repo, $host) ? SecretSource::Undecryptable : SecretSource::Database;
    }

    /** The last four characters, for "ends with …abcd". */
    public function hint(string $key, string $repo, string $host): ?string
    {
        $value = $this->value($key, $repo, $host);

        return null === $value ? null : substr($value, -4);
    }

    public function delete(string $key): void
    {
        $this->storage->removeEntry(Keys::ITEM_TOKENS, $key);
    }

    /** Binds a ciphertext to the item, its repository (case-insensitive) and the host it was saved on (D20). */
    private static function scope(string $key, string $repo, string $host): string
    {
        return 'token' . "\0" . $key . "\0" . strtolower($repo) . "\0" . strtolower($host);
    }
}
