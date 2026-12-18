<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Core\GitHub;

use ProCoders\ThemeRelease\Core\Security\SecretKind;
use ProCoders\ThemeRelease\Core\Security\SecretSource;
use ProCoders\ThemeRelease\Core\Security\Secrets;
use ProCoders\ThemeRelease\Core\Security\TokenRef;
use ProCoders\ThemeRelease\Core\Support\Environment;
use ProCoders\ThemeRelease\Core\Support\Hooks;
use ProCoders\ThemeRelease\Core\Support\Keys;
use ProCoders\ThemeRelease\Core\Support\Storage;

/**
 * The GitHub REST calls the plugin needs. The token goes only into the Authorization header of requests
 * to https://api.github.com; a renamed repository's permanent redirect to api.github.com/repositories/{id}
 * is followed once with it, the zipball's redirect to codeload.github.com without it, and only for the
 * mapped repository and the requested commit (audit N7). Also keeps GitHub's rate-limit and token-expiry answers.
 * Without any token (no shared token set, no own token for the item) the calls carry no Authorization header: GitHub
 * then answers for public repositories only, at most 60 requests an hour per server address.
 */
final class GitHubClient
{
    public const string API_BASE = 'https://api.github.com';
    public const string DOWNLOAD_HOST = 'codeload.github.com';
    /** The packages this plugin offers: a commit zipball of the GitHub API, nothing else. */
    public const string PACKAGE_PATTERN = '#^https://api\.github\.com/repos/([^/]+)/([^/]+)/zipball/([0-9a-f]{40})$#';
    /** A full commit SHA as GitHub returns it. */
    public const string SHA_PATTERN = '/^[0-9a-f]{40}$/';
    public const int PER_PAGE = 100;
    public const int MAX_TAG_PAGES = 10;
    /** Largest accepted API answer body, in bytes (at most 2 MiB, audit S11). */
    public const int MAX_API_BYTES = 2_097_152;
    private const int API_TIMEOUT = 15;
    private const int DOWNLOAD_TIMEOUT = 300;
    private const array REDIRECTS = [301, 302, 303, 307, 308];
    /** Where GitHub moves a renamed or transferred repository's API paths (followed once, with the token). */
    private const string MOVED_PATTERN = '#^https://api\.github\.com/repositories/[1-9][0-9]{0,19}(?:/[A-Za-z0-9._~%/-]*)?(?:\?[^\#\s]*)?$#';
    /** The codeload path of a zipball: /{owner}/{repo}/legacy.zip/{sha} (or /zip/). */
    private const string CODELOAD_PATH = '#^/([^/]+)/([^/]+)/(?:legacy\.)?zip/([0-9a-f]{40})$#';

    /** The token this client's calls use; null: the shared token. */
    private ?TokenRef $tokenRef = null;

    public function __construct(
        private readonly HttpClient $http,
        private readonly Secrets $secrets,
        private readonly Storage $storage,
        private readonly Environment $env,
    ) {
    }

    /** A client whose calls use the given token (an item's own, or the shared one); this client is unchanged. */
    public function usingToken(TokenRef $ref): self
    {
        $client = clone $this;
        $client->tokenRef = TokenRef::SHARED === $ref->id ? null : $ref;

        return $client;
    }

    /** Whether this client's calls go without a token (public repositories only). */
    public function isAnonymous(): bool
    {
        $ref = $this->tokenRef;
        if (null !== $ref) {
            return $ref->isAnonymous();
        }

        return SecretSource::None === $this->secrets->source(SecretKind::Token);
    }

    /** The id its rate-limit and expiry state is kept under: the token's, or the anonymous bucket. */
    private function stateId(): string
    {
        if ($this->isAnonymous()) {
            return TokenRef::ANONYMOUS;
        }

        return $this->tokenRef->id ?? TokenRef::SHARED;
    }

    /** The package URL core is given for one commit of a repository. */
    public static function packageUrl(RepoName $repo, string $sha): string
    {
        return self::API_BASE . $repo->apiPath() . '/zipball/' . $sha;
    }

