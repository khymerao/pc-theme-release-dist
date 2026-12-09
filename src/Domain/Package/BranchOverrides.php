<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Domain\Package;

use ProCoders\ThemeRelease\Core\Config\Channel;
use ProCoders\ThemeRelease\Core\Config\SiteContext;
use ProCoders\ThemeRelease\Core\Support\ValidationError;

/**
 * The optional branch of one theme or plugin for each channel (item channel branches spec D2): '' means the site's
 * branch for that channel. Stored additively (M1): equal fields as the legacy `branch` key only, byte for byte as
 * before; differing fields as `branches` plus `branch` = the production one, which older code then uses for both.
 * A stored `branches` wins over `branch`, so a cleared field never falls back to the legacy value.
 */
final readonly class BranchOverrides
{
    private function __construct(public string $staging, public string $production)
    {
    }

    /** One branch for both channels: a mapping stored before this change, or two equal fields. */
    public static function same(string $branch): self
    {
        return new self($branch, $branch);
    }

    public static function none(): self
    {
        return new self('', '');
    }

    /**
     * The two form fields, each empty or a branch name by the site branch's own rule (SiteContext::validBranch).
     *
     * @throws ValidationError invalid_branch
     */
    public static function fromInput(string $staging, string $production): self
    {
        return new self(self::field($staging), self::field($production));
    }

    /** @param array<mixed> $data A stored mapping. */
    public static function fromStored(array $data): self
    {
        $branches = $data['branches'] ?? null;
        if (is_array($branches) && is_string($branches['staging'] ?? null) && is_string($branches['production'] ?? null)) {
            return new self($branches['staging'], $branches['production']);
        }

        return self::same(is_string($data['branch'] ?? null) ? $data['branch'] : '');
    }

    /** The override in force on $channel, '' for the site's branch. */
    public function forChannel(Channel $channel): string
    {
        return Channel::Staging === $channel ? $this->staging : $this->production;
    }

    /**
     * The stored keys: `branch` keeps its place and meaning for older code; `branches` only when the fields differ.
     *
     * @return array{branch: string, branches?: array{staging: string, production: string}}
     */
    public function toStored(): array
    {
        if ($this->staging === $this->production) {
            return ['branch' => $this->production];
        }

        return ['branch' => $this->production, 'branches' => ['staging' => $this->staging, 'production' => $this->production]];
    }

    /** @throws ValidationError */
    private static function field(string $value): string
    {
        return '' === trim($value) ? '' : SiteContext::validBranch($value);
    }
}
