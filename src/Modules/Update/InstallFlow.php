<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Update;

use ProCoders\ThemeRelease\Core\GitHub\GitHubClient;
use ProCoders\ThemeRelease\Core\GitHub\GitHubError;
use ProCoders\ThemeRelease\Core\GitHub\RepoName;
use ProCoders\ThemeRelease\Core\Support\Hooks;
use ProCoders\ThemeRelease\Core\Support\ValidationError;
use ProCoders\ThemeRelease\Core\Support\PackageType;
use ProCoders\ThemeRelease\Domain\Package\BranchOverrides;
use ProCoders\ThemeRelease\Domain\Package\Plugins;
use ProCoders\ThemeRelease\Domain\Release\ChannelRelease;
use ProCoders\ThemeRelease\Domain\Release\Checker;
use ProCoders\ThemeRelease\Domain\Release\StatusLog;
use ProCoders\ThemeRelease\Domain\Package\InstallRecord;
use ProCoders\ThemeRelease\Domain\Package\Mapping;
use ProCoders\ThemeRelease\Domain\Release\SemVer;
use ProCoders\ThemeRelease\Domain\Release\UpdateTransient;
use ProCoders\ThemeRelease\Domain\Package\VersionRefusal;
use ProCoders\ThemeRelease\Domain\Status\Offers;
use ProCoders\ThemeRelease\Domain\Status\ItemStatus;
use ProCoders\ThemeRelease\Domain\Package\MappingRepository;

/**
 * The plugin screen's installs — a rollback to a chosen channel tag, or a switch to the newest channel
 * tag — through core's Theme_Upgrader::upgrade() (temp backup included). The Update module's one public
 * service. The commit step re-validates everything the confirmation showed (U4) and holds the plugin
 * lock (D3).
 */
final class InstallFlow
{
    /** @var array<string, mixed>|null the update entry core reads while commit() runs */
    private ?array $pendingEntry = null;

    /** The plugin update entry core's bulk upgrader reads while a plugin rollback or switch runs. */
    private ?\stdClass $pendingPlugin = null;

    public function __construct(
        private readonly MappingRepository $mappings,
        private readonly Offers $offers,
        private readonly Installer $installer,
        private readonly CoreUpgrader $core,
        private readonly Checker $checker,
        private readonly StatusLog $log,
        private readonly Plugins $plugins,
    ) {
    }

