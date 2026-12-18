<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Domain\Release;

use ProCoders\ThemeRelease\Core\Config\Channel;
use ProCoders\ThemeRelease\Core\Config\SiteContext;
use ProCoders\ThemeRelease\Core\GitHub\GitHubClient;
use ProCoders\ThemeRelease\Core\GitHub\GitHubError;
use ProCoders\ThemeRelease\Core\GitHub\GitHubErrorKind;
use ProCoders\ThemeRelease\Core\GitHub\RepoName;
use ProCoders\ThemeRelease\Core\GitHub\Repository;
use ProCoders\ThemeRelease\Core\Security\TokenRef;
use ProCoders\ThemeRelease\Core\Support\Environment;
use ProCoders\ThemeRelease\Core\Support\Hooks;
use ProCoders\ThemeRelease\Core\Support\Keys;
use ProCoders\ThemeRelease\Core\Support\Storage;
use ProCoders\ThemeRelease\Domain\Package\Mapping;
use ProCoders\ThemeRelease\Domain\Package\MappingRepository;

/**
 * Re-checks GitHub for one or all mapped repositories (cron, Check now, webhook) and re-injects offers.
 * Never installs anything. A repository's channel releases are its tags with the channel's suffix whose
 * commit is contained in the channel branch (spec call 1).
 */
final class Checker
{
    /** The channel's releases of a repository from its tags (built here: it needs only the cache and the clock). */
    private readonly ChannelResolver $resolver;

    public function __construct(
        private readonly SiteContext $site,
        private readonly MappingRepository $mappings,
        private readonly GitHubClient $github,
        private readonly StateStore $state,
        private readonly StatusLog $log,
        private readonly Storage $storage,
        private readonly Environment $env,
        private readonly Tokens $tokens,
    ) {
        $this->resolver = new ChannelResolver($storage, $env);
    }

    /**
     * The GitHub client of this mapping's token (its own, else the shared one, plan R8). Every entry point takes it
     * once and passes it down; downloads go through it too (D4).
     */
    public function clientFor(Mapping $mapping): GitHubClient
    {
        return $this->tokens->client($this->github, $mapping);
    }

    /** Whether this mapping may be checked now (a channel, and its token: own flag or a usable shared one). */
    private function operational(Mapping $mapping): bool
    {
        return $this->tokens->operational($mapping);
    }

    /** @return int Number of repositories checked (0 when the site is not operational). */
    public function checkAll(string $trigger): int
    {
        // A stored pair the plugin no longer accepts (e.g. theme "../uploads") is removed and logged once.
        foreach ($this->mappings->dropInvalid() as $stylesheet) {
            $this->log->add('mapping_dropped_invalid', $stylesheet);
        }
        // Each item with its own token, or every item with the shared one (plan R8).
        $usable = array_filter($this->mappings->all(), fn (Mapping $mapping): bool => $this->operational($mapping));
        if ([] === $usable && ! $this->site->isOperational()) {
            return 0;
        }
        Hooks::action(Hooks::BEFORE_CHECK, $trigger);
        $count = 0;
        foreach ($usable as $mapping) {
            $this->checkMapping($mapping, $trigger);
            $count++;
        }
        $this->checkDeliveries();
        $this->state->setInt(Keys::LAST_CHECK_AT, $this->env->now());
        UpdateTransient::refresh();
        Hooks::action(Hooks::AFTER_CHECK, $trigger, $count);

        return $count;
    }

    /** Checks only the mapping of $repo; false when it is not managed or the site is not operational. */
    public function checkRepo(RepoName $repo, string $trigger): bool
    {
        $mapping = $this->mappings->findByRepo($repo);
        if (null === $mapping || ! $this->operational($mapping)) {
            return false;
        }
        $this->checkMapping($mapping, $trigger);
        UpdateTransient::refresh();

        return true;
    }

    /** Cron entry point. */
    public function runScheduled(): void
    {
        $this->state->setInt(Keys::LAST_CRON_AT, $this->env->now());
        $this->checkAll('cron');
    }

    /**
     * The id of a repository about to be mapped (audit N1), public or private, or null when GitHub cannot tell now
     * (the next check stores it, trust on first use).
     */
    public function idForNewMapping(RepoName $repo, ?TokenRef $token = null): ?int
    {
        try {
            return (null === $token ? $this->github : $this->github->usingToken($token))->repository($repo)->id;
        } catch (GitHubError) {
            return null;
        }
    }

    /**
     * Whether GitHub still has the mapped repository under its stored id (audit N1), public or private. Stores the id
     * when none is stored yet (trust on first use). Null refusal: it is the mapped one.
     *
     * @return array{0: string|null, 1: Repository|null} refusal code (RepoState::REPO_*, or NotFound's code), what GitHub said
     *
     * @throws GitHubError For failures other than "not found".
     */
    private function identity(GitHubClient $client, Mapping $mapping): array
    {
        try {
            $repository = $client->repository($mapping->repo);
        } catch (GitHubError $error) {
            if (GitHubErrorKind::NotFound === $error->kind) {
                return [GitHubErrorKind::NotFound->value, null];
            }
            throw $error;
        }
        if (null !== $mapping->repoId && $repository->id !== $mapping->repoId) {
            return [RepoState::REPO_REPLACED, $repository];
        }
        if (null === $mapping->repoId) {
            $this->mappings->setRepoId($mapping->key, $repository->id);
        }

        return [null, $repository];
    }