    /**
     * Every tag (name and commit SHA), in GitHub's order; truncated when more than MAX_TAG_PAGES pages exist.
     *
     * @return array{tags: list<array{name: string, sha: string}>, truncated: bool}
     *
     * @throws GitHubError
     */
    public function tags(RepoName $repo): array
    {
        $tags = [];
        $truncated = false;
        for ($page = 1; $page <= self::MAX_TAG_PAGES; $page++) {
            $response = $this->apiGet($repo->apiPath() . '/tags?per_page=' . self::PER_PAGE . '&page=' . $page);
            $rows = json_decode($response['body'], true);
            if (! is_array($rows)) {
                throw new GitHubError(GitHubErrorKind::BadResponse, $response['status']);
            }
            foreach ($rows as $row) {
                $name = is_array($row) ? ($row['name'] ?? null) : null;
                $sha = is_array($row) && is_array($row['commit'] ?? null) ? ($row['commit']['sha'] ?? null) : null;
                if (is_string($name) && is_string($sha) && 1 === preg_match(self::SHA_PATTERN, $sha)) {
                    $tags[] = ['name' => $name, 'sha' => $sha];
                }
            }
            $hasNext = str_contains((string) ($response['headers']['link'] ?? ''), 'rel="next"');
            if (! $hasNext || count($rows) < self::PER_PAGE) {
                break;
            }
            if (self::MAX_TAG_PAGES === $page) {
                $truncated = true;
            }
        }

        return ['tags' => $tags, 'truncated' => $truncated];
    }

    /**
     * What GitHub says the repository is now (id, private, current name), by its mapped name.
     *
     * @throws GitHubError NotFound when the token cannot see it (or it is gone).
     */
    public function repository(RepoName $repo): Repository
    {
        $response = $this->apiGet($repo->apiPath());
        $data = json_decode($response['body'], true);

        return (is_array($data) ? Repository::fromApi($data) : null) ?? throw new GitHubError(GitHubErrorKind::BadResponse, $response['status']);
    }

    /**
     * The commit SHA the branch points to now, or null when GitHub has no such branch (404).
     *
     * @throws GitHubError For any other failure.
     */
    public function branchHead(RepoName $repo, string $branch): ?string
    {
        // A ref is a path: "release/2.x" keeps its slash; each segment is encoded on its own.
        $ref = implode('/', array_map('rawurlencode', explode('/', $branch)));
        try {
            $response = $this->apiGet($repo->apiPath() . '/git/ref/heads/' . $ref);
        } catch (GitHubError $error) {
            if (GitHubErrorKind::NotFound === $error->kind) {
                return null;
            }
            throw $error;
        }
        $data = json_decode($response['body'], true);
        $sha = is_array($data) && is_array($data['object'] ?? null) ? ($data['object']['sha'] ?? null) : null;
        if (! is_string($sha) || 1 !== preg_match(self::SHA_PATTERN, $sha)) {
            throw new GitHubError(GitHubErrorKind::BadResponse, $response['status']);
        }

        return $sha;
    }

    /**
     * GitHub's compare status of $head against $base: ahead ($head comes after $base), identical,
     * behind or diverged.
     *
     * @throws GitHubError NotFound when either commit is unknown to GitHub.
     */
    public function compareCommits(RepoName $repo, string $base, string $head): string
    {
        $response = $this->apiGet($repo->apiPath() . '/compare/' . rawurlencode($base) . '...' . rawurlencode($head) . '?per_page=1');
        $data = json_decode($response['body'], true);
        $status = is_array($data) ? ($data['status'] ?? null) : null;
        if (! is_string($status)) {
            throw new GitHubError(GitHubErrorKind::BadResponse, $response['status']);
        }

        return $status;
    }