    /**
     * Installs a plugin from its repository (spec D6, C9): the newest channel tag, into a folder named after
     * the lower-cased repository, left inactive. The mapping (with its record) is created only after core's install
     * succeeded. Everything is checked before any download, inside the lock (so a double submit installs once).
     *
     * @return string The new plugin's basename.
     *
     * @throws ValidationError
     */
    public function installFromRepository(RepoName $repo, BranchOverrides $branches): string
    {
        self::requireFileMods();
        $folder = strtolower($repo->name);
        if (1 !== preg_match('/^[a-z0-9][a-z0-9._-]{0,99}$/', $folder) || str_contains($folder, '..')) {
            throw new ValidationError('invalid_repo');
        }
        if (! $this->core->acquireLock()) {
            throw new ValidationError('install_running');
        }
        // The new plugin's files are written in this request: a proxy's timeout must not stop it half way (core's hook
        // data of a fresh install names no item, so Installer::beforeInstall() does not see it).
        $this->core->keepRunning();
        try {
            if (null !== $this->mappings->findByRepo($repo)) {
                throw new ValidationError('repo_already_mapped');
            }
            if (is_dir(WP_PLUGIN_DIR . '/' . $folder) || [] !== $this->plugins->inFolder($folder)) {
                throw new ValidationError('plugin_folder_exists');
            }
            $provisional = new Mapping($folder . '/', $repo, $branches, null, false, $this->checker->idForNewMapping($repo), null, PackageType::Plugin);
            try {
                $resolved = $this->checker->resolveForInstall($provisional);
            } catch (GitHubError) {
                throw new ValidationError('check_failed');
            }
            $state = $resolved['state'];
            $target = $state?->offerable;
            if (null !== $resolved['refusal']) {
                throw new ValidationError('invalid_repo');
            }
            if (null === $state || null === $target) {
                // Tags exist, but none is a version tag (v1.0 has two numbers): say what a tag must look like (#2).
                throw new ValidationError(null !== $state && self::noVersionTag(array_keys($state->tagShas)) ? 'no_version_tags' : 'no_channel_tag');
            }
            $this->installer->expectFresh($provisional, $target->sha, $target->tag);
            $result = $this->core->installPlugin(GitHubClient::packageUrl($repo, $target->sha), sprintf(
                /* translators: 1: owner/repo, 2: tag */
                __('Installing plugin %1$s %2$s', 'pc-theme-release'),
                $repo->full(),
                $target->tag
            ));
            $installed = $this->installer->freshResult();
            if (true !== $result || null === $installed) {
                $this->log->add('install_failed', $repo->full(), $target->tag, 0, 'plugin');
                throw new ValidationError('install_failed');
            }
            wp_clean_plugins_cache(false);
            $repoId = $provisional->repoId;
            $this->mappings->addPlugin($installed['basename'], $repo->full(), $branches, static fn (): ?int => $repoId);
            $mismatch = ! SemVer::matchesTag($target->tag, $installed['version']);
            $this->mappings->recordInstall($installed['basename'], new InstallRecord($target->tag, $target->sha, $this->installer->now(), $mismatch), false);
            $this->log->add('installed', $repo->full(), $target->tag, 0, 'plugin');
            // Every installed mismatch is logged after the install event (spec C3), a fresh install too (e2e fixes #3).
            if ($mismatch) {
                $this->log->add('version_mismatch', $repo->full(), $target->tag, 0, VersionRefusal::detail(PackageType::Plugin, $installed['version']));
            }
            $mapping = $this->mappings->get($installed['basename']);
            if (null !== $mapping) {
                Hooks::action(Hooks::ITEM_ADDED, $mapping);
            }
            Hooks::action(Hooks::INSTALLED, $installed['basename'], PackageType::Plugin->value, $target->tag, $target->sha, Installer::modeName(InstallMode::Install), $repo->full());

            return $installed['basename'];
        } finally {
            $this->installer->clearFresh();
            $this->core->releaseLock();
        }
    }

    /**
     * Whether a repository has tags and none of them parses as a version (vX.Y.Z), whatever its channel.
     *
     * @param list<string|int> $tags
     */
    private static function noVersionTag(array $tags): bool
    {
        foreach ($tags as $tag) {
            if (null !== SemVer::parse((string) $tag)) {
                return false;
            }
        }

        return [] !== $tags;
    }

    /**
     * The rollback target as it stands now; used by the confirmation view and re-checked on commit.
     *
     * @throws ValidationError
     */
    public function target(string $stylesheet, string $tag): ChannelRelease
    {
        foreach ($this->available($stylesheet)->rollbackTargets as $release) {
            if ($release->tag === $tag) {
                return $release;
            }
        }
        throw new ValidationError('rollback_target_gone');
    }

    /**
     * The newest channel tag a theme with an out-of-channel installed tag moves to; used by the
     * "Switch to <channel>" confirmation and re-checked on commit.
     *
     * @throws ValidationError
     */
    public function switchTarget(string $stylesheet): ChannelRelease
    {
        $status = $this->available($stylesheet);
        if ($status->mapping->frozen) {
            throw new ValidationError('theme_frozen');
        }
        // The newest channel tag was refused by the strict version check: say so, not "no switch needed" (plan O4).
        if (null !== $status->refused) {
            throw new ValidationError('version_refused');
        }

        return $status->switchTarget ?? throw new ValidationError('switch_not_needed');
    }

