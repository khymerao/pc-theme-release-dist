<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Domain\Status;

use ProCoders\ThemeRelease\Core\Config\SiteContext;
use ProCoders\ThemeRelease\Core\GitHub\GitHubErrorKind;
use ProCoders\ThemeRelease\Core\Security\SecretKind;
use ProCoders\ThemeRelease\Core\Security\Secrets;
use ProCoders\ThemeRelease\Core\Security\SecretSource;
use ProCoders\ThemeRelease\Core\Security\SecretVault;
use ProCoders\ThemeRelease\Core\Security\TokenRef;
use ProCoders\ThemeRelease\Core\Support\Environment;
use ProCoders\ThemeRelease\Core\Support\Keys;
use ProCoders\ThemeRelease\Core\GitHub\RepoName;
use ProCoders\ThemeRelease\Domain\Package\Mapping;
use ProCoders\ThemeRelease\Domain\Release\DeliveryStatus;
use ProCoders\ThemeRelease\Domain\Release\StateStore;
use ProCoders\ThemeRelease\Domain\Release\Tokens;
use ProCoders\ThemeRelease\Domain\SelfUpdate\Lookup;

/**
 * The plugin's health in three groups — configuration, the scheduled check, the repositories — shared by
 * the plugin screen, the admin notices and Site Health.
 */
final class Health
{
    /** Warn about the token's expiry when this many seconds or fewer are left (≤ 14 days, spec call 7). */
    public const int TOKEN_WARN_SECONDS = 14 * 86400;
    public const int CRON_STALE_AFTER = 86400;
    public const int CRON_OVERDUE_GRACE = 600;
    /** Repository errors that clear by themselves (builder's call): only recommended, not critical. */
    private const array TRANSIENT_ERRORS = [GitHubErrorKind::RateLimited, GitHubErrorKind::Server, GitHubErrorKind::Transport];
    /** Cron findings after which the plugin screen shows the server-cron hint. */
    public const string GROUP_RECEIVED = 'received';
    public const string GROUP_NOT_SET_UP = 'not_set_up';
    public const string GROUP_NOT_CHECKED = 'not_checked';
    /** The delivery groups, worst first (dashboard redesign, res. 6). */
    public const array DELIVERY_GROUPS = [DeliveryStatus::FAILING, DeliveryStatus::MISCONFIGURED, DeliveryStatus::NO_DELIVERIES, DeliveryStatus::NO_HOOK, self::GROUP_NOT_SET_UP, self::GROUP_NOT_CHECKED, self::GROUP_RECEIVED];

    private const array CRON_HINT_CODES = ['cron_disabled', 'cron_stale', 'cron_missing'];

    public function __construct(
        private readonly SiteContext $site,
        private readonly Secrets $secrets,
        private readonly SecretVault $vault,
        private readonly StateStore $state,
        private readonly Environment $env,
        private readonly Offers $offers,
        private readonly Lookup $pluginUpdates,
        private readonly Tokens $tokens,
    ) {
    }

