<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Domain\Status;

use ProCoders\ThemeRelease\Core\Config\Channel;
use ProCoders\ThemeRelease\Core\Config\SiteContext;
use ProCoders\ThemeRelease\Core\GitHub\RepoName;
use ProCoders\ThemeRelease\Core\Support\Hooks;
use ProCoders\ThemeRelease\Core\Support\Keys;
use ProCoders\ThemeRelease\Domain\Release\ChannelRelease;
use ProCoders\ThemeRelease\Domain\Release\RepoState;
use ProCoders\ThemeRelease\Domain\Release\SemVer;
use ProCoders\ThemeRelease\Domain\Release\StateStore;
use ProCoders\ThemeRelease\Domain\Release\Tokens;
use ProCoders\ThemeRelease\Domain\Package\ItemStore;
use ProCoders\ThemeRelease\Core\Support\PackageType;
use ProCoders\ThemeRelease\Domain\Package\Plugins;
use ProCoders\ThemeRelease\Domain\Package\InstallRecord;
use ProCoders\ThemeRelease\Domain\Package\Mapping;
use ProCoders\ThemeRelease\Domain\Package\MappingRepository;
use ProCoders\ThemeRelease\Domain\Package\Themes;
use ProCoders\ThemeRelease\Domain\Package\VersionRefusal;

/**
 * Decides, from stored state only (no HTTP), what each mapped theme or plugin is offered. One decision for both types
 * (spec C1): only reading the item on disk differs.
 */
final class Offers
{
    public function __construct(
        private readonly MappingRepository $mappings,
        private readonly StateStore $state,
        private readonly Themes $themes,
        private readonly SiteContext $site,
        private readonly Plugins $plugins,
        private readonly ItemStore $items,
        private readonly Tokens $tokens,
    ) {
    }

    /** @return array<string, ItemStatus> The statuses of one type's mappings. */
    public function ofType(PackageType $type): array
    {
        return array_filter($this->all(), static fn (ItemStatus $status): bool => $type === $status->mapping->type);
    }

    /**
     * The stored state of the mapping's repository, or an empty state when it was computed for
     * another channel or branch than the one in force now (channel switched, branch renamed, DB cloned).
     */
    public function currentState(Mapping $mapping): RepoState
    {
        $state = $this->state->repo($mapping->repo);
        $channel = $this->site->channel();
        if (null === $channel || $state->context !== RepoState::contextFor($channel, $mapping->branch($this->site->settings(), $channel))) {
            return RepoState::empty();
        }

        return $state;
    }

    /** @return list<RepoName> The mapped repositories, without reading any theme (cheap enough for every admin screen). */
    public function repos(): array
    {
        return array_values(array_map(static fn (Mapping $mapping): RepoName => $mapping->repo, $this->mappings->all()));
    }

    /** @return array<string, ItemStatus> */
    public function all(): array
    {
        $result = [];
        foreach ($this->mappings->all() as $stylesheet => $mapping) {
            $result[$stylesheet] = $this->evaluate($mapping);
        }

        return $result;
    }