    /**
     * Right before a download (audit N3): the repository is still the mapped one, and the commit is in the
     * channel branch as GitHub resolves it now. Nothing cached is used.
     *
     * @return array{refusal: string|null, names: list<RepoName>} refusal: RepoState::REPO_* / NotFound's code,
     *         RepoState::BRANCH_MISSING or "not_in_branch"; names: the repository's current name too (after a rename).
     *
     * @throws GitHubError When GitHub could not answer (rate limit included).
     */
    public function confirmForInstall(Mapping $mapping, string $sha): array
    {
        $client = $this->clientFor($mapping);
        [$refusal, $repository] = $this->identity($client, $mapping);
        $names = null === $repository?->name || $repository->name->equals($mapping->repo) ? [] : [$repository->name];
        $channel = $this->site->channel();
        if (null !== $refusal || null === $channel) {
            return ['refusal' => $refusal ?? 'not_in_branch', 'names' => $names];
        }
        $head = $client->branchHead($mapping->repo, $mapping->branch($this->site->settings(), $channel));
        if (null === $head) {
            return ['refusal' => RepoState::BRANCH_MISSING, 'names' => $names];
        }
        $contained = 'contained' === $client->compare($mapping->repo, $head, $sha)['status'];

        return ['refusal' => $contained ? null : 'not_in_branch', 'names' => $names];
    }

    /**
     * The channel tags of a repository about to be installed as a new plugin (spec D6), resolved now and not stored:
     * the provisional mapping is the repository, its token and its branch. Refusal codes as confirmForInstall().
     *
     * @return array{refusal: string|null, state: RepoState|null}
     *
     * @throws GitHubError When GitHub could not answer.
     */
    public function resolveForInstall(Mapping $mapping): array
    {
        $channel = $this->site->channel();
        if (null === $channel) {
            return ['refusal' => 'not_in_branch', 'state' => null];
        }
        $client = $this->clientFor($mapping);
        [$refusal] = $this->identity($client, $mapping);
        if (null !== $refusal) {
            return ['refusal' => $refusal, 'state' => null];
        }
        $branch = $mapping->branch($this->site->settings(), $channel);

        return ['refusal' => null, 'state' => $this->resolver->resolve($client, $mapping->repo, $channel, $branch, $client->tags($mapping->repo))];
    }

    /**
     * Refreshes the ancestry verdict (audit N2) after the installed record changed without a check (Record
     * installed tag, Unfreeze), so the stored offer stays true. One compare at most; nothing when not operational.
     */
    public function confirmAncestry(string $stylesheet): void
    {
        $mapping = $this->mappings->get($stylesheet);
        $channel = $this->site->channel();
        if (null === $mapping || null === $channel || ! $this->operational($mapping)) {
            return;
        }
        $state = $this->state->repo($mapping->repo);
        if ($state->context !== RepoState::contextFor($channel, $mapping->branch($this->site->settings(), $channel))) {
            return;
        }
        $verdict = $this->withAncestry($this->clientFor($mapping), $mapping, $state);
        if ($verdict !== $state) {
            $this->state->saveRepo($mapping->repo, $verdict);
        }
    }

    /**
     * After every tag check of a cron or Check now round (never for a webhook or a new mapping): the GitHub
     * delivery log of this site webhook, per repository (spec call 1). Without any webhook secret nothing is read
     * and every stored result is removed (spec call 15); a theme without a secret of its own, global or constant is
     * skipped and its result removed (per-theme secret spec call 7). A repository that is not the mapped one is skipped.
     */
    private function checkDeliveries(): void
    {
        if (! $this->site->webhookInUse()) {
            $this->state->forgetDeliveries();
            return;
        }
        $github = $this->github;
        $endpoint = rest_url(Keys::REST_NAMESPACE . '/webhook');
        $prefix = rest_get_url_prefix();
        $notMapped = [RepoState::REPO_PUBLIC, RepoState::REPO_REPLACED, GitHubErrorKind::NotFound->value];
        foreach ($this->mappings->all() as $mapping) {
            $inUse = $this->site->webhookInUseFor($mapping->key, $mapping->repo->full());
            if (! $inUse || in_array($this->state->repo($mapping->repo)->error, $notMapped, true)) {
                // No secret for this theme (it means to receive nothing), or not the mapped repository now: what was
                // read about it before no longer applies.
                $this->state->forgetDelivery($mapping->repo);
                continue;
            }
            // The delivery log is read with the token of the item that owns the webhook (spec C5); without a token
            // GitHub shows no webhooks, so nothing is read and only the deliveries the site received count.
            $client = $this->tokens->client($github, $mapping);
            if ($client->isAnonymous()) {
                $this->state->forgetDelivery($mapping->repo);
                continue;
            }
            (new DeliveryCheck($client, $this->state, $this->env))->check($mapping->repo, $endpoint, $prefix);
        }
    }