    /**
     * Installs the rollback target the admin confirmed, and freezes the theme.
     *
     * @throws ValidationError When anything changed since the confirmation, or another run holds the lock.
     */
    public function commit(string $stylesheet, string $tag, string $expectedSha): bool|\WP_Error
    {
        self::requireFileMods();
        $target = $this->target($stylesheet, $tag);
        if ($target->sha !== $expectedSha) {
            throw new ValidationError('rollback_target_changed');
        }

        return $this->install($stylesheet, $target, InstallMode::Rollback);
    }

    /**
     * Installs the switch target the admin confirmed, without freezing. Only the newest channel tag
     * can be installed this way, so a crafted request never turns into an unfrozen rollback.
     *
     * @throws ValidationError When anything changed since the confirmation, or another run holds the lock.
     */
    public function commitSwitch(string $stylesheet, string $tag, string $expectedSha): bool|\WP_Error
    {
        self::requireFileMods();
        $target = $this->switchTarget($stylesheet);
        if ($target->tag !== $tag || $target->sha !== $expectedSha) {
            throw new ValidationError('switch_target_changed');
        }

        return $this->install($stylesheet, $target, InstallMode::Switch);
    }

    /**
     * The Update now dialog's run (owner, 2026-12-18): core's single upgrade of the item's current offer, quietly, under
     * the lock, with a progress record named $run. Everything is re-read here (the page may be stale): the mapping, the
     * offer (never a channel switch), file changes, a direct filesystem. The update goes on when the browser goes away.
     * The result is in the progress record and the item's row, never in a return value.
     *
     * @throws ValidationError When anything refuses before the run starts (nothing is written then).
     */
    public function updateNow(string $key, string $run): void
    {
        self::requireFileMods();
        $mapping = $this->mappings->get($key) ?? throw new ValidationError('mapping_gone');
        $status = $this->offers->evaluate($mapping);
        $offer = $status->offer;
        if (null === $offer || null !== $status->switchTarget || null === $status->channel) {
            throw new ValidationError('not_offered');
        }
        // FTP or SSH hosts ask for credentials, which a quiet run cannot (the row keeps core's page for them).
        if ('direct' !== get_filesystem_method()) {
            throw new ValidationError('needs_credentials');
        }
        if (! $this->installer->takeLock()) {
            throw new ValidationError('install_running');
        }
        try {
            $this->installer->beginProgress($key, $offer->tag, $offer->sha, $run);
            $this->core->keepRunning();
            $result = $this->core->updateQuietly($key, $mapping->type, function (string $line) use ($key): void {
                $this->installer->progressMessage($key, $line);
            });
            $this->installer->endProgress($key, $result instanceof \WP_Error ? $result->get_error_message() : '');
        } finally {
            $this->installer->releaseLock();
        }
    }

    /** Whether an update, rollback or switch holds a live upgrader lock now. */
    public function lockAlive(): bool
    {
        return $this->installer->lockAlive();
    }

    /** Filter `site_transient_update_themes`, only while commit() runs: points core at the target package. */
    public function injectPending(mixed $transient): mixed
    {
        if (null === $this->pendingEntry) {
            return $transient;
        }
        $transient = $transient instanceof \stdClass ? $transient : new \stdClass();
        $response = isset($transient->response) && is_array($transient->response) ? $transient->response : [];
        $response[$this->pendingEntry['theme']] = $this->pendingEntry;
        $transient->response = $response;

        return $transient;
    }

    /** "Check again" on an item's row: the verifier probes now and marks the row (R11); its verdict state. */
    public function checkAgain(string $key): string
    {
        return $this->installer->checkAgain($key);
    }

