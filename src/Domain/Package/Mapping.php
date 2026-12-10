<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Domain\Package;

use ProCoders\ThemeRelease\Core\Config\Channel;
use ProCoders\ThemeRelease\Core\Config\Settings;
use ProCoders\ThemeRelease\Core\GitHub\RepoName;
use ProCoders\ThemeRelease\Core\Support\PackageType;

/**
 * One installed theme or plugin ↔ one GitHub repository (private, or public), with the plugin's record of what is installed, the
 * repository's GitHub id (audit N1: the repository is the one with this id, not whatever has the name now) and the
 * tag the strict version check refused last. The key is the theme's stylesheet or the plugin's basename (PackageType).
 */
final readonly class Mapping
{
    public function __construct(
        public string $key,
        public RepoName $repo,
        public BranchOverrides $branches,
        public ?InstallRecord $record,
        public bool $frozen,
        public ?int $repoId = null,
        public ?VersionRefusal $refusal = null,
        public PackageType $type = PackageType::Theme,
    ) {
    }

    /** The branch in force on $channel: this item's override for that channel, else the site's branch for it (D2). */
    public function branch(Settings $settings, Channel $channel): string
    {
        $override = $this->branches->forChannel($channel);

        return '' !== $override ? $override : $settings->branchFor($channel);
    }

    public function withRecord(InstallRecord $record, bool $frozen): self
    {
        return new self($this->key, $this->repo, $this->branches, $record, $frozen, $this->repoId, $this->refusal, $this->type);
    }

    public function withBranches(BranchOverrides $branches): self
    {
        return new self($this->key, $this->repo, $branches, $this->record, $this->frozen, $this->repoId, $this->refusal, $this->type);
    }

    public function withFrozen(bool $frozen): self
    {
        return new self($this->key, $this->repo, $this->branches, $this->record, $frozen, $this->repoId, $this->refusal, $this->type);
    }

    public function withRepoId(int $repoId): self
    {
        return new self($this->key, $this->repo, $this->branches, $this->record, $this->frozen, $repoId, $this->refusal, $this->type);
    }

    /** The refusal stays across later installs: it only ever matches its own tag and commit (plan O3). */
    public function withRefusal(?VersionRefusal $refusal): self
    {
        return new self($this->key, $this->repo, $this->branches, $this->record, $this->frozen, $this->repoId, $refusal, $this->type);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $branches = $this->branches->toStored();

        return [
            'repo' => $this->repo->full(),
            'branch' => $branches['branch'],
            'record' => $this->record?->toArray(),
            'frozen' => $this->frozen,
        ] + (null === $this->repoId ? [] : ['repo_id' => $this->repoId])
            + (null === $this->refusal ? [] : ['refused' => $this->refusal->toArray()])
            + (isset($branches['branches']) ? ['branches' => $branches['branches']] : []);
    }
}