    public function evaluate(Mapping $mapping): ItemStatus
    {
        $state = $this->currentState($mapping);
        $missing = ! $this->exists($mapping);
        $conflictReason = $missing ? null : $this->otherUpdater($mapping);
        $conflict = null !== $conflictReason;
        $record = $mapping->record;
        $label = $this->installedLabel($mapping, $missing);
        $installed = SemVer::parse($label);
        $channel = $this->site->channel();
        $outOfChannel = self::outOfChannel($record, $installed, $channel, $state);
        $available = ! $missing && ! $conflict && ! $mapping->frozen;
        [$offer, $switchTarget] = $available ? self::offerFor($state->offerable, $record, $installed, $outOfChannel) : [null, null];
        $refused = self::refusedOffer($offer, $mapping, $this->site->settings()->strictVersion);
        if (null !== $refused) {
            [$offer, $switchTarget] = [null, null];
        }
        $ancestry = null === $offer || null !== $switchTarget ? null : self::ancestryRefusal($state, $record, $offer, $channel);
        if (null !== $ancestry) {
            $offer = null;
        }
        // A tag an automatic rollback refused is not offered again while it names that commit (C19, R11).
        $failed = $this->failedOffer($offer, $mapping);
        if (null !== $failed) {
            [$offer, $switchTarget] = [null, null];
        }
        // Other code may hold an offer back (a release window, a change freeze); it can never add one.
        if (null !== $offer && ! Hooks::allows(Hooks::OFFER_ALLOWED, true, $offer->tag, $mapping->key, $mapping->type->value, $mapping->repo->full())) {
            [$offer, $switchTarget] = [null, null];
        }
        $tokenId = $this->tokens->ref($mapping)->id;

        return new ItemStatus(
            $mapping,
            $state,
            $label,
            $offer,
            $missing,
            $conflict,
            null !== $record && isset($state->tagShas[$record->tag]) && $state->tagShas[$record->tag] !== $record->sha,
            self::tagDeleted($record, $state),
            self::rollbackTargets($state, $record, $this->items->failed($mapping->key)),
            self::tagOtherChannel($record, $channel, $state),
            $this->state->tokenInt($tokenId, Keys::RATE_LIMITED_UNTIL),
            $outOfChannel,
            $switchTarget,
            $channel,
            null === $channel ? '' : $mapping->branch($this->site->settings(), $channel),
            $ancestry,
            $refused,
            $conflictReason ?? '',
            $failed,
            $this->tokens->ownTokenMissing($mapping),
            $this->items->verification($mapping->key),
            PackageType::Plugin === $mapping->type && ! $missing && '' === $this->plugins->updateUri($mapping->key),
        );
    }

    private function exists(Mapping $mapping): bool
    {
        return PackageType::Plugin === $mapping->type ? $this->plugins->exists($mapping->key) : $this->themes->exists($mapping->key);
    }

    /**
     * Who else manages the item, or null: Git Updater for a theme (spec call 19); Git Updater or a foreign `Update URI`
     * for a plugin, re-evaluated at every status build (R7).
     */
    private function otherUpdater(Mapping $mapping): ?string
    {
        if (PackageType::Plugin === $mapping->type) {
            return $this->plugins->otherUpdater($mapping->key, $mapping->repo->full());
        }

        return $this->themes->managedByGitUpdater($mapping->key) ? 'git_updater' : null;
    }

    /** The offer when it is exactly the tag and commit an automatic rollback refused (C19). */
    private function failedOffer(?ChannelRelease $offer, Mapping $mapping): ?ChannelRelease
    {
        $failed = $this->items->failed($mapping->key);
        if (null === $failed || null === $offer) {
            return null;
        }

        return $failed['tag'] === $offer->tag && $failed['sha'] === $offer->sha ? $offer : null;
    }

    /**
     * The strict version check's refusal of exactly this offer (same tag, same commit), while strict mode is on (spec
     * C5): the tag is then neither offered nor a switch target. A moved tag, a newer tag or another tag on the same
     * commit is a different offer and is offered (and checked) again.
     */
    private static function refusedOffer(?ChannelRelease $offer, Mapping $mapping, bool $strict): ?VersionRefusal
    {
        $refusal = $mapping->refusal;
        if (! $strict || null === $refusal || null === $offer) {
            return null;
        }

        return $refusal->tag === $offer->tag && $refusal->sha === $offer->sha ? $refusal : null;
    }

    /**
     * Why a newer tag is not offered over the recorded commit (audit N2): GitHub said its commit does not
     * come after the installed one, or that was not confirmed for exactly this pair (fail closed). Null: offer
     * it. No record (version from style.css), the same commit, and the switch to the site's channel are not
     * judged; explicit rollbacks never pass here. Not on a staging site (owner, 2026-12-18): staging branches are
     * rebased and force-pushed, so the newest tag of the branch is offered by its version alone.
     *
     * @return 'not_newer'|'unconfirmed'|null
     */
    private static function ancestryRefusal(RepoState $state, ?InstallRecord $record, ChannelRelease $offer, ?Channel $channel): ?string
    {
        if (null === $record || $record->sha === $offer->sha || Channel::Staging === $channel) {
            return null;
        }
        $status = $state->ancestryFor($record->sha, $offer->sha);
        if (null === $status || 'unknown' === $status) {
            return ItemStatus::ANCESTRY_UNCONFIRMED;
        }

        return in_array($status, RepoState::DESCENDANT, true) ? null : ItemStatus::ANCESTRY_NOT_NEWER;
    }