    /**
     * Whether $sha is contained in $branch (compare status "behind" or "identical"), with the commit date
     * when it is; "branch_missing" when GitHub answers 404 (branch or commit missing).
     *
     * @return array{status: 'contained'|'not_contained'|'branch_missing', date: int|null}
     *
     * @throws GitHubError For any answer other than 200 or 404.
     */
    public function compare(RepoName $repo, string $branch, string $sha): array
    {
        // $branch is the branch head's SHA (Checker resolves it first, audit N5), never a bare ref name.
        $path = $repo->apiPath() . '/compare/' . rawurlencode($branch) . '...' . rawurlencode($sha);
        try {
            $response = $this->apiGet($path . '?per_page=1');
        } catch (GitHubError $error) {
            if (GitHubErrorKind::NotFound === $error->kind) {
                return ['status' => 'branch_missing', 'date' => null];
            }
            throw $error;
        }
        $data = json_decode($response['body'], true);
        $status = is_array($data) ? ($data['status'] ?? null) : null;
        if (! is_string($status)) {
            throw new GitHubError(GitHubErrorKind::BadResponse, $response['status']);
        }
        if (! in_array($status, ['behind', 'identical'], true)) {
            return ['status' => 'not_contained', 'date' => null];
        }
        $raw = $data['merge_base_commit']['commit']['committer']['date'] ?? null;
        $parsed = is_string($raw) ? strtotime($raw) : false;

        return ['status' => 'contained', 'date' => false === $parsed ? null : $parsed];
    }

    /**
     * The repository webhooks (needs the token permission Webhooks: read). Only the fields the delivery check
     * reads; a hook without an integer id is skipped. The secret and the rest of the config are never kept.
     *
     * @return list<array{id: int, active: bool, events: list<string>, url: string, content_type: string}>
     *
     * @throws GitHubError NotFound / Forbidden when the token may not read them.
     */
    public function hooks(RepoName $repo): array
    {
        $response = $this->apiGet($repo->apiPath() . '/hooks?per_page=' . self::PER_PAGE);
        $rows = json_decode($response['body'], true);
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new GitHubError(GitHubErrorKind::BadResponse, $response['status']);
        }
        $hooks = [];
        foreach ($rows as $row) {
            $id = is_array($row) ? ($row['id'] ?? null) : null;
            if (! is_int($id) || $id <= 0) {
                continue;
            }
            $config = is_array($row['config'] ?? null) ? $row['config'] : [];
            $events = is_array($row['events'] ?? null) ? array_values(array_filter($row['events'], 'is_string')) : [];
            $hooks[] = [
                'id' => $id,
                'active' => true === ($row['active'] ?? null),
                'events' => $events,
                'url' => is_string($config['url'] ?? null) ? $config['url'] : '',
                'content_type' => is_string($config['content_type'] ?? null) ? $config['content_type'] : '',
            ];
        }

