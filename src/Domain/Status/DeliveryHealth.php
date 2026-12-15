<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Domain\Status;

use ProCoders\ThemeRelease\Core\Config\SiteContext;
use ProCoders\ThemeRelease\Core\GitHub\RepoName;
use ProCoders\ThemeRelease\Core\Security\Secrets;
use ProCoders\ThemeRelease\Core\Support\Environment;
use ProCoders\ThemeRelease\Core\Support\Keys;
use ProCoders\ThemeRelease\Domain\Package\Mapping;
use ProCoders\ThemeRelease\Domain\Release\DeliveryStatus;
use ProCoders\ThemeRelease\Domain\Release\StateStore;

/**
 * The webhook deliveries to this site: what GitHub's delivery log said per repository (Site Health items, the red
 * notice), each item's delivery group for the Webhook delivery box and the Webhook setup panel, and forgetting the
 * receive times a secret change makes stale. Built by Health.
 */
final class DeliveryHealth
{
    public const string GROUP_RECEIVED = 'received';
    public const string GROUP_NOT_SET_UP = 'not_set_up';
    public const string GROUP_NOT_CHECKED = 'not_checked';
    /** The delivery groups, worst first (dashboard redesign, res. 6). */
    public const array DELIVERY_GROUPS = [DeliveryStatus::FAILING, DeliveryStatus::MISCONFIGURED, DeliveryStatus::NO_DELIVERIES, DeliveryStatus::NO_HOOK, self::GROUP_NOT_SET_UP, self::GROUP_NOT_CHECKED, self::GROUP_RECEIVED];

    public function __construct(
        private readonly SiteContext $site,
        private readonly Secrets $secrets,
        private readonly StateStore $state,
        private readonly Environment $env,
        private readonly Offers $offers,
    ) {
    }

    /**
     * @return list<HealthItem> What the last check read about the webhook deliveries to this site, one item per
     *         repository that has a result, as shown now (spec calls 2, 12, 13). Nothing without a webhook secret.
     */
    public function items(): array
    {
        $items = [];
        foreach ($this->deliveries() as [$repo, $status]) {
            $items[] = new HealthItem(self::deliveryLevel($status), 'webhook_' . $status->outcome, $this->deliveryLabel($repo, $status));
        }

        return $items;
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
}