    /**
     * Every item's own token (spec C5, A32): present and decryptable here, its expiry and rate limit, and whether the
     * item's last check reached its repository. The shared token is covered by config().
     *
     * @return list<HealthItem>
     */
    public function itemTokens(): array
    {
        $items = [];
        foreach ($this->offers->all() as $key => $status) {
            $key = (string) $key;
            if (! $this->tokens->usesOwn($key)) {
                continue;
            }
            if (SecretSource::Database !== $this->tokens->ownState($status->mapping)) {
                $items[] = new HealthItem(HealthItem::CRITICAL, 'item_token_missing', sprintf(
                    /* translators: %s: theme stylesheet or plugin basename */
                    __('%s: its own token is missing or cannot be decrypted here (another site address, or the salts changed). Enter it again; the shared token is never used for it.', 'pc-theme-release'),
                    $key
                ));
                continue;
            }
            $tokenId = $this->tokens->ref($status->mapping)->id;
            $times = ['expires_at' => $this->state->tokenInt($tokenId, Keys::TOKEN_EXPIRES_AT), 'rate_limited_until' => $this->state->tokenInt($tokenId, Keys::RATE_LIMITED_UNTIL)];
            $now = $this->env->now();
            if ($times['rate_limited_until'] > $now) {
                /* translators: 1: item, 2: time */
                $items[] = new HealthItem(HealthItem::RECOMMENDED, 'item_token_rate_limited', sprintf(__('%1$s: its own token hit the GitHub rate limit; next request after %2$s.', 'pc-theme-release'), $key, Environment::date('H:i', $times['rate_limited_until'])));
            }
            if ($times['expires_at'] > 0 && $times['expires_at'] - $now < 7 * 86400) {
                /* translators: 1: item, 2: date */
                $items[] = new HealthItem(HealthItem::RECOMMENDED, 'item_token_expiring', sprintf(__('%1$s: its own token expires on %2$s. Replace it.', 'pc-theme-release'), $key, Environment::date('Y-m-d H:i', $times['expires_at'])));
            }
            $problem = $status->problem();
            $items[] = null === $problem
                /* translators: %s: item */
                ? new HealthItem(HealthItem::GOOD, 'item_token_ok', sprintf(__('%s: its own token is set and reaches the repository.', 'pc-theme-release'), $key))
                : new HealthItem(HealthItem::CRITICAL, 'item_token_access', $key . ': ' . $problem);
        }

        return $items;
    }

    /** @return list<HealthItem> Channel, token, webhook secret, salts and GitHub rate limit. */
    public function config(): array
    {
        $items = $this->channelItems();
        $items[] = $this->tokenItem();
        if ($this->secrets->tokenIsLegacyFormat()) {
            $items[] = new HealthItem(HealthItem::RECOMMENDED, 'token_not_fine_grained', __('The GitHub token is not a fine-grained personal access token (github_pat_…). It keeps working, but replace it with a fine-grained token that can read only the theme repositories.', 'pc-theme-release'));
        }
        // The expiry belongs to the stored token: without a token (deleted, or dropped by the host confirm) only
        // "No GitHub token is set: …" is said (e2e fixes #7).
        $expires = null === $this->secrets->token() ? 0 : $this->state->int(Keys::TOKEN_EXPIRES_AT);
        if ($expires > 0 && $expires - $this->env->now() <= self::TOKEN_WARN_SECONDS) {
            /* translators: %s: expiry date. */
            $items[] = new HealthItem(HealthItem::RECOMMENDED, 'token_expiring', sprintf(__('The GitHub token expires on %s. Create a new one and replace it.', 'pc-theme-release'), Environment::date('Y-m-d H:i', $expires)));
        }
        $secret = $this->secrets->source(SecretKind::WebhookSecret);
        if (SecretSource::InvalidConstant === $secret) {
            $items[] = new HealthItem(HealthItem::CRITICAL, 'webhook_secret_constant_invalid', __('PC_THEME_RELEASE_WEBHOOK_SECRET in wp-config.php is too short (minimum 16 characters), contains control characters or is the documentation example. Webhook deliveries are refused; generate one with: openssl rand -hex 32', 'pc-theme-release'));
        } elseif (! $this->webhookUsable()) {
            $items[] = new HealthItem(HealthItem::RECOMMENDED, 'webhook_secret_missing', __('No webhook secret is set: updates are found only by the 12-hour check and Check now. Set one up per theme or plugin: Webhook setup… on its row of the Themes & Plugins tab.', 'pc-theme-release'));
        }
        if (! $this->vault->saltsAreStrong()) {
            $items[] = new HealthItem(HealthItem::RECOMMENDED, 'weak_salts', __('AUTH_KEY / SECURE_AUTH_KEY in wp-config.php are missing or weak, so secrets cannot be stored encrypted. Use the wp-config constants.', 'pc-theme-release'));
        }
        // The shared token's limit, or the anonymous one (no token: 60 requests an hour per server address).
        $limited = max($this->state->int(Keys::RATE_LIMITED_UNTIL), $this->state->tokenInt(TokenRef::ANONYMOUS, Keys::RATE_LIMITED_UNTIL));
        if ($limited > $this->env->now()) {
            /* translators: %s: time. */
            $items[] = new HealthItem(HealthItem::RECOMMENDED, 'rate_limited', sprintf(__('GitHub rate limit reached; next request after %s.', 'pc-theme-release'), Environment::date('H:i', $limited)));
        }

        return $items;
    }