        return $hooks;
    }

    /**
     * The latest deliveries of one repository webhook (GitHub keeps 3 days), in GitHub order. A row without a
     * readable `delivered_at` is skipped; a missing status code is 0 (no HTTP response).
     *
     * @return list<array{delivered_at: int, status: string, status_code: int}>
     *
     * @throws GitHubError
     */
    public function hookDeliveries(RepoName $repo, int $hookId, int $limit): array
    {
        $response = $this->apiGet($repo->apiPath() . '/hooks/' . $hookId . '/deliveries?per_page=' . $limit);
        $rows = json_decode($response['body'], true);
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new GitHubError(GitHubErrorKind::BadResponse, $response['status']);
        }
        $deliveries = [];
        foreach ($rows as $row) {
            $raw = is_array($row) ? ($row['delivered_at'] ?? null) : null;
            $time = is_string($raw) ? self::utcTime($raw) : null;
            if (null === $time) {
                continue;
            }
            $code = $row['status_code'] ?? null;
            $deliveries[] = [
                'delivered_at' => $time,
                'status' => is_string($row['status'] ?? null) ? $row['status'] : '',
                'status_code' => is_int($code) ? $code : 0,
            ];
        }

        if ([] === $deliveries && [] !== $rows) {
            // Rows came, none readable: not "no deliveries", a malformed answer (the previous result is kept).
            throw new GitHubError(GitHubErrorKind::BadResponse, $response['status']);
        }

        return $deliveries;
    }

    /** Unix time of an ISO 8601 time GitHub sends (UTC when it has no offset), or null. */
    private static function utcTime(string $value): ?int
    {
        if ('' === trim($value)) {
            return null;
        }
        try {
            return (new \DateTimeImmutable(trim($value), new \DateTimeZone('UTC')))->getTimestamp();
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Downloads the zipball of a commit into $target. The codeload redirect must be for the repository
     * ($repo or one of $alsoNamed, its current name after a rename) and for exactly this commit.
     *
     * @param list<RepoName> $alsoNamed
     *
     * @throws GitHubError
     */
    public function downloadZip(RepoName $repo, string $sha, string $target, array $alsoNamed = []): void
    {
        if (1 !== preg_match(self::SHA_PATTERN, $sha)) {
            throw new GitHubError(GitHubErrorKind::BadResponse, 0);
        }
        // Streamed into $target: a direct 200 is complete; a redirect leaves an empty file we overwrite.
        $first = $this->authenticatedGet(self::packageUrl($repo, $sha), $target, self::downloadTimeout());
        $moved = self::movedTo($first);
        if (null !== $moved) {
            $first = $this->authenticatedGet($moved, $target, self::downloadTimeout());
        }
        if (200 === $first['status']) {
            return;
        }
        if (! in_array($first['status'], self::REDIRECTS, true)) {
            $this->raiseFor($first);
        }
        $location = (string) ($first['headers']['location'] ?? '');
        if (! self::isAllowedDownloadUrl($location) || ! self::isCommitDownload($location, $sha, array_merge([$repo], $alsoNamed))) {
            throw new GitHubError(GitHubErrorKind::ForeignRedirect, $first['status']);
        }
        $second = $this->plainGet($location, $target, self::downloadTimeout());
        if (200 !== $second['status']) {
            throw new GitHubError(GitHubErrorKind::Server, $second['status']);
        }
    }

    public static function isAllowedDownloadUrl(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && 'https' === ($parts['scheme'] ?? '')
            && self::DOWNLOAD_HOST === strtolower($parts['host'] ?? '')
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && ! isset($parts['port']);
    }

    /**
     * The codeload path names one of $repos (case-insensitive) and exactly $sha; any query (GitHub's
     * temporary token for private repositories) is allowed.
     *
     * @param list<RepoName> $repos
     */
    public static function isCommitDownload(string $url, string $sha, array $repos): bool
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (1 !== preg_match(self::CODELOAD_PATH, $path, $m) || $m[3] !== $sha) {
            return false;
        }
        $named = strtolower(rawurldecode($m[1]) . '/' . rawurldecode($m[2]));
        foreach ($repos as $repo) {
            if ($repo->full() === $named) {
                return true;
            }
        }

        return false;
    }

    /**
     * A renamed or transferred repository's redirect to api.github.com/repositories/{id}…, or null.
     *
     * @param array{status: int, headers: array<string, string>, body: string} $response
     */
    private static function movedTo(array $response): ?string
    {
        $location = (string) ($response['headers']['location'] ?? '');

        return in_array($response['status'], [301, 302, 307, 308], true) && 1 === preg_match(self::MOVED_PATTERN, $location) ? $location : null;
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string}
     *
     * @throws GitHubError
     */
    private function apiGet(string $path): array
    {
        $response = $this->authenticatedGet(self::API_BASE . $path, null, self::apiTimeout());
        $moved = self::movedTo($response);
        if (null !== $moved) {
            $response = $this->authenticatedGet($moved, null, self::apiTimeout());
        }
        if (200 !== $response['status']) {
            $this->raiseFor($response);
        }

        return $response;
    }

    /**
     * A request that carries the token (none for anonymous calls): refused while GitHub's rate limit lasts.
     *
     * @return array{status: int, headers: array<string, string>, body: string}
     *
     * @throws GitHubError
     */
    private function authenticatedGet(string $url, ?string $saveTo, int $timeout): array
    {
        $token = $this->token();
        $headers = null === $token ? self::headers() : self::headers() + ['Authorization' => 'Bearer ' . $token];
        $response = $this->http->get($url, $headers, $timeout, $saveTo, self::limit($saveTo));
        self::announce($url, $response['status']);
        $this->remember($response);

        return self::sized($response, $saveTo);
    }

    /**
     * The token of this client (the item's own, else the shared one), or null for anonymous calls (no token is set at
     * all); refused while its stored rate limit lasts. An own token that is missing is never replaced by the shared
     * one, and a shared token that is set but unusable is never replaced by anonymous calls (spec D5, D15).
     *
     * @throws GitHubError
     */
    private function token(): ?string
    {
        if ($this->isAnonymous()) {
            if ($this->rateLimited()) {
                throw new GitHubError(GitHubErrorKind::RateLimited, 0);
            }

            return null;
        }
        $ref = $this->tokenRef;
        if (null !== $ref) {
            $token = $ref->value;
            if (null === $token || '' === $token) {
                throw new GitHubError(GitHubErrorKind::OwnTokenMissing, 0);
            }
        } else {
            $token = $this->secrets->token();
        }
        if (null === $token || '' === $token) {
            throw new GitHubError(GitHubErrorKind::NoToken, 0);
        }
        if ($this->rateLimited()) {
            throw new GitHubError(GitHubErrorKind::RateLimited, 0);
        }

        return $token;
    }

    /**
     * A request without the token (the codeload.github.com redirect target).
     *
     * @return array{status: int, headers: array<string, string>, body: string}
     *
     * @throws GitHubError
     */
    private function plainGet(string $url, ?string $saveTo, int $timeout): array
    {
        $response = $this->http->get($url, self::headers(), $timeout, $saveTo, self::limit($saveTo));
        self::announce($url, $response['status']);

        return self::sized($response, $saveTo);
    }

    /** Seconds an API call may take: 15, or 5 to 120 through the `pc_theme_release_github_api_timeout` filter. */
    private static function apiTimeout(): int
    {
        return Hooks::int(Hooks::GITHUB_API_TIMEOUT, self::API_TIMEOUT, 5, 120);
    }

    /** Seconds a package download may take: 300, or 30 to 3600 through `pc_theme_release_github_download_timeout`. */
    private static function downloadTimeout(): int
    {
        return Hooks::int(Hooks::GITHUB_DOWNLOAD_TIMEOUT, self::DOWNLOAD_TIMEOUT, 30, 3600);
    }

    /**
     * The `pc_theme_release_github_response` action: the URL without its query (codeload's redirect carries a
     * short-lived token there) and the status. The Authorization header never leaves this class.
     */
    private static function announce(string $url, int $status): void
    {
        $query = strpos($url, '?');
        Hooks::action(Hooks::GITHUB_RESPONSE, false === $query ? $url : substr($url, 0, $query), $status);
    }

    /** @return array<string, string> */
    private static function headers(): array
    {
        return ['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28'];
    }

    /** API answers are capped; a package zip streamed to a file has no size limit (a large theme must still install). */
    private static function limit(?string $saveTo): ?int
    {
        return null === $saveTo ? self::MAX_API_BYTES : null;
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $response
     * @return array{status: int, headers: array<string, string>, body: string}
     *
     * @throws GitHubError When the answer is larger than its limit.
     */
    private static function sized(array $response, ?string $saveTo): array
    {
        $limit = self::limit($saveTo);
        if (null !== $limit && self::received($response, $saveTo) > $limit) {
            throw new GitHubError(GitHubErrorKind::TooLarge, $response['status']);
        }

        return $response;
    }

    /**
     * The size of the answer: the announced length or what arrived, whichever is larger. The HTTP layer
     * stops reading one byte past the limit, so "more than the limit" is seen without reading it all.
     *
     * @param array{status: int, headers: array<string, string>, body: string} $response
     */
    private static function received(array $response, ?string $saveTo): int
    {
        $announced = (string) ($response['headers']['content-length'] ?? '');
        $size = ctype_digit($announced) ? (int) $announced : 0;
        if (null === $saveTo) {
            return max($size, strlen($response['body']));
        }
        clearstatcache(true, $saveTo);
        $written = is_file($saveTo) ? (int) filesize($saveTo) : 0;

        return max($size, $written);
    }

    private function rateLimited(): bool
    {
        return $this->stateInt(Keys::RATE_LIMITED_UNTIL) > $this->env->now();
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $response */
    private function remember(array $response): void
    {
        $expiry = self::tokenExpiry($response['headers']['github-authentication-token-expiration'] ?? null);
        if (null !== $expiry && $expiry !== $this->stateInt(Keys::TOKEN_EXPIRES_AT)) {
            $this->setStateInt(Keys::TOKEN_EXPIRES_AT, $expiry);
        }
        $until = $this->rateLimitedUntil($response);
        if (null !== $until) {
            $this->setStateInt(Keys::RATE_LIMITED_UNTIL, $until);
            Hooks::action(Hooks::GITHUB_RATE_LIMITED, $until, $this->isAnonymous());
        }
    }

    /** Unix time of the token's expiry from GitHub's header, or null when absent or unreadable (plan O1). */
    private static function tokenExpiry(?string $header): ?int
    {
        if (null === $header || '' === trim($header)) {
            return null;
        }
        try {
            return (new \DateTimeImmutable(trim($header), new \DateTimeZone('UTC')))->getTimestamp();
        } catch (\Exception) {
            return null;
        }
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $response */
    private function rateLimitedUntil(array $response): ?int
    {
        if (! self::isLimitStatus($response['status'])) {
            return null;
        }
        $headers = $response['headers'];
        $retryAfter = $headers['retry-after'] ?? null;
        if (null !== $retryAfter && ctype_digit($retryAfter)) {
            return $this->env->now() + (int) $retryAfter;
        }
        $reset = $headers['x-ratelimit-reset'] ?? null;
        if ('0' === ($headers['x-ratelimit-remaining'] ?? null) && null !== $reset && ctype_digit($reset)) {
            return (int) $reset;
        }
        if (429 === $response['status']) {
            return $this->env->now() + 60;
        }

        return null;
    }

    private static function isLimitStatus(int $status): bool
    {
        return in_array($status, [403, 429], true);
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $response
     *
     * @throws GitHubError
     */
    private function raiseFor(array $response): never
    {
        $status = $response['status'];
        $kind = match (true) {
            401 === $status => GitHubErrorKind::Unauthorized,
            404 === $status => GitHubErrorKind::NotFound,
            self::isLimitStatus($status) && $this->rateLimited() => GitHubErrorKind::RateLimited,
            403 === $status => GitHubErrorKind::Forbidden,
            $status >= 500 => GitHubErrorKind::Server,
            default => GitHubErrorKind::BadResponse,
        };
        throw new GitHubError($kind, $status);
    }

    /**
     * Rate limit and expiry of this client's token (plan R8): the shared token's in the 1.7.x STATE entries, an own
     * token's in TOKEN_STATE under its id.
     */
    private function stateInt(string $key): int
    {
        return TokenRef::readState($this->storage, $this->stateId(), $key);
    }

    /** One key changed on a fresh read of the state option, as Release\StateStore writes it (audit S10). */
    private function setStateInt(string $key, int $value): void
    {
        $id = $this->stateId();
        if (TokenRef::SHARED === $id) {
            $data = $this->storage->freshArray(Keys::STATE);
            $data[$key] = $value;
            $this->storage->set(Keys::STATE, $data, false);

            return;
        }
        $data = $this->storage->freshArray(Keys::TOKEN_STATE);
        $entry = is_array($data[$id] ?? null) ? $data[$id] : [];
        $entry[$key] = $value;
        $data[$id] = $entry;
        $this->storage->set(Keys::TOKEN_STATE, $data, false);
    }
}
