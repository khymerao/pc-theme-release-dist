<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Domain\Release;

use ProCoders\ThemeRelease\Core\Config\Channel;
use ProCoders\ThemeRelease\Core\GitHub\GitHubClient;
use ProCoders\ThemeRelease\Core\GitHub\GitHubError;
use ProCoders\ThemeRelease\Core\GitHub\RepoName;
use ProCoders\ThemeRelease\Core\Support\Environment;
use ProCoders\ThemeRelease\Core\Support\Keys;
use ProCoders\ThemeRelease\Core\Support\Storage;

/**
 * A repository's channel releases from its tags (spec call 1): the tags with the channel's suffix whose commit is
 * contained in the channel branch, newest first, each containment answer cached by the branch head's SHA. Checker
 * asks it; it never stores the result.
 */
final class ChannelResolver
{
    public const int LIST_SIZE = 20;
    public const int CONTAINMENT_TTL = 3600;
    /** Uncached compare calls per repository and check, to bound API use (builder's call). */
    public const int COMPARE_BUDGET = 30;
    /** The same limit for anonymous calls, which share 60 requests an hour per server address. */
    public const int ANONYMOUS_COMPARE_BUDGET = 10;

    public function __construct(private readonly Storage $storage, private readonly Environment $env)
    {
    }

    /**
     * The channel releases of a repository: newest first, at most LIST_SIZE, each confirmed in the branch as
     * its head resolves now (audit N5: the head is resolved once, every compare is against that SHA).
     *
     * @param array{tags: list<array{name: string, sha: string}>, truncated: bool} $tags
     *
     * @throws GitHubError Only for failures that make the whole result unusable.
     */
    public function resolve(GitHubClient $client, RepoName $repo, Channel $channel, string $branch, array $tags): RepoState
    {
        $context = RepoState::contextFor($channel, $branch);
        // Every tag GitHub listed (both channels): "is the installed tag still on GitHub?" is judged against all of them.
        $tagShas = [];
        foreach ($tags['tags'] as $tag) {
            $tagShas[$tag['name']] ??= $tag['sha'];
        }
        $warnings = $tags['truncated'] ? [RepoState::TAGS_TRUNCATED] : [];
        $candidates = self::channelTags($tags['tags'], $channel);
        $head = [] === $candidates ? '' : $client->branchHead($repo, $branch);
        if (null === $head) {
            return new RepoState([], null, $tagShas, $this->env->now(), RepoState::BRANCH_MISSING, $branch, $warnings, $context);
        }

        $releases = [];
        $unknownAboveBest = false;
        $budget = $client->isAnonymous() ? self::ANONYMOUS_COMPARE_BUDGET : self::COMPARE_BUDGET;
        foreach ($candidates as $tag) {
            if (count($releases) >= self::LIST_SIZE) {
                break;
            }
            $cached = $this->cachedDate($repo, $head, $tag['sha']);
            if (null !== $cached) {
                $releases[] = new ChannelRelease($tag['name'], $tag['sha'], $cached > 0 ? $cached : null);
                continue;
            }
            if ($budget <= 0) {
                // Every compare so far answered: the stray tags are known not to be in the branch. Nothing
                // is offered (no release found), but the check itself completed; the stray-tag warning says why.
                $warnings[] = RepoState::COMPARE_BUDGET_EXHAUSTED;
                break;
            }
            $budget--;
            $result = $this->confirm($client, $repo, $head, $tag);
            if ($result instanceof ChannelRelease) {
                $releases[] = $result;
            } elseif ('unknown' === $result && [] === $releases) {
                // Unknown: nothing below it may be offered as "the newest" (A6).
                $unknownAboveBest = true;
            } elseif ('unknown' === $result) {
                // An older tag that could not be confirmed drops out of the list until the next check.
                $warnings[] = RepoState::OLDER_UNCONFIRMED;
            }
        }

        $offerable = $unknownAboveBest || [] === $releases ? null : $releases[0];
        if ($unknownAboveBest) {
            $warnings[] = RepoState::CONTAINMENT_UNKNOWN;
        }

        return new RepoState($releases, $offerable, $tagShas, $this->env->now(), null, '', array_values(array_unique($warnings)), $context);
    }

    /**
     * One uncached compare against the branch head: the release when the tag's commit is in it (and caches
     * that answer, keyed by the head SHA), "not_contained", or "unknown" when GitHub could not answer.
     *
     * @param array{name: string, sha: string} $tag
     * @return ChannelRelease|'not_contained'|'unknown'
     */
    private function confirm(GitHubClient $client, RepoName $repo, string $head, array $tag): ChannelRelease|string
    {
        try {
            $result = $client->compare($repo, $head, $tag['sha']);
        } catch (GitHubError) {
            return 'unknown';
        }
        if ('contained' !== $result['status']) {
            // The head exists (just resolved): a 404 here means GitHub could not compare this commit.
            return 'branch_missing' === $result['status'] ? 'unknown' : 'not_contained';
        }
        $this->storage->setTransient(self::cacheKey($repo, $head, $tag['sha']), $result['date'] ?? 0, self::CONTAINMENT_TTL);

        return new ChannelRelease($tag['name'], $tag['sha'], $result['date']);
    }

    /**
     * Tags of the channel (SemVer with the channel's suffix), each name once, newest first.
     *
     * @param list<array{name: string, sha: string}> $tags
     * @return list<array{name: string, sha: string}>
     */
    private static function channelTags(array $tags, Channel $channel): array
    {
        $result = [];
        foreach ($tags as $tag) {
            $version = SemVer::parse($tag['name']);
            if (null === $version || $version->isPrerelease() !== $channel->takesPrerelease() || isset($result[$tag['name']])) {
                continue;
            }
            $result[$tag['name']] = [$tag, $version];
        }
        usort($result, static fn (array $a, array $b): int => $b[1]->compare($a[1]));

        return array_map(static fn (array $pair): array => $pair[0], $result);
    }

    /** Commit date (0 when unknown) of a cached positive result, or null when not cached. */
    private function cachedDate(RepoName $repo, string $head, string $sha): ?int
    {
        $value = $this->storage->transient(self::cacheKey($repo, $head, $sha));

        return is_int($value) ? $value : null;
    }

    /** Keyed by the branch head's SHA: a cached "contained" is a fact about that commit, never about a ref name. */
    private static function cacheKey(RepoName $repo, string $head, string $sha): string
    {
        return Keys::COMPARE_PREFIX . md5($repo->full() . '|' . $head . '|' . $sha);
    }
}
