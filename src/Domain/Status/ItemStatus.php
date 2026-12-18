<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Domain\Status;

use ProCoders\ThemeRelease\Core\Config\Channel;
use ProCoders\ThemeRelease\Core\GitHub\GitHubErrorKind;
use ProCoders\ThemeRelease\Core\Support\Environment;
use ProCoders\ThemeRelease\Domain\Release\ChannelRelease;
use ProCoders\ThemeRelease\Domain\Release\RepoState;
use ProCoders\ThemeRelease\Domain\Release\SemVer;
use ProCoders\ThemeRelease\Domain\Package\ItemStore;
use ProCoders\ThemeRelease\Core\Support\PackageType;
use ProCoders\ThemeRelease\Domain\Package\Mapping;
use ProCoders\ThemeRelease\Domain\Package\VersionRefusal;

/**
 * Everything the screen, Site Health and the update injection know about one mapped theme or plugin (the name is kept
 * from 1.7.x), and its
 * plain-language status (the Status column, the Check now notice and Site Health share these texts).
 * Built from stored state only, never from the URL.
 */
final readonly class ItemStatus
{
    /** The installed tag's suffix belongs to the other channel (a prerelease on production, a plain tag on staging). */
    public const string OUT_OF_CHANNEL_SUFFIX = 'suffix';
    /** Right suffix, but the check found the installed tag's commit outside the channel branch. */
    public const string OUT_OF_CHANNEL_BRANCH = 'branch';
    /** The newest tag's commit does not come after the installed commit (audit N2). */
    public const string ANCESTRY_NOT_NEWER = 'not_newer';
    /** GitHub did not confirm that it does (compare failed, or not asked since the installed tag changed). */
    public const string ANCESTRY_UNCONFIRMED = 'unconfirmed';
    /** How many malformed tag names the Status lists (malformedTagsText()). */
    public const int MALFORMED_SHOWN = 3;

    /**
     * @param list<ChannelRelease>  $rollbackTargets
     * @param 'suffix'|'branch'|null $outOfChannel    Why the installed tag is not a tag of the site's channel.
     * @param 'not_newer'|'unconfirmed'|null $ancestry Why the newest tag is not offered over the installed commit.
     * @param VersionRefusal|null $refused The strict version check refused the tag that would be offered.
     * @param string $conflictReason 'git_updater' or 'foreign_update_uri' when another updater manages the item.
     * @param ChannelRelease|null $failedOffer The tag an automatic rollback refused, which would be offered otherwise.
     * @param bool $ownTokenMissing The item uses its own token, which is missing here (D15, D20).
     * @param array{state: string, at: int, tag: string, detail: string, skipped: int}|null $verification
     * @param bool $noUpdateUri A plugin without an `Update URI` header (D8).
     */
    public function __construct(
        public Mapping $mapping,
        public RepoState $state,
        public string $installedLabel,
        public ?ChannelRelease $offer,
        public bool $missing,
        public bool $otherUpdater,
        public bool $tagMoved,
        public bool $tagDeleted,
        public array $rollbackTargets,
        public bool $tagOtherChannel,
        public int $rateLimitedUntil,
        public ?string $outOfChannel,
        public ?ChannelRelease $switchTarget,
        public ?Channel $channel,
        public string $branch,
        public ?string $ancestry = null,
        public ?VersionRefusal $refused = null,
        public string $conflictReason = '',
        public ?ChannelRelease $failedOffer = null,
        public bool $ownTokenMissing = false,
        public ?array $verification = null,
        public bool $noUpdateUri = false,
    ) {
    }

    public function isPlugin(): bool
    {
        return PackageType::Plugin === $this->mapping->type;
    }

    /** No rollback, switch or update can run: the theme is missing on disk or managed by Git Updater. */
    public function unavailable(): bool
    {
        return $this->missing || $this->otherUpdater;
    }

    /** An automatic rollback refused a tag that would be offered otherwise: the row offers it again. */
    public function offersAgain(): bool
    {
        return null !== $this->failedOffer;
    }

    /** The last install could not be verified, or failed fatally: the row offers Check again. */
    public function checksAgain(): bool
    {
        return null !== $this->verification && in_array($this->verification['state'], [ItemStore::NOT_VERIFIED, ItemStore::FATAL], true);
    }

    /** Change version can open: installs allowed here, the item present and not under another updater, targets known. */
    public function canChangeVersion(bool $installsAllowed): bool
    {
        return $installsAllowed && ! $this->unavailable() && [] !== $this->rollbackTargets;
    }

    /** Whether $target is newer than what is installed (an unparsable installed label: not newer). */
    public function isNewer(ChannelRelease $target): bool
    {
        $installed = SemVer::parse($this->installedLabel);

        return null !== $installed && $target->version()->compare($installed) > 0;
    }

    /** The newest channel tag a frozen item does not get, when it is newer than the installed one. */
    public function heldBack(): ?ChannelRelease
    {
        $newest = $this->state->offerable;
        if (! $this->mapping->frozen || null === $newest) {
            return null;
        }
        $installed = SemVer::parse($this->installedLabel);

        return null === $installed || $newest->version()->compare($installed) > 0 ? $newest : null;
    }

    /**
     * The Status texts of a theme or plugin row, one builder for both types (review 3 #1): the headline (missing,
     * another updater, own token gone, frozen, not checked yet or up to date), the out-of-channel sentence, the
     * check's findings, its errors and warnings, then notes (tag moved or deleted, version mismatch, a plugin's
     * missing Update URI) and when it was checked. Site Health and the Check now notice share these texts.
     *
     * @return list<string>
     */
    public function lines(): array
    {
        $lines = $this->headline();
        $outOfChannel = $this->outOfChannelText();
        if (null !== $outOfChannel) {
            $lines[] = $outOfChannel;
        }
        if ($this->nothingConfirmed()) {
            $lines[] = self::nothingConfirmedText();
        }
        // E2e fixes 2 #1, said once (review 3 #8: only here, never appended to another sentence).
        $noTag = $this->noChannelTagText();
        if (null !== $noTag) {
            $lines[] = $noTag;
        }
        $malformed = $this->malformedTagsText();
        if (null !== $malformed) {
            $lines[] = $malformed;
        }

        return array_merge($lines, $this->problemLines(), $this->notes());
    }

    /**
     * The installed tag is not of the site's channel: says from where, and what moves the theme to this channel.
     * Null when the installed tag (recorded, else the style.css version) belongs to the channel.
     */
    public function outOfChannelText(): ?string
    {
        $channel = $this->channel;
        if (null === $this->outOfChannel || '' === $this->installedLabel || null === $channel) {
            return null;
        }
        $first = self::OUT_OF_CHANNEL_SUFFIX === $this->outOfChannel
            /* translators: 1: installed tag, 2: channel name (staging or production). */
            ? sprintf(__('Installed %1$s is from the %2$s channel.', 'pc-theme-release'), $this->installedLabel, $channel->other()->lowerLabel())
            /* translators: 1: installed tag, 2: branch. */
            : sprintf(__('Installed %1$s is not in the %2$s branch.', 'pc-theme-release'), $this->installedLabel, $this->branch);
        if (null !== $this->switchTarget) {
            $move = $this->isPlugin()
                /* translators: 1: tag to install, 2: channel name. */
                ? __('Install %1$s to move this plugin to %2$s.', 'pc-theme-release')
                /* translators: 1: tag to install, 2: channel name. */
                : __('Install %1$s to move this theme to %2$s.', 'pc-theme-release');

            return $first . ' ' . sprintf($move, $this->switchTarget->tag, $channel->lowerLabel());
        }
        if ($this->mapping->frozen) {
            $unfreeze = $this->isPlugin()
                /* translators: %s: channel name. */
                ? __('Unfreeze the plugin to move it to %s.', 'pc-theme-release')
                /* translators: %s: channel name. */
                : __('Unfreeze the theme to move it to %s.', 'pc-theme-release');

            return $first . ' ' . sprintf($unfreeze, $channel->lowerLabel());
        }

        return $first;
    }

    /**
     * Tags that start like a version but are not one (`v1.1.1rc-1`): the check ignores them, so when nothing is
     * offered the Status names them, with the likely meant tag (owner, 2026-12-18). At most MALFORMED_SHOWN, in
     * GitHub's order; null when there are none, something is offered, or the check failed.
     */
    public function malformedTagsText(): ?string
    {
        if (null !== $this->offer || null !== $this->switchTarget || $this->state->checkedAt <= 0 || null !== $this->state->error) {
            return null;
        }
        $names = array_values(array_filter(array_map('strval', array_keys($this->state->tagShas)), SemVer::looksMalformed(...)));
        if ([] === $names) {
            return null;
        }
        $shown = [];
        foreach (array_slice($names, 0, self::MALFORMED_SHOWN) as $name) {
            $fix = SemVer::suggestion($name);
            /* translators: 1: tag as written, 2: the same tag in the right format. */
            $shown[] = null === $fix ? $name : sprintf(__('%1$s (write %2$s)', 'pc-theme-release'), $name, $fix);
        }
        $more = count($names) - count($shown);
        $list = implode(', ', $shown) . ($more > 0 ? ' ' . sprintf(
            /* translators: %d: number of further tags. */
            _n('and %d more', 'and %d more', $more, 'pc-theme-release'),
            $more
        ) : '');

        /* translators: %s: list of tag names. */
        return sprintf(__('Ignored, not in the version format: %s. A tag is numbers with dots, then an optional suffix after a dash, such as v1.2.3 or v1.2.3-rc.1.', 'pc-theme-release'), $list);
    }

    /**
     * The last check succeeded but found no tag of the site's channel in the channel branch (e2e fixes 2 #1): nothing
     * is offered and there is no version to change to. The one rule for the row Status and the add-time messages. The
     * compare limit has its own text (nothingConfirmed()).
     */
    public function noChannelTag(): bool
    {
        return null !== $this->channel
            && $this->state->checkedAt > 0
            && [] === $this->state->releases
            && null === $this->problem()
            && ! $this->nothingConfirmed();
    }

    /** "No tag of the staging channel in the develop branch yet, …" with the channel's tag format; null otherwise. */
    public function noChannelTagText(): ?string
    {
        $channel = $this->channel;
        if (null === $channel || ! $this->noChannelTag()) {
            return null;
        }
        // Item channel branches spec M3: say what a tag of this channel looks like.
        $format = Channel::Staging === $channel
            ? __('Staging takes tags with a suffix, such as v1.2.3-rc.1.', 'pc-theme-release')
            : __('Production takes tags without a suffix, such as v1.2.3.', 'pc-theme-release');

        /* translators: 1: channel name (staging or production), 2: branch name. */
        return sprintf(__('No tag of the %1$s channel in the %2$s branch yet, so there is nothing to install or change to.', 'pc-theme-release'), $channel->lowerLabel(), $this->branch) . ' ' . $format;
    }

    /**
     * A state that is neither an error nor "Up to date.": the installed tag is gone from GitHub, or the
     * compare limit was reached before any channel tag was confirmed. Also listed in Site Health.
     */
    public function unresolved(): ?string
    {
        if ($this->tagDeleted) {
            return self::tagDeletedText();
        }

        if ($this->nothingConfirmed()) {
            return self::nothingConfirmedText();
        }

        return self::ANCESTRY_NOT_NEWER === $this->ancestry ? self::notNewerText() : null;
    }

    /** Why the last check of this mapping failed, or null when it did not. */
    public function error(): ?string
    {
        $state = $this->state;
        if (null === $state->error) {
            return null;
        }

        return self::errorText($state->error, $state->errorDetail, $this->mapping->repo->full(), $this->rateLimitedUntil);
    }

    /** The newest tag's branch could not be confirmed (a compare call failed): the check did not complete. */
    public function unconfirmed(): bool
    {
        return $this->state->hasWarning(RepoState::CONTAINMENT_UNKNOWN);
    }

    /** Why the last check of this mapping did not complete: its error, or the unconfirmed-branch warning. */
    public function problem(): ?string
    {
        $error = $this->error();
        if (null !== $error) {
            return $error;
        }

        if ($this->unconfirmed()) {
            return self::warningText(RepoState::CONTAINMENT_UNKNOWN);
        }

        return self::ANCESTRY_UNCONFIRMED === $this->ancestry ? self::ancestryUnconfirmedText() : null;
    }

    /**
     * One line per mapping whose last check did not complete: "<label>: reason".
     *
     * The label is the row's bold name (e2e fixes 2 #3): the theme's or plugin's name from $labels, else its key
     * (stylesheet or basename) when it has none. Two failing items with the same name get their key in parentheses.
     *
     * @param array<string, ItemStatus> $statuses
     * @param array<string, string>     $labels key → name the row shows
     * @return list<string>
     */
    public static function failures(array $statuses, array $labels = []): array
    {
        $failing = [];
        foreach ($statuses as $status) {
            $problem = $status->problem();
            if (null !== $problem) {
                $key = $status->mapping->key;
                $name = trim($labels[$key] ?? '');
                $failing[] = ['' === $name ? $key : $name, $key, $problem];
            }
        }
        $counts = array_count_values(array_column($failing, 0));
        $lines = [];
        foreach ($failing as [$label, $key, $problem]) {
            if ($counts[$label] > 1 && $label !== $key) {
                $label .= ' (' . $key . ')';
            }
            $lines[] = $label . ': ' . $problem;
        }

        return $lines;
    }

    /**
     * Plain-language text for a stored per-repository error code (spec call 7).
     *
     * @param int $rateLimitedUntil When GitHub's rate limit resets (0: unknown).
     */
    public static function errorText(string $code, string $detail, string $repo, int $rateLimitedUntil = 0): string
    {
        if (RepoState::REPO_PUBLIC === $code) {
            /* translators: %s: owner/repo. */
            return sprintf(__('Error: repository %s was refused as public by an earlier version. It is checked again at the next check.', 'pc-theme-release'), $repo);
        }
        if (RepoState::REPO_REPLACED === $code) {
            /* translators: %s: owner/repo. */
            return sprintf(__('Error: repository %s on GitHub is not the one that was added (its GitHub id changed: deleted and created again?). Nothing is offered or installed. If this is intended, remove it here and add it again.', 'pc-theme-release'), $repo);
        }
        if (RepoState::BRANCH_MISSING === $code) {
            /* translators: %s: branch name. */
            return sprintf(__('Error: branch %s not found on GitHub. Nothing is offered.', 'pc-theme-release'), $detail);
        }
        if (GitHubErrorKind::RateLimited->value === $code && $rateLimitedUntil > 0) {
            /* translators: %s: date and time the rate limit resets. */
            return sprintf(__('Error: GitHub rate limit reached; rate-limited until %s. The plugin waits until then.', 'pc-theme-release'), Environment::date('Y-m-d H:i', $rateLimitedUntil));
        }

        return match (GitHubErrorKind::tryFrom($code)) {
            GitHubErrorKind::Unauthorized => __('Error: the GitHub token expired or was revoked.', 'pc-theme-release'),
            /* translators: %s: owner/repo. */
            GitHubErrorKind::NotFound => sprintf(__('Error: GitHub does not show repository %s to this site: it does not exist, or it is private and the token cannot read it (without a token only public repositories can be read).', 'pc-theme-release'), $repo),
            GitHubErrorKind::RateLimited => __('Error: GitHub rate limit reached. The plugin waits until it resets.', 'pc-theme-release'),
            GitHubErrorKind::Forbidden => __('Error: GitHub refused the request (403). Check the token permissions.', 'pc-theme-release'),
            GitHubErrorKind::Server => __('Error: GitHub answered with a server error. It is retried at the next check.', 'pc-theme-release'),
            GitHubErrorKind::Transport => __('Error: GitHub could not be reached from this server.', 'pc-theme-release'),
            GitHubErrorKind::NoToken => __('Error: no usable GitHub token.', 'pc-theme-release'),
            GitHubErrorKind::TooLarge => __('Error: GitHub\'s answer was larger than the plugin accepts. It is retried at the next check.', 'pc-theme-release'),
            default => __('Error: GitHub returned an unexpected answer.', 'pc-theme-release'),
        };
    }

    /** Plain-language text for a stored warning code (RepoState::*). */
    public static function warningText(string $code): string
    {
        return match ($code) {
            RepoState::TAGS_TRUNCATED => __('Warning: more than 1000 tags; only the first 1000 GitHub returns are read. Delete old tags.', 'pc-theme-release'),
            RepoState::CONTAINMENT_UNKNOWN => __('Warning: GitHub could not confirm the branch of the newest tag. Nothing is offered until the next check.', 'pc-theme-release'),
            RepoState::OLDER_UNCONFIRMED => __('Warning: some older tags could not be confirmed; they are not listed until the next check.', 'pc-theme-release'),
            RepoState::COMPARE_BUDGET_EXHAUSTED => __('Warning: more than 30 of the newest channel tags (10 without a GitHub token) are not in the channel branch, so older tags were not checked. Delete or move the stray tags.', 'pc-theme-release'),
            default => __('Warning.', 'pc-theme-release'),
        };
    }

    /** @return list<string> Missing, Git Updater, frozen, then the offer or the check summary. */
    private function headline(): array
    {
        $lines = [];
        if ($this->missing) {
            $lines[] = $this->isPlugin() ? __('Plugin missing on disk.', 'pc-theme-release') : __('Theme missing on disk.', 'pc-theme-release');
        }
        if ($this->otherUpdater) {
            $lines[] = $this->conflictText();
        }
        if ($this->ownTokenMissing) {
            $lines[] = self::ownTokenMissingText();
        }
        if ($this->mapping->frozen) {
            $lines[] = __('Frozen after a version change: no update notices.', 'pc-theme-release');
        }
        // E2e fixes 2 #2: an offer is announced once, in the Available cell.
        if (0 === $this->state->checkedAt) {
            $lines[] = __('Not checked yet.', 'pc-theme-release');
        } elseif ($this->upToDate()) {
            $lines[] = __('Up to date.', 'pc-theme-release');
        }

        return $lines;
    }

    /** Checked, nothing to offer, and nothing else to say about it. */
    private function upToDate(): bool
    {
        return null === $this->state->error
            && ! $this->unconfirmed()
            && ! $this->mapping->frozen
            && null === $this->offer
            && null === $this->outOfChannelText()
            && ! $this->noChannelTag()
            && null === $this->unresolved()
            && null === $this->ancestry
            && null === $this->refused
            && null === $this->failedOffer
            && ! $this->ownTokenMissing
            && null === $this->verification;
    }

    /** @return list<string> The check's error and warnings. */
    private function problemLines(): array
    {
        $lines = [];
        $error = $this->error();
        if (null !== $error) {
            $lines[] = $error;
        }
        foreach ($this->state->warnings as $warning) {
            $lines[] = self::warningText($warning);
        }
        if (self::ANCESTRY_NOT_NEWER === $this->ancestry) {
            $lines[] = self::notNewerText();
        } elseif (self::ANCESTRY_UNCONFIRMED === $this->ancestry) {
            $lines[] = self::ancestryUnconfirmedText();
        }
        $refused = $this->refusedText();
        if (null !== $refused) {
            $lines[] = $refused;
        }
        $failed = $this->failedOfferText();
        if (null !== $failed) {
            $lines[] = $failed;
        }
        $verification = $this->verificationText();
        if (null !== $verification) {
            $lines[] = $verification;
        }

        return $lines;
    }

    /** The one text for an item whose own token is gone (review #9: the Themes and Plugins tabs said it differently). */
    public static function ownTokenMissingText(): string
    {
        return __('Error: own token required, enter it again (this item does not use the shared token).', 'pc-theme-release');
    }

    /** The one text for a tag an automatic rollback refused, or null when there is none (review #9). */
    public function failedOfferText(): ?string
    {
        if (null === $this->failedOffer) {
            return null;
        }

        /* translators: %s: tag, e.g. v1.5.1 */
        return sprintf(__('%s is not offered again: it was rolled back automatically after a fatal error. Use Offer again to allow it.', 'pc-theme-release'), $this->failedOffer->tag);
    }

    /** What the last post-update check said, when it did not pass (D9, D10, D19, R11). */
    public function verificationText(): ?string
    {
        $verification = $this->verification;
        if (null === $verification) {
            return null;
        }
        if (ItemStore::ROLLED_BACK === $verification['state'] && ItemStore::UNFINISHED === $verification['detail']) {
            /* translators: %s: tag */
            return sprintf(__('Automatically rolled back: the update to %s did not finish (the server stopped it while copying files). The previous version was restored. Update again.', 'pc-theme-release'), $verification['tag']);
        }
        if (ItemStore::ROLLED_BACK === $verification['state']) {
            /* translators: 1: tag, 2: short error, e.g. "E_ERROR in acme.php" */
            return sprintf(__('Automatically rolled back: %1$s caused a fatal error (%2$s). The previous version was restored; database changes it made remain.', 'pc-theme-release'), $verification['tag'], $verification['detail']);
        }
        if (ItemStore::FATAL === $verification['state'] && str_starts_with($verification['detail'], ItemStore::RESTORE_FAILED . ':')) {
            /* translators: 1: tag, 2: folder of the kept backup */
            return sprintf(__('Error: the update to %1$s needs the previous version back, but it could not be put back automatically (the files could not be written). Its copy is kept in %2$s. Update again: the update uses that copy as its backup. Or roll back to an earlier version.', 'pc-theme-release'), $verification['tag'], substr($verification['detail'], strlen(ItemStore::RESTORE_FAILED) + 1));
        }
        if (ItemStore::NOT_VERIFIED === $verification['state'] && ItemStore::UNFINISHED === $verification['detail']) {
            /* translators: %s: tag */
            return sprintf(__('Not verified: the update to %s did not finish (the server stopped it while copying files) and no backup could be taken on this filesystem, so its files may be incomplete. Update again.', 'pc-theme-release'), $verification['tag']);
        }
        if (ItemStore::FATAL === $verification['state']) {
            /* translators: %s: short error */
            return sprintf(__('Error: the check found a fatal error with this version (%s) and there was no backup to restore it automatically. Roll back to an earlier version.', 'pc-theme-release'), $verification['detail']);
        }
        $text = __('Not verified: the check after the update could not tell whether the site still works. The new version stays.', 'pc-theme-release');
        if ($verification['skipped'] > 0) {
            /* translators: %d: number of sites. */
            $text .= ' ' . sprintf(_n('%d site was not checked.', '%d sites were not checked.', $verification['skipped'], 'pc-theme-release'), $verification['skipped']);
        }

        return $text;
    }

    /** Why another updater keeps the item out of the plugin's hands. */
    public function conflictText(): string
    {
        if (! $this->isPlugin()) {
            return __('Managed by Git Updater (GitHub Theme URI). Deactivate Git Updater to manage it here.', 'pc-theme-release');
        }
        if ('git_updater' === $this->conflictReason) {
            return __('Error: managed by Git Updater (GitHub Plugin URI header). Remove the header to manage it here. Nothing is offered.', 'pc-theme-release');
        }

        return __('Error: the plugin\'s Update URI names another host or repository, so another updater manages it. Nothing is offered.', 'pc-theme-release');
    }

    /**
     * The notice under a mapped plugin's row on the Plugins screen (spec D8, R7): the other-updater error, else the
     * missing Update URI warning, else the verification state; null when all is well.
     *
     * @return array{0: 'error'|'warning', 1: string}|null
     */
    public function pluginRowNotice(): ?array
    {
        if (! $this->isPlugin()) {
            return null;
        }
        if ($this->otherUpdater) {
            return ['error', $this->conflictText()];
        }
        $warning = $this->updateUriWarning();
        if (null !== $warning) {
            return ['warning', $warning];
        }
        $verification = $this->verificationText();

        return null === $verification ? null : ['warning', $verification];
    }

    /** D8: the warning for a mapped plugin without `Update URI`. */
    public function updateUriWarning(): ?string
    {
        if (! $this->noUpdateUri) {
            return null;
        }

        /* translators: %s: the header line to add, e.g. "Update URI: https://github.com/acme/plugin" */
        return sprintf(__('Warning: add "%s" to the plugin header so WordPress never asks wordpress.org about it.', 'pc-theme-release'), 'Update URI: https://github.com/' . $this->mapping->repo->full());
    }

    /** @return list<string> Facts about the installed tag, then when it was checked. */
    private function notes(): array
    {
        $lines = [];
        if ($this->tagMoved) {
            $lines[] = __('Warning: the installed tag now points to a different commit (tag moved).', 'pc-theme-release');
        }
        if ($this->tagDeleted) {
            $lines[] = self::tagDeletedText();
        } elseif ($this->tagOtherChannel && null === $this->outOfChannelText()) {
            // Said once: the out-of-channel line already names the channel the installed tag is from.
            $lines[] = __('Note: the installed tag belongs to the other channel.', 'pc-theme-release');
        }
        if (null !== $this->mapping->record && $this->mapping->record->versionMismatch) {
            $lines[] = $this->isPlugin() ? __('Note: the plugin header Version differs from the tag.', 'pc-theme-release') : __('Note: style.css Version differs from the tag.', 'pc-theme-release');
        }
        $uri = $this->updateUriWarning();
        if (null !== $uri) {
            $lines[] = $uri;
        }
        if ($this->state->checkedAt > 0) {
            /* translators: %s: date and time. */
            $lines[] = sprintf(__('Checked %s', 'pc-theme-release'), Environment::date('Y-m-d H:i', $this->state->checkedAt));
        }

        return $lines;
    }

    /** "v1.5.1 refused: style.css says 1.5.6" while the strict version check holds that tag back (spec C5). */
    public function refusedText(): ?string
    {
        $refused = $this->refused;
        if (null === $refused) {
            return null;
        }
        if ('' === $refused->version) {
            $none = $this->isPlugin()
                /* translators: %s: tag, e.g. v1.5.1 */
                ? __('%s refused: the plugin\'s main file has no Version', 'pc-theme-release')
                /* translators: %s: tag, e.g. v1.5.1 */
                : __('%s refused: style.css has no Version', 'pc-theme-release');

            return sprintf($none, $refused->tag);
        }
        $says = $this->isPlugin()
            /* translators: 1: tag, e.g. v1.5.1, 2: the plugin's Version header, e.g. 1.5.6 */
            ? __('%1$s refused: the plugin\'s main file says %2$s', 'pc-theme-release')
            /* translators: 1: tag, e.g. v1.5.1, 2: style.css Version, e.g. 1.5.6 */
            : __('%1$s refused: style.css says %2$s', 'pc-theme-release');

        return sprintf($says, $refused->tag, $refused->version);
    }

    /** The compare limit was reached before any tag of the channel was confirmed, and the check did not fail. */
    public function nothingConfirmed(): bool
    {
        return null === $this->state->offerable
            && null === $this->state->error
            && $this->state->hasWarning(RepoState::COMPARE_BUDGET_EXHAUSTED);
    }

    private static function nothingConfirmedText(): string
    {
        return __('No tag of this channel could be confirmed in the branch (compare limit reached), so nothing is offered.', 'pc-theme-release');
    }

    private static function notNewerText(): string
    {
        return __('The newest tag is not newer than the installed commit.', 'pc-theme-release');
    }

    private static function ancestryUnconfirmedText(): string
    {
        return __('Warning: GitHub could not confirm that the newest tag comes after the installed commit. Nothing is offered until the next check.', 'pc-theme-release');
    }

    private static function tagDeletedText(): string
    {
        return __('The installed tag is no longer on GitHub.', 'pc-theme-release');
    }
}