    /** Filter `site_transient_update_plugins`, only while a plugin rollback or switch runs: points core at the target. */
    public function injectPendingPlugin(mixed $transient): mixed
    {
        if (null === $this->pendingPlugin || ! is_string($this->pendingPlugin->plugin ?? null)) {
            return $transient;
        }
        $transient = $transient instanceof \stdClass ? $transient : new \stdClass();
        $response = isset($transient->response) && is_array($transient->response) ? $transient->response : [];
        $response[$this->pendingPlugin->plugin] = $this->pendingPlugin;
        $transient->response = $response;

        return $transient;
    }

    /**
     * The status of a managed theme that can be installed over.
     *
     * @throws ValidationError
     */
    private function available(string $stylesheet): ItemStatus
    {
        $status = $this->offers->evaluate($this->mappings->require($stylesheet));
        if ($status->unavailable()) {
            throw new ValidationError('theme_unavailable');
        }

        return $status;
    }

    /** @throws ValidationError */
    private static function requireFileMods(): void
    {
        if (! wp_is_file_mod_allowed('pc_theme_release_install')) {
            throw new ValidationError('file_mods_disallowed');
        }
    }

    /**
     * Runs $work under the install lock, so no update, rollback or switch runs meanwhile (a change to what they are
     * about, such as moving a theme's mapping to another folder).
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     * @throws ValidationError When another run holds the lock.
     */
    public function underLock(\Closure $work): mixed
    {
        if (! $this->core->acquireLock()) {
            throw new ValidationError('install_running');
        }
        try {
            return $work();
        } finally {
            $this->core->releaseLock();
        }
    }

    /** @throws ValidationError When another run holds the lock. */
    private function install(string $stylesheet, ChannelRelease $target, InstallMode $mode): bool|\WP_Error
    {
        if (! $this->core->acquireLock()) {
            throw new ValidationError('install_running');
        }
        $mapping = $this->mappings->get($stylesheet);
        try {
            $this->installer->expect($stylesheet, $target->sha, $mode, $target->tag);
            $type = $this->mappings->typeOf($stylesheet);
            $this->pendingEntry = null;
            $this->pendingPlugin = null;
            if (null !== $mapping && PackageType::Plugin === $type) {
                $this->pendingPlugin = UpdateTransient::pluginEntry($stylesheet, $target->versionLabel(), 'https://github.com/' . $mapping->repo->full(), GitHubClient::packageUrl($mapping->repo, $target->sha), true);
            } elseif (null !== $mapping) {
                $this->pendingEntry = UpdateTransient::entry($stylesheet, $target->versionLabel(), '', GitHubClient::packageUrl($mapping->repo, $target->sha), false);
            }
            add_filter('site_transient_update_themes', [$this, 'injectPending'], 99);
            add_filter('site_transient_update_plugins', [$this, 'injectPendingPlugin'], PHP_INT_MAX);

            return $this->core->upgrade($stylesheet, $type, self::title($mode, $target, $type));
        } finally {
            remove_filter('site_transient_update_plugins', [$this, 'injectPendingPlugin'], PHP_INT_MAX);
            $this->pendingPlugin = null;
            remove_filter('site_transient_update_themes', [$this, 'injectPending'], 99);
            $this->pendingEntry = null;
            $this->installer->clearExpected($stylesheet);
            $this->core->releaseLock();
        }
    }

    /** The upgrader screen's heading: what this install does. */
    private static function title(InstallMode $mode, ChannelRelease $target, PackageType $type): string
    {
        if (PackageType::Plugin === $type) {
            return InstallMode::Switch === $mode
                /* translators: %s: tag, e.g. v1.2.0 */
                ? sprintf(__('Switching plugin to %s', 'pc-theme-release'), $target->tag)
                : __('Rolling back plugin', 'pc-theme-release');
        }

        return match ($mode) {
            InstallMode::Switch => sprintf(
                /* translators: %s: tag, e.g. v1.2.0 */
                __('Switching theme to %s', 'pc-theme-release'),
                $target->tag
            ),
            default => __('Rolling back theme', 'pc-theme-release'),
        };
    }
}