    /** The recorded tag, else the style.css version; empty when the theme is missing and nothing is recorded. */
    private function installedLabel(Mapping $mapping, bool $missing): string
    {
        if (null !== $mapping->record) {
            return $mapping->record->tag;
        }
        if ($missing) {
            return '';
        }

        return PackageType::Plugin === $mapping->type ? $this->plugins->version($mapping->key) : $this->themes->version($mapping->key);
    }

    /**
     * What is offered: the newest channel tag when it is higher than the installed one; when the installed
     * tag is not of this channel, the newest channel tag even when lower (it is then also the switch target).
     *
     * @return array{0: ChannelRelease|null, 1: ChannelRelease|null} offer, switch target
     */
    private static function offerFor(?ChannelRelease $candidate, ?InstallRecord $record, ?SemVer $installed, ?string $outOfChannel): array
    {
        if (null === $candidate) {
            return [null, null];
        }
        if (null !== $outOfChannel && (null === $record || $candidate->tag !== $record->tag)) {
            return [$candidate, $candidate];
        }
        if (null === $installed || $candidate->version()->compare($installed) > 0) {
            return [$candidate, null];
        }

        return [null, null];
    }

    /** The recorded tag is gone from GitHub (only judged after a complete, error-free, untruncated check). */
    private static function tagDeleted(?InstallRecord $record, RepoState $state): bool
    {
        return null !== $record
            && $state->checkedAt > 0
            && null === $state->error
            && ! $state->hasWarning(RepoState::TAGS_TRUNCATED)
            && ! isset($state->tagShas[$record->tag]);
    }

    /** The recorded tag is listed on GitHub (tagShas has both channels) and has the other channel's suffix. */
    private static function tagOtherChannel(?InstallRecord $record, ?Channel $channel, RepoState $state): bool
    {
        $version = null === $record ? null : SemVer::parse($record->tag);

        return null !== $record
            && null !== $version
            && null !== $channel
            && isset($state->tagShas[$record->tag])
            && $version->isPrerelease() !== $channel->takesPrerelease();
    }

    /**
     * Every channel release except the recorded one and the one an automatic rollback refused (same tag and commit,
     * C19/R11) until "Offer again" clears it: the row's rollback links, Change version and the commit's re-check.
     *
     * @param array{tag: string, sha: string}|null $failed
     * @return list<ChannelRelease>
     */
    private static function rollbackTargets(RepoState $state, ?InstallRecord $record, ?array $failed = null): array
    {
        return array_values(array_filter(
            $state->releases,
            static fn (ChannelRelease $release): bool => (null === $record || $release->tag !== $record->tag)
                && (null === $failed || $failed['tag'] !== $release->tag || $failed['sha'] !== $release->sha),
        ));
    }

    /**
     * Whether the installed tag is not a tag of the site's channel. A wrong suffix is known without GitHub,
     * and is judged on the style.css version when nothing is recorded (mapping re-added, cloned site).
     * A right-suffix recorded tag counts only when it is listed and higher than the newest confirmed channel
     * tag (a deleted one is not offered a downgrade, UpdateTest::test_lower_only_in_rollback_list; its
     * status says it is gone instead): the check walks tags newest first, so a listed one was compared
     * and answered "not in the branch" (a cached, uncompared, unconfirmed or capped tag cannot sit above
     * the offerable one). Tags the check dropped below the offerable one are never out of channel.
     *
     * @return 'suffix'|'branch'|null
     */
    private static function outOfChannel(?InstallRecord $record, ?SemVer $installed, ?Channel $channel, RepoState $state): ?string
    {
        if (null === $installed || null === $channel) {
            return null;
        }
        if ($installed->isPrerelease() !== $channel->takesPrerelease()) {
            return ItemStatus::OUT_OF_CHANNEL_SUFFIX;
        }
        $best = $state->offerable;
        if (null !== $record && null !== $best && isset($state->tagShas[$record->tag]) && $installed->compare($best->version()) > 0) {
            return ItemStatus::OUT_OF_CHANNEL_BRANCH;
        }

        return null;
    }
}