    /** @return list<HealthItem> Is WP-Cron there and running? (spec Goal 7). Loopback reachability is core's own test. */
    public function cron(): array
    {
        $now = $this->env->now();
        $items = [];
        if ($this->env->isTrue('DISABLE_WP_CRON')) {
            $items[] = new HealthItem(HealthItem::RECOMMENDED, 'cron_disabled', __('DISABLE_WP_CRON is set: WP-Cron runs only if a server cron calls wp-cron.php.', 'pc-theme-release'));
        }
        if ($this->env->isTrue('ALTERNATE_WP_CRON')) {
            $items[] = new HealthItem(HealthItem::RECOMMENDED, 'cron_alternate', __('ALTERNATE_WP_CRON is set: cron runs through redirects and may be unreliable.', 'pc-theme-release'));
        }
        if (false === wp_next_scheduled(Keys::CRON_HOOK)) {
            $items[] = new HealthItem(HealthItem::CRITICAL, 'cron_missing', __('The 12-hour check is not scheduled. The plugin schedules it again the next time an administrator opens the dashboard; if this message stays, something on this site removes WP-Cron events.', 'pc-theme-release'));
        }
        $last = $this->state->int(Keys::LAST_CRON_AT);
        if ($last > 0 && $now - $last > self::CRON_STALE_AFTER) {
            $items[] = new HealthItem(HealthItem::RECOMMENDED, 'cron_stale', __('The scheduled check has not run for more than 24 hours. WP-Cron may be broken; webhook and Check now still work.', 'pc-theme-release'));
        }
        $overdue = self::overdueCronEvents($now);
        if ($overdue > 0) {
            /* translators: %d: number of overdue cron events. */
            $items[] = new HealthItem(HealthItem::RECOMMENDED, 'cron_overdue', sprintf(__('%d cron events are overdue by more than 10 minutes.', 'pc-theme-release'), $overdue));
        }
        if ([] === $items) {
            $items[] = new HealthItem(HealthItem::GOOD, 'cron_ok', __('WP-Cron is scheduled and running.', 'pc-theme-release'));
        }

        return $items;
    }