    private function checkMapping(Mapping $mapping, string $trigger): void
    {
        $client = $this->clientFor($mapping);
        $channel = $this->site->channel();
        if (null === $channel) {
            return;
        }
        $previous = $this->state->repo($mapping->repo);
        $branch = $mapping->branch($this->site->settings(), $channel);
        $context = RepoState::contextFor($channel, $branch);
        try {
            [$refusal] = $this->identity($client, $mapping);
            if (null !== $refusal) {
                // Not the mapped repository: nothing it listed may be offered, rolled back to or installed.
                $this->log->add($trigger . '_failed', $mapping->repo->full(), '', GitHubErrorKind::NotFound->value === $refusal ? 404 : 0);
                $this->state->saveRepo($mapping->repo, new RepoState([], null, [], $this->env->now(), $refusal, $mapping->repo->full(), [], $context));
                Hooks::action(Hooks::REPO_CHECK_FAILED, $mapping, $refusal, GitHubErrorKind::NotFound->value === $refusal ? 404 : 0, $trigger);
                return;
            }
            $state = $this->resolver->resolve($client, $mapping->repo, $channel, $branch, $client->tags($mapping->repo));
        } catch (GitHubError $error) {
            $failed = $this->failed($previous, $channel, $branch, $error, $mapping->repo);
            $this->log->add($trigger . '_failed', $mapping->repo->full(), '', $error->httpStatus);
            $this->state->saveRepo($mapping->repo, $failed);
            Hooks::action(Hooks::REPO_CHECK_FAILED, $mapping, $error->kind->value, $error->httpStatus, $trigger);
            return;
        }
        $state = $this->withAncestry($client, $this->mappings->get($mapping->key) ?? $mapping, $state);
        $this->state->saveRepo($mapping->repo, $state);
        // A round whose newest tag could not be confirmed is reported as failed by Check now; log it apart.
        $event = $state->hasWarning(RepoState::CONTAINMENT_UNKNOWN) ? '_unconfirmed' : '_checked';
        $this->log->add($trigger . $event, $mapping->repo->full(), null === $state->offerable ? '' : $state->offerable->tag);
        Hooks::action(Hooks::REPO_CHECKED, $mapping, $state, $trigger);
        $this->announce($mapping, $previous, $state, $context, $trigger);
    }

    /**
     * A newer channel release than the one this branch and channel knew before (a new tag, not a moved one): for
     * notifications. Not for the first check of a repository or after a channel or branch change, where every tag is
     * "new"; whether it is offered still depends on the installed record, freeze and the other rules.
     */
    private function announce(Mapping $mapping, RepoState $previous, RepoState $state, string $context, string $trigger): void
    {
        $known = $previous->offerable;
        $found = $state->offerable;
        if (null === $found || null === $known || $previous->context !== $context || $found->version()->compare($known->version()) <= 0) {
            return;
        }
        Hooks::action(Hooks::RELEASE_FOUND, $mapping, $found, $known, $trigger);
    }

    /**
     * The state with the verdict whether the offerable tag's commit comes after the installed one (audit N2), on a
     * production site only.
     * Asked only when it decides an offer: a record exists, the commits differ, and the tag is newer than
     * the recorded one. "unknown" when GitHub could not answer (never offered until the next check).
     */
    private function withAncestry(GitHubClient $client, Mapping $mapping, RepoState $state): RepoState
    {
        $record = $mapping->record;
        $candidate = $state->offerable;
        // Staging offers the newest tag of the branch by its version alone (Offers::ancestryRefusal()): no compare.
        if (Channel::Staging === $this->site->channel()) {
            return $state;
        }
        if (null === $record || null === $candidate || $record->sha === $candidate->sha || null !== $state->ancestryFor($record->sha, $candidate->sha)) {
            return $state;
        }
        $installed = SemVer::parse($record->tag);
        if (null !== $installed && $candidate->version()->compare($installed) <= 0) {
            return $state;
        }
        try {
            $status = $client->compareCommits($mapping->repo, $record->sha, $candidate->sha);
        } catch (GitHubError) {
            $status = 'unknown';
        }

        return $state->withAncestry($record->sha, $candidate->sha, $status);
    }

    /**
     * Why this round failed, for the channel and branch in force now, so the screen shows it. What was
     * known is kept only when it was learnt for this same channel and branch.
     */
    private function failed(RepoState $previous, Channel $channel, string $branch, GitHubError $error, RepoName $repo): RepoState
    {
        $context = RepoState::contextFor($channel, $branch);
        $same = $previous->context === $context;

        return new RepoState(
            $same ? $previous->releases : [],
            null,
            $same ? $previous->tagShas : [],
            $this->env->now(),
            $error->kind->value,
            $repo->full(),
            $same ? $previous->warnings : [],
            $context,
        );
    }
}
