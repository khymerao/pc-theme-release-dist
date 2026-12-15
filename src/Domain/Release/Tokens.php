<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Domain\Release;

use ProCoders\ThemeRelease\Core\Config\SiteContext;
use ProCoders\ThemeRelease\Core\GitHub\GitHubClient;
use ProCoders\ThemeRelease\Core\Security\ItemTokens;
use ProCoders\ThemeRelease\Core\Security\SecretKind;
use ProCoders\ThemeRelease\Core\Security\SecretSource;
use ProCoders\ThemeRelease\Core\Security\Secrets;
use ProCoders\ThemeRelease\Core\Security\TokenRef;
use ProCoders\ThemeRelease\Core\Support\ValidationError;
use ProCoders\ThemeRelease\Domain\Package\ItemStore;
use ProCoders\ThemeRelease\Domain\Package\Mapping;

/**
 * The one place that decides which token an item's GitHub calls use (spec D4, D5, D15, D20): its own when the item is
 * flagged to use one (the value only when stored, decryptable and bound to this host), else the shared token. A flagged
 * item never falls back to the shared token.
 */
final class Tokens
{
    public function __construct(
        private readonly ItemStore $items,
        private readonly ItemTokens $tokens,
        private readonly Secrets $secrets,
        private readonly SiteContext $site,
    ) {
    }

    public function ref(Mapping $mapping): TokenRef
    {
        if (! $this->items->ownToken($mapping->key)) {
            // No shared token at all: public repositories are read anonymously. A shared token that is set but
            // unusable (invalid constant, undecryptable) stays an error, never a silent anonymous fallback.
            return SecretSource::None === $this->secrets->source(SecretKind::Token) ? TokenRef::anonymous() : TokenRef::shared();
        }

        return TokenRef::own($mapping->key, $this->tokens->value($mapping->key, $mapping->repo->full(), $this->site->currentHost()));
    }

    /** The client for this item's calls. */
    public function client(GitHubClient $github, Mapping $mapping): GitHubClient
    {
        return $github->usingToken($this->ref($mapping));
    }

    /**
     * Whether a check of this item may call GitHub: a channel is in force, and the item has its own token flag (a
     * missing own token is then reported in its row), the shared token is usable (plan R8), or no shared token is set
     * (anonymous calls, public repositories only).
     */
    public function operational(Mapping $mapping): bool
    {
        if (null === $this->site->channel()) {
            return false;
        }

        $source = $this->secrets->source(SecretKind::Token);

        return $this->items->ownToken($mapping->key) || $source->isUsable() || SecretSource::None === $source;
    }

    /** The own token is flagged but has no usable value here (D15: "own token required, enter it again"). */
    public function ownTokenMissing(Mapping $mapping): bool
    {
        $ref = $this->ref($mapping);

        return $ref->own && null === $ref->value;
    }

    /**
     * Saves the item's own token (bound to the item, its repository and this host) and flags the item, so it never
     * falls back to the shared token (D5). The value is validated as a fine-grained token first.
     *
     * @throws ValidationError
     */
    public function saveOwn(Mapping $mapping, string $value): void
    {
        $this->tokens->save($mapping->key, $mapping->repo->full(), $this->site->currentHost(), $value);
        $this->items->setOwnToken($mapping->key, true);
    }

    /**
     * The item's own token, to carry it to another key (a theme moved to another folder): null when none is stored. A
     * stored one that cannot be decrypted here (salts or site address changed) is refused, never dropped.
     *
     * @throws ValidationError item_token_unreadable
     */
    public function ownToMove(Mapping $mapping): ?string
    {
        $host = $this->site->currentHost();
        $state = $this->tokens->state($mapping->key, $mapping->repo->full(), $host);
        if (SecretSource::Undecryptable === $state) {
            throw new ValidationError('item_token_unreadable');
        }

        return SecretSource::Database === $state ? $this->tokens->value($mapping->key, $mapping->repo->full(), $host) : null;
    }

    /**
     * Gives the new key the carried token and flag (ownToMove()), without validating the token again.
     *
     * @throws ValidationError weak_salts
     */
    public function adoptOwn(string $key, string $repo, ?string $value, bool $flagged): void
    {
        if (null !== $value) {
            $this->tokens->store($key, $repo, $this->site->currentHost(), $value);
        }
        $this->items->setOwnToken($key, $flagged);
    }

    /** Removes the item's own token and its flag: the item uses the shared token again. */
    public function removeOwn(string $key): void
    {
        $this->tokens->delete($key);
        $this->items->setOwnToken($key, false);
    }

    /** Whether the item is flagged to use its own token (it then never falls back to the shared token). */
    public function usesOwn(string $key): bool
    {
        return $this->items->ownToken($key);
    }

    /** The own token's state here: None, Database (usable) or Undecryptable (another host, item or repository). */
    public function ownState(Mapping $mapping): SecretSource
    {
        return $this->tokens->state($mapping->key, $mapping->repo->full(), $this->site->currentHost());
    }

    /** The own token's last four characters, for "ends with …abcd"; null when the item uses none or it is unreadable. */
    public function hint(Mapping $mapping): ?string
    {
        return $this->usesOwn($mapping->key) ? $this->tokens->hint($mapping->key, $mapping->repo->full(), $this->site->currentHost()) : null;
    }
}