    /**
     * Spec D21: with an FTP or SSH filesystem no backup is taken before an update, so there is no automatic rollback.
     * Said once while anything is managed; nothing when WordPress writes files directly.
     *
     * @return list<HealthItem>
     */
    public function autoRollback(): array
    {
        if ([] === $this->offers->all()) {
            return [];
        }
        // Core loads get_filesystem_method() on admin screens only; cron and the front end load it here.
        if (! function_exists('get_filesystem_method')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        if ('direct' === get_filesystem_method()) {
            return [];
        }

        return [new HealthItem(HealthItem::RECOMMENDED, 'auto_rollback_off', __('Automatic rollback is off: WordPress writes files over FTP or SSH on this site, so no backup is taken before a theme or plugin update. The check after an update still runs; a fatal error is shown on the item\'s row, and you roll it back by hand.', 'pc-theme-release'))];
    }

    /** @return list<HealthItem> The last check of every mapped repository (same text as the Status column). */
    public function repos(): array
    {
        $items = [];
        foreach ($this->offers->all() as $status) {
            $outOfChannel = $status->outOfChannelText();
            $noTag = $status->noChannelTagText();
            if (null !== $outOfChannel && null !== $noTag) {
                // The row shows it as its own line (review 3 #8); here it completes the sentence, as before.
                $outOfChannel .= ' ' . $noTag;
            }
            if (null !== $outOfChannel) {
                // Not an error: the admin has an action to take (install the channel tag, or unfreeze first).
                $items[] = new HealthItem(HealthItem::RECOMMENDED, 'repo_other_channel', $status->mapping->key . ': ' . $outOfChannel);
            }
            $unresolved = $status->unresolved();
            if (null !== $unresolved) {
                $items[] = new HealthItem(HealthItem::RECOMMENDED, 'repo_unresolved', $status->mapping->key . ': ' . $unresolved);
            }
            $problem = $status->problem();
            if (null !== $problem) {
                $items[] = new HealthItem(self::repoErrorStatus($status->state->error), 'repo_error', $status->mapping->key . ': ' . $problem);
            }
        }
        $items = array_merge($items, $this->itemTokens(), $this->autoRollback());
        if ([] === $items) {
            $items[] = new HealthItem(HealthItem::GOOD, 'repos_ok', __('The last GitHub check of every managed theme succeeded (or none was checked yet).', 'pc-theme-release'));
        }

        return $items;
    }

    /**
     * @return list<HealthItem> What the last check read about the webhook deliveries to this site, one item per
     *         repository that has a result, as shown now (spec calls 2, 12, 13). Nothing without a webhook secret.
     */
    public function webhook(): array
    {
        $items = [];
        foreach ($this->deliveries() as [$repo, $status]) {
            $items[] = new HealthItem(self::deliveryLevel($status), 'webhook_' . $status->outcome, $this->deliveryLabel($repo, $status));
        }

        return $items;
    }

    /**
     * The "Plugin update check" row of the Health & log tab (spec C9): the last lookup of the plugin's own latest
     * version, as stored; Good after a success (or before any check), Recommended after a failure or when a
     * PCTR_SELF_UPDATE_* constant is invalid (the default is used then).
     */
    public function pluginUpdate(): HealthItem
    {
        $source = $this->pluginUpdates->source();
        $state = $this->pluginUpdates->state();
        $where = $source->repo->full() . ' (' . $source->branch . ')';
        if ('' !== $state['error']) {
            $known = '' !== $state['version']
                /* translators: %s: version. */
                ? sprintf(__('Version %s, found earlier, is still offered.', 'pc-theme-release'), $state['version'])
                : __('No update can be offered until a check succeeds.', 'pc-theme-release');
            /* translators: 1: repository (branch), 2: reason, 3: date and time, 4: what is still offered. */
            $item = new HealthItem(HealthItem::RECOMMENDED, 'plugin_update_failed', sprintf(__('Plugin update check: reading %1$s failed (%2$s) at %3$s. %4$s', 'pc-theme-release'), $where, self::pluginUpdateReason($state['error'], $state['status']), Environment::date('Y-m-d H:i', $state['failed_at']), $known));
        } elseif ($state['checked_at'] > 0) {
            /* translators: 1: version, 2: repository (branch), 3: date and time. */
            $item = new HealthItem(HealthItem::GOOD, 'plugin_update_ok', sprintf(__('Plugin update check: the latest version is %1$s on %2$s. Checked: %3$s.', 'pc-theme-release'), $state['version'], $where, Environment::date('Y-m-d H:i', $state['checked_at'])));
        } else {
            /* translators: %s: repository (branch). */
            $item = new HealthItem(HealthItem::GOOD, 'plugin_update_not_checked', sprintf(__('Plugin update check: not run yet. WordPress checks %s for a new plugin version by itself (Dashboard → Updates).', 'pc-theme-release'), $where));
        }
        if ([] === $source->invalid) {
            return $item;
        }
        /* translators: 1: constant names, 2: the check's own text. */
        $label = sprintf(__('%1$s in wp-config.php is not valid and is ignored; the default is used. %2$s', 'pc-theme-release'), implode(', ', $source->invalid), $item->label);

        return new HealthItem(HealthItem::RECOMMENDED, 'plugin_update_source_invalid', $label);
    }

    private static function pluginUpdateReason(string $error, int $status): string
    {
        return match ($error) {
            'transport' => __('no answer from GitHub', 'pc-theme-release'),
            'not_found' => __('HTTP 404: the repository or branch does not exist or is private', 'pc-theme-release'),
            /* translators: %d: HTTP status. */
            'rate_limited' => sprintf(__('HTTP %d: GitHub limits requests from this server; it is tried again later', 'pc-theme-release'), $status),
            'too_large' => __('the answer is too large', 'pc-theme-release'),
            'invalid' => __('pc-theme-release.php there has no valid Version, Requires PHP or Requires at least header', 'pc-theme-release'),
            'prerelease' => __('the branch holds a pre-release version, which is never offered', 'pc-theme-release'),
            /* translators: %d: HTTP status. */
            default => sprintf(__('HTTP %d', 'pc-theme-release'), $status),
        };
    }

    /**
     * @return list<array{label: string, link: string}> Every repository whose deliveries fail now (the red notice):
     *         its text and the settings page of its webhook on GitHub, built from the repository and the hook id.
     */
    public function deliveryAlerts(): array
    {
        $alerts = [];
        foreach ($this->deliveries() as [$repo, $status]) {
            if ($status->isAlert()) {
                $alerts[] = ['label' => $this->deliveryLabel($repo, $status), 'link' => self::hooksPage($repo, $status->hookId)];
            }
        }

        return $alerts;
    }

    /**
     * The repository webhook settings page on GitHub, or one hook settings page when $hookId > 0; built from the
     * mapped name and an integer id only, never from an API URL.
     */
    public static function hooksPage(RepoName $repo, int $hookId = 0): string
    {
        return 'https://github.com/' . rawurlencode($repo->owner) . '/' . rawurlencode($repo->name) . '/settings/hooks' . ($hookId > 0 ? '/' . $hookId : '');
    }

    /** A secret that verifies deliveries exists: the constant or the shared one, or a managed theme's own (A29). */
    private function webhookUsable(): bool
    {
        if (null !== $this->secrets->webhookSecret()) {
            return true;
        }
        foreach ($this->offers->all() as $status) {
            if ($this->site->webhookInUseFor($status->mapping->key, $status->mapping->repo->full())) {
                return true;
            }
        }

        return false;
    }

    /**
     * The Webhook delivery box of the plugin screen (dashboard redesign, res. 6): every managed item in one group, by
     * itemDelivery() (no new read). lastReceived is the latest receive time among the items it counts as received.
     *
     * @return array{groups: array<string, int>, withSecret: int, total: int, lastReceived: int} groups in DELIVERY_GROUPS
     *         order, non-zero only
     */
    public function deliveryGroups(): array
    {
        $counts = [];
        $withSecret = 0;
        $total = 0;
        $lastReceived = 0;
        foreach ($this->offers->all() as $status) {
            ++$total;
            [$group, $receivedAt] = $this->itemDelivery($status->mapping);
            if (self::GROUP_NOT_SET_UP !== $group) {
                ++$withSecret;
            }
            $lastReceived = max($lastReceived, $receivedAt);
            $counts[$group] = ($counts[$group] ?? 0) + 1;
        }
        $groups = [];
        foreach (self::DELIVERY_GROUPS as $group) {
            if (isset($counts[$group])) {
                $groups[$group] = $counts[$group];
            }
        }

        return ['groups' => $groups, 'withSecret' => $withSecret, 'total' => $total, 'lastReceived' => $lastReceived];
    }

    /**
     * One item's delivery group and the time of the last valid signed delivery this site received for its repository
     * (e2e notes N2; one rule for the summary card and the Webhook setup panel). Precedence:
     * - no secret for the item: not set up, whatever arrived;
     * - GitHub's list readable and saying failing, misconfigured or no webhook: that group (a failure is cleared only by
     *   a delivery received after it, DeliveryStatus::effective());
     * - GitHub's list unreadable (no permission), stale, never read, or listing nothing: a received delivery makes it
     *   received; without one it stays not checked or no deliveries yet.
     * The time is 0 unless the group is received and the site recorded a delivery (StateStore::received(), written only
     * after the signature is verified and the delivery is new; pings count).
     *
     * @return array{0: string, 1: int} group, receive time
     */
    public function itemDelivery(Mapping $mapping): array
    {
        $repo = $mapping->repo;
        if (! $this->site->webhookInUseFor($mapping->key, $repo->full())) {
            return [self::GROUP_NOT_SET_UP, 0];
        }
        $received = $this->state->received($repo);
        $stored = $this->state->delivery($repo);
        $group = null === $stored ? self::GROUP_NOT_CHECKED : self::deliveryGroup($stored->effective($received, $this->env->now())->outcome);
        if (0 === $received) {
            return [$group, 0];
        }
        if (in_array($group, [self::GROUP_NOT_CHECKED, DeliveryStatus::NO_DELIVERIES, self::GROUP_RECEIVED], true)) {
            return [self::GROUP_RECEIVED, $received];
        }

        return [$group, 0];
    }

    /**
     * Runs $change, a write of a webhook secret, then forgets the receive time of every repository whose verifying
     * secret it changed (e2e notes review F1): the item's own secret generated, replaced or deleted, or the shared one
     * set, generated or deleted while the item relies on it. Only a delivery signed with the current secret then counts
     * as evidence in itemDelivery(). Items whose verifying secret is unchanged keep theirs.
     *
     * @template T
     * @param array<array-key, Mapping> $mappings
     * @param \Closure(): T              $change
     * @return T
     */
    public static function rekey(Secrets $secrets, StateStore $state, array $mappings, \Closure $change): mixed
    {
        $before = self::signers($secrets, $mappings);
        try {
            return $change();
        } finally {
            foreach (self::signers($secrets, $mappings) as $repo => $signer) {
                $name = RepoName::fromString((string) $repo);
                if ($signer !== ($before[$repo] ?? '') && 0 < $state->received($name)) {
                    $state->setReceived($name, 0);
                }
            }
        }
    }

    /**
     * The same for the plugin screen's own secret writes (the shared secret generated there), over every managed item.
     *
     * @template T
     * @param \Closure(): T $change
     * @return T
     */
    public function rekeyed(\Closure $change): mixed
    {
        return self::rekey($this->secrets, $this->state, array_map(static fn (ItemStatus $status): Mapping => $status->mapping, $this->offers->all()), $change);
    }

    /**
     * @param array<array-key, Mapping> $mappings
     * @return array<string, string> repository => digest of the secret that verifies its deliveries ('' when none)
     */
    private static function signers(Secrets $secrets, array $mappings): array
    {
        $signers = [];
        foreach ($mappings as $mapping) {
            $secret = $secrets->webhookSecretFor($mapping->key, $mapping->repo->full());
            $signers[$mapping->repo->full()] = null === $secret ? '' : hash('sha256', $secret);
        }

        return $signers;
    }

    /**
     * The headline of the Webhook delivery box: the first group present in DELIVERY_GROUPS order, except that "not set
     * up" is skipped while at least one item is received (e2e notes N2: one item demonstrably works).
     *
     * @param array<string, int> $groups As deliveryGroups() returns them.
     */
    public static function headline(array $groups): string
    {
        foreach (self::DELIVERY_GROUPS as $group) {
            if (! isset($groups[$group])) {
                continue;
            }
            if (self::GROUP_NOT_SET_UP === $group && isset($groups[self::GROUP_RECEIVED])) {
                continue;
            }

            return $group;
        }

        return '';
    }

    /** When the last check of all repositories ran (0: never). */
    public function lastCheckAt(): int
    {
        return $this->state->int(Keys::LAST_CHECK_AT);
    }

    /** The delivery group of an outcome: no permission and an old result say nothing now, so they are "not checked". */
    private static function deliveryGroup(string $outcome): string
    {
        return match ($outcome) {
            DeliveryStatus::OK => self::GROUP_RECEIVED,
            DeliveryStatus::FAILING => DeliveryStatus::FAILING,
            DeliveryStatus::MISCONFIGURED => DeliveryStatus::MISCONFIGURED,
            DeliveryStatus::NO_DELIVERIES => DeliveryStatus::NO_DELIVERIES,
            DeliveryStatus::NO_HOOK => DeliveryStatus::NO_HOOK,
            default => self::GROUP_NOT_CHECKED,
        };
    }

    /** @return list<array{0: RepoName, 1: DeliveryStatus}> Effective results of the mapped repositories. */
    private function deliveries(): array
    {
        $now = $this->env->now();
        $results = [];
        foreach ($this->offers->all() as $status) {
            $repo = $status->mapping->repo;
            // Only a theme with a secret (own, global or constant) means to receive deliveries (spec call 7).
            if (! $this->site->webhookInUseFor($status->mapping->key, $repo->full())) {
                continue;
            }
            $stored = $this->state->delivery($repo);
            if (null !== $stored) {
                $results[] = [$repo, $stored->effective($this->state->received($repo), $now)];
            }
        }

        return $results;
    }

    private static function deliveryLevel(DeliveryStatus $status): string
    {
        return match ($status->outcome) {
            DeliveryStatus::FAILING, DeliveryStatus::MISCONFIGURED => HealthItem::CRITICAL,
            DeliveryStatus::NO_HOOK, DeliveryStatus::NO_PERMISSION, DeliveryStatus::UNKNOWN => HealthItem::RECOMMENDED,
            default => HealthItem::GOOD,
        };
    }

    private function deliveryLabel(RepoName $repo, DeliveryStatus $status): string
    {
        $name = $repo->full();
        if ('' !== $status->viaHost) {
            /* translators: 1: owner/repo, 2: host name of the webhook URL. */
            $name = sprintf(__('%1$s (webhook for %2$s)', 'pc-theme-release'), $name, $status->viaHost);
        }
        $text = match ($status->outcome) {
            /* translators: 1: owner/repo, 2: what GitHub reported. */
            DeliveryStatus::FAILING => sprintf(__('%1$s: GitHub could not deliver the webhook to this site: %2$s.', 'pc-theme-release'), $name, self::failure($status)),
            /* translators: 1: owner/repo, 2: what is wrong. */
            DeliveryStatus::MISCONFIGURED => sprintf(__('%1$s: the webhook on GitHub is misconfigured: %2$s.', 'pc-theme-release'), $name, self::misconfiguration($status)),
            /* translators: 1: owner/repo, 2: the webhook URL of this site. */
            DeliveryStatus::NO_HOOK => sprintf(__('%1$s: no webhook on GitHub points at this site (%2$s). Updates arrive only with the 12-hour check and Check now.', 'pc-theme-release'), $name, rest_url(Keys::REST_NAMESPACE . '/webhook')),
            /* translators: %s: owner/repo. */
            DeliveryStatus::NO_PERMISSION => sprintf(__('%s: the token cannot read the webhooks of this repository, so failed deliveries are not shown. Give the token Webhooks: Read-only; the token owner needs admin access to the repository.', 'pc-theme-release'), $name),
            /* translators: 1: owner/repo, 2: date and time. */
            DeliveryStatus::UNKNOWN => sprintf(__('%1$s: webhook delivery status unknown: last read from GitHub on %2$s, more than 48 hours ago.', 'pc-theme-release'), $name, Environment::date('Y-m-d H:i', $status->checkedAt)),
            /* translators: %s: owner/repo. */
            DeliveryStatus::NO_DELIVERIES => sprintf(__('%s: GitHub lists no webhook delivery to this site in the last 3 days.', 'pc-theme-release'), $name),
            /* translators: 1: owner/repo, 2: date and time. */
            default => sprintf(__('%1$s: the last webhook delivery to this site succeeded (%2$s).', 'pc-theme-release'), $name, Environment::date('Y-m-d H:i', $status->lastDeliveryAt)),
        };
        if (DeliveryStatus::UNKNOWN === $status->outcome) {
            return $text;
        }
        if (! $status->isAlert()) {
            /* translators: 1: the finding, 2: date and time. */
            return sprintf(__('%1$s Checked: %2$s.', 'pc-theme-release'), $text, Environment::date('Y-m-d H:i', $status->checkedAt));
        }
        $lastOk = $status->lastOkAt > 0 ? Environment::date('Y-m-d H:i', $status->lastOkAt) : __('none among the last 10 deliveries', 'pc-theme-release');

        /* translators: 1: the finding, 2: date and time or "none", 3: date and time. */
        return sprintf(__('%1$s Last successful delivery: %2$s. Checked: %3$s.', 'pc-theme-release'), $text, $lastOk, Environment::date('Y-m-d H:i', $status->checkedAt));
    }

    /** GitHub own words for the failed delivery, with its HTTP status code. */
    private static function failure(DeliveryStatus $status): string
    {
        if (in_array(DeliveryStatus::INACTIVE, $status->problems, true)) {
            return __('the webhook is disabled (inactive) on GitHub', 'pc-theme-release');
        }
        /* translators: %d: HTTP status code. */
        $code = $status->statusCode > 0 ? sprintf(__('HTTP %d', 'pc-theme-release'), $status->statusCode) : __('no HTTP response', 'pc-theme-release');

        return '' === $status->reason ? $code : $status->reason . ' (' . $code . ')';
    }

    private static function misconfiguration(DeliveryStatus $status): string
    {
        $parts = [];
        if (in_array(DeliveryStatus::NO_TAG_EVENTS, $status->problems, true)) {
            $parts[] = __('it sends neither "Branch or tag creation" nor "Pushes" events', 'pc-theme-release');
        }
        if (in_array(DeliveryStatus::NOT_JSON, $status->problems, true)) {
            $parts[] = __('its content type is not application/json', 'pc-theme-release');
        }

        return implode('; ', $parts);
    }

    /** @param list<HealthItem> $items The plugin screen shows the server-cron hint after these findings. */
    public static function needsServerCronHint(array $items): bool
    {
        foreach ($items as $item) {
            if ($item->isProblem() && in_array($item->code, self::CRON_HINT_CODES, true)) {
                return true;
            }
        }

        return false;
    }

    public static function serverCronHint(): string
    {
        /* translators: %s: the site's wp-cron.php URL. */
        return sprintf(__('Server cron (every 15 minutes): wget -q -O - "%s" >/dev/null 2>&1 — or with WP-CLI: wp cron event run --due-now', 'pc-theme-release'), esc_url_raw(site_url('wp-cron.php')) . '?doing_wp_cron');
    }

    /** @return list<HealthItem> */
    private function channelItems(): array
    {
        $items = [];
        if ($this->site->settings()->invalidChannelConstant) {
            $items[] = new HealthItem(HealthItem::CRITICAL, 'channel_constant_invalid', __('PC_THEME_RELEASE_CHANNEL must be "staging" or "production".', 'pc-theme-release'));
        }
        if ($this->site->hostChanged()) {
            $items[] = new HealthItem(HealthItem::CRITICAL, 'host_changed', __('The site address changed since the channel was saved. Confirm the channel for this site.', 'pc-theme-release'));
        } elseif (null === $this->site->channel()) {
            $items[] = new HealthItem(HealthItem::CRITICAL, 'channel_missing', __('Choose the channel of this site. Nothing is checked until then.', 'pc-theme-release'));
        }

        return $items;
    }

    private function tokenItem(): HealthItem
    {
        return match ($this->secrets->source(SecretKind::Token)) {
            SecretSource::None => new HealthItem(HealthItem::GOOD, 'token_none', __('No GitHub token is set: only public repositories are read, at most 60 GitHub requests an hour from this server. Set a token for private repositories.', 'pc-theme-release')),
            SecretSource::InvalidConstant => new HealthItem(HealthItem::CRITICAL, 'token_constant_invalid', __('PC_THEME_RELEASE_GITHUB_TOKEN in wp-config.php is not a valid token (20–255 letters, digits, "_"). Nothing is checked until it is fixed.', 'pc-theme-release')),
            SecretSource::Undecryptable => new HealthItem(HealthItem::CRITICAL, 'token_undecryptable', __('The stored GitHub token cannot be decrypted (the salts in wp-config.php changed). Enter it again.', 'pc-theme-release')),
            default => new HealthItem(HealthItem::GOOD, 'token_ok', __('A GitHub token is set.', 'pc-theme-release')),
        };
    }

    /** An unconfirmed branch (no error code) clears at the next check, like the transient errors. */
    private static function repoErrorStatus(?string $code): string
    {
        $transient = null === $code || in_array(GitHubErrorKind::tryFrom($code), self::TRANSIENT_ERRORS, true);

        return $transient ? HealthItem::RECOMMENDED : HealthItem::CRITICAL;
    }

    /** Events of any plugin whose time passed more than CRON_OVERDUE_GRACE seconds ago. */
    private static function overdueCronEvents(int $now): int
    {
        $count = 0;
        foreach (_get_cron_array() as $timestamp => $hooks) {
            if ((int) $timestamp < $now - self::CRON_OVERDUE_GRACE) {
                $count += count($hooks);
            }
        }

        return $count;
    }
}
