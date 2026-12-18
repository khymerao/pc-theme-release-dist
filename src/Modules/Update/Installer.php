<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Update;

use ProCoders\ThemeRelease\Core\Config\SiteContext;
use ProCoders\ThemeRelease\Core\GitHub\GitHubClient;
use ProCoders\ThemeRelease\Core\GitHub\GitHubError;
use ProCoders\ThemeRelease\Core\GitHub\GitHubErrorKind;
use ProCoders\ThemeRelease\Core\GitHub\RepoName;
use ProCoders\ThemeRelease\Core\GitHub\Zipball;
use ProCoders\ThemeRelease\Core\Support\Environment;
use ProCoders\ThemeRelease\Core\Support\Hooks;
use ProCoders\ThemeRelease\Core\Support\ValidationError;
use ProCoders\ThemeRelease\Core\Support\PackageType;
use ProCoders\ThemeRelease\Domain\Package\Plugins;
use ProCoders\ThemeRelease\Domain\Release\Checker;
use ProCoders\ThemeRelease\Domain\Release\SemVer;
use ProCoders\ThemeRelease\Domain\Release\StatusLog;
use ProCoders\ThemeRelease\Domain\Release\UpdateTransient;
use ProCoders\ThemeRelease\Domain\Status\Offers;
use ProCoders\ThemeRelease\Domain\Status\ItemStatus;
use ProCoders\ThemeRelease\Domain\Package\InstallRecord;
use ProCoders\ThemeRelease\Domain\Package\Mapping;
use ProCoders\ThemeRelease\Domain\Package\MappingRepository;
use ProCoders\ThemeRelease\Domain\Package\ProgressStore;
use ProCoders\ThemeRelease\Domain\Package\Themes;
use ProCoders\ThemeRelease\Domain\Package\VersionRefusal;

/**
 * The plugin's part of core's upgrader run, one package at a time (keyed by stylesheet because core's
 * bulk upgrader runs several themes in one request):
 *
 * - `upgrader_pre_download` supplies the zip for packages the plugin itself offered, so the token never
 *   reaches core's generic downloader. A package of the plugin's own form that is not offered now is
 *   refused (never downloaded by core either); any other package passes through untouched.
 * - `upgrader_source_selection` checks the unpacked package (spec call 3), refuses an update or switch whose
 *   style.css Version differs from its tag while the strict version check is on (before core's temp backup and
 *   before the installed theme is cleared), and renames GitHub's "owner-repo-sha" folder to the theme's stylesheet.
 * - `upgrader_post_install` (fires per theme, and only after the files were installed) writes the
 *   install record. A failed install never reaches it.
 *
 * A run's packageVersion is the unpacked style.css (theme) or main-file (plugin) Version, null until source selection
 * has read it. Runs are keyed by item key: the stylesheet of a theme, the basename "folder/file.php" of a plugin, and
 * FRESH for the fresh install of a plugin not installed yet (core's install passes no plugin in hook_extra). A run
 * carries its item's type, taken from the mapping, never re-derived from the key.
 *
 * @phpstan-type Run array{key: string, type: PackageType, repo: RepoName, tag: string, sha: string, mode: InstallMode, packageVersion: ?string}
 */
final class Installer
{
    /**
     * The run key of a plugin installed from its repository now: core's install names no item in hook_extra, and no
     * stylesheet or basename is empty, so it never collides with an item's key.
     */
    public const string FRESH = '';

    /** @var \Closure(): string */
    private \Closure $tempFile;

    /** True while a core update in this request holds the upgrader lock (taken here, released by releaseLock()). */
    private bool $holdsLock = false;

    /** The upgrader of this request's run (upgrader_pre_download), whose screen shows the verifier's steps. */
    private mixed $upgrader = null;

    /** @var array<string, true> items whose core temporary backup this request turned off (packageOptions()) */
    private array $noCoreBackup = [];

    /** Whether this request turned maintenance mode on itself (a parent theme, CoreUpgrader::startParentMaintenance()). */
    private bool $ownMaintenance = false;

    /** @var array<string, Run> stylesheet → the package this request supplied */
    private array $runs = [];

    /** @var array<string, array{sha: string, mode: InstallMode, tag: string}> stylesheet → what InstallFlow installs itself */
    private array $expected = [];

    /** The plugin InstallFlow installs from its repository now (provisional mapping keyed "folder/"), if any. */
    private ?Mapping $fresh = null;

    /** @var array{basename: string, version: string}|null What the fresh install unpacked (set by source selection). */
    private ?array $freshResult = null;

    /** @var array<string, string> item → the commit of the run whose progress record this request writes (Update now dialog) */
    private array $progressRuns = [];

    /** @param (callable(): string)|null $tempFile */
    public function __construct(
        private readonly SiteContext $site,
        private readonly MappingRepository $mappings,
        private readonly Offers $offers,
        private readonly GitHubClient $github,
        private readonly CoreUpgrader $core,
        private readonly Themes $themes,
        private readonly StatusLog $log,
        private readonly Environment $env,
        private readonly Checker $checker,
        private readonly Plugins $plugins,
        private readonly Verifier $verifier,
        private readonly ProgressStore $progress,
        ?callable $tempFile = null,
    ) {
        $this->tempFile = null === $tempFile
            ? static fn (): string => (string) wp_tempnam('pc-theme-release.zip')
            : \Closure::fromCallable($tempFile);
    }

    /**
     * InstallFlow is about to install this SHA itself (rollback or channel switch), holding the lock; $tag is
     * the tag the admin chose, recorded as such even when another tag names the same commit (audit N4).
     */
    public function expect(string $stylesheet, string $sha, InstallMode $mode, string $tag = ''): void
    {
        $this->expected[$stylesheet] = ['sha' => $sha, 'mode' => $mode, 'tag' => $tag];
    }

    public function clearExpected(string $stylesheet): void
    {
        unset($this->expected[$stylesheet]);
    }

    /**
     * InstallFlow is about to install this plugin from its repository (spec D6): $mapping is provisional (key
     * "folder/", not stored), the package is the channel tag's commit. Cleared by clearFresh().
     */
    public function expectFresh(Mapping $mapping, string $sha, string $tag): void
    {
        $this->fresh = $mapping;
        $this->freshResult = null;
        $this->expected[self::FRESH] = ['sha' => $sha, 'mode' => InstallMode::Install, 'tag' => $tag];
    }

    /** @return array{basename: string, version: string}|null The installed main file, once the fresh install unpacked it. */
    public function freshResult(): ?array
    {
        return $this->freshResult;
    }

    /** "Check again" (R11): 'pass', 'fatal' or 'unknown'. */
    public function checkAgain(string $key): string
    {
        return $this->verifier->checkAgain($key);
    }

    /**
     * `upgrader_pre_install` (before core changes the files): hands this request's run of the item to the verifier.
     *
     * @param array<string, mixed> $hookExtra
     */
    public function beforeInstall(array $hookExtra): void
    {
        $key = self::itemKey($hookExtra);
        $run = null === $key ? null : ($this->runs[$key] ?? null);
        if (null !== $key && null !== $run) {
            Hooks::action(Hooks::BEFORE_INSTALL, $key, $run['type']->value, $run['tag'], $run['sha'], self::modeName($run['mode']));
            // From here core deletes the old folder and copies the new one: the copy must finish. A proxy in front of
            // the site (CloudFront answers 504 after about 60 s) closes the browser's connection, and PHP would stop
            // at core's next progress line. Core set its own 300 s limit just before this filter; keepRunning() raises it.
            $this->core->keepRunning();
            // A bulk run takes the lock once: each item starts its lifetime again, so it never ends mid-run.
            $this->core->refreshLock($this->env->now());
            $this->mark($key, 'baseline');
            $this->verifier->before($key, $run, $this->say(...));
            // After the baseline check (which needs the site up), before core deletes the old folder.
            if (! $this->ownMaintenance && $this->core->startParentMaintenance($this->upgrader, $key)) {
                $this->ownMaintenance = true;
                // A run that fails never reaches upgrader_post_install: the request's end lifts it then.
                add_action('shutdown', [$this, 'endOwnMaintenance'], 5, 0);
            }
        }
    }

    /**
     * Filter `upgrader_package_options`: for an item whose backup the verifier takes itself, core's temporary backup
     * (6.3+) is not taken. Both would move or copy the same folder; on a shared network disk (EFS) core's copy to
     * wp-content/upgrade-temp-backup takes about as long as the update's own copy, and a proxy cuts the request.
     * Only for a package of ours (GitHubClient's package URL, a mapped item), never in core's automatic updates (core
     * puts its own temporary backup back there itself). The folder is then moved aside by takeBackup() only for these
     * items: the two always agree, so core never finds the folder gone (its move would fail) nor goes without a backup.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function packageOptions(array $options): array
    {
        $extra = is_array($options['hook_extra'] ?? null) ? $options['hook_extra'] : [];
        $key = self::itemKey($extra);
        $package = $options['package'] ?? null;
        if (null === $key || ! isset($extra['temp_backup']) || ! is_string($package) || 1 !== preg_match(GitHubClient::PACKAGE_PATTERN, $package)) {
            return $options;
        }
        if (doing_action('wp_maybe_auto_update') || null === $this->mappings->get($key) || ! $this->verifier->takesBackup($key)) {
            return $options;
        }
        unset($extra['temp_backup']);
        $options['hook_extra'] = $extra;
        $this->noCoreBackup[$key] = true;

        return $options;
    }

    /**
     * Filter `upgrader_source_selection`, late (after every check of the package, core's own included): the backup is
     * taken now, right before core replaces the folder (Verifier::takeBackup()). A package another filter refused
     * leaves the folder untouched and the pending entry goes.
     *
     * @param array<string, mixed> $hookExtra
     */
    public function backupBeforeCopy(mixed $source, array $hookExtra): mixed
    {
        $key = self::itemKey($hookExtra);
        if (null === $key || ! isset($this->runs[$key])) {
            return $source;
        }
        if (is_wp_error($source)) {
            $this->verifier->abandon($key);
            $this->failProgress($key, $source);
            return $source;
        }
        $this->mark($key, 'backup');
        $move = isset($this->noCoreBackup[$key]);
        if ($this->verifier->takeBackup($key, $move, $this->say(...))) {
            $this->mark($key, 'install');
            return $source;
        }

        return $this->failProgress($key, new \WP_Error('pc_theme_release_backup_failed', __('Not updated: a backup of the current version could not be made (disk space or permissions in the themes or plugins folder).', 'pc-theme-release')));
    }

    /**
     * Filter `upgrader_install_package_result`: an install that failed after the old folder was moved aside or emptied
     * gets the verifier's backup back (failed()), in place of core's temporary backup.
     *
     * @param array<string, mixed> $hookExtra
     */
    public function installResult(mixed $result, array $hookExtra): mixed
    {
        $key = self::itemKey($hookExtra);
        if (null !== $key && is_wp_error($result)) {
            $this->verifier->failed($key);
            $this->failProgress($key, $result);
        }

        return $result;
    }

    /** Ends the maintenance mode this request turned on (after the check, or at the request's end). */
    public function endOwnMaintenance(): void
    {
        if (! $this->ownMaintenance) {
            return;
        }
        $this->ownMaintenance = false;
        $this->core->stopMaintenance($this->upgrader);
    }

    /**
     * `upgrader_post_install`, after the record was written: the verifier probes and decides.
     *
     * @param array<string, mixed> $hookExtra
     */
    public function verifyInstall(mixed $response, array $hookExtra): void
    {
        $key = self::itemKey($hookExtra);
        if (null === $key || is_wp_error($response) || false === $response) {
            $this->endOwnMaintenance();
            if (null !== $key) {
                $this->failProgress($key, is_wp_error($response) ? $response : null);
            }
            return;
        }
        $this->mark($key, 'verify');
        // The new files are whole: the after-check passes maintenance with core's key, visitors come back after it.
        $this->verifier->after($key, $this->say(...));
        $this->endOwnMaintenance();
        $this->finishProgress($key);
    }

    /**
     * Takes the upgrader lock for the Update now dialog's run (the core update's own pre_download then finds it held,
     * and releases it at the run's end or at shutdown). False when another run holds it.
     */
    public function takeLock(): bool
    {
        if ($this->holdsLock) {
            return true;
        }
        if (! $this->core->acquireLock()) {
            return false;
        }
        $this->holdsLock = true;
        add_action('shutdown', [$this, 'releaseLock'], 10, 0);

        return true;
    }

    /** Whether some run holds a live upgrader lock now. */
    public function lockAlive(): bool
    {
        return $this->core->lockAlive($this->env->now());
    }

    /**
     * A new progress record for a run of $key that this request holds the lock for: the steps it will go through (an
     * item without the check after the update has no backup or check steps), the first one running. $run: the
     * dialog's run id; a run started elsewhere gets one here.
     */
    public function beginProgress(string $key, string $tag, string $sha, ?string $run = null): void
    {
        if (self::FRESH === $key) {
            return;
        }
        $steps = ['download', 'package', 'install', 'done'];
        if ($this->verifier->covers($key)) {
            $steps = array_merge($steps, ['baseline', 'verify'], $this->verifier->takesBackup($key) ? ['backup'] : []);
        }
        // A run started elsewhere gets an id from what it installs and when (two runs of one item never share a second).
        $this->progress->begin($key, $run ?? substr(hash('sha256', $key . '|' . $sha . '|' . $this->env->now()), 0, 16), $tag, $steps, $this->env->now());
        if ([] === $this->progressRuns) {
            // Before the lock goes (shutdown @10): a run that ends with a PHP error or a refusal is final first.
            add_action('shutdown', [$this, 'endUnfinishedProgress'], 1, 0);
        }
        $this->progressRuns[$key] = $sha;
        $this->core->refreshLock($this->env->now());
    }

    /** A line WordPress printed during this request's run of $key. */
    public function progressMessage(string $key, string $text): void
    {
        if (isset($this->progressRuns[$key])) {
            $this->progress->message($key, $text, $this->env->now());
        }
    }

    /**
     * The end of the dialog's run of $key, after core's upgrade() returned: a record no hook finalised (core stopped
     * before the download, e.g. no update entry) fails with $error.
     */
    public function endProgress(string $key, string $error): void
    {
        if (isset($this->progressRuns[$key])) {
            $this->failProgress($key, new \WP_Error('pc_theme_release_not_updated', '' !== $error ? $error : __('The update did not finish.', 'pc-theme-release')));
        }
    }

    /** `shutdown` @1: every record this request began and did not finish (a PHP error, a refusal) fails. */
    public function endUnfinishedProgress(): void
    {
        foreach (array_keys($this->progressRuns) as $key) {
            $this->failProgress((string) $key, new \WP_Error('pc_theme_release_unfinished', __('The update did not finish.', 'pc-theme-release')));
        }
    }

    /** $step of this request's run of $key starts; the lock's lifetime starts again (a long step is never taken for dead). */
    private function mark(string $key, string $step): void
    {
        if (! isset($this->progressRuns[$key])) {
            return;
        }
        $this->progress->step($key, $step, $this->env->now());
        $this->core->refreshLock($this->env->now());
    }

    /**
     * This request's run of $key stopped; $error is the reason (null: the Status column says it).
     *
     * @template T of \WP_Error|null
     * @param T $error
     * @return T
     */
    private function failProgress(string $key, ?\WP_Error $error): ?\WP_Error
    {
        if (isset($this->progressRuns[$key])) {
            unset($this->progressRuns[$key]);
            $this->progress->fail($key, null === $error ? '' : $error->get_error_message(), $this->env->now());
        }

        return $error;
    }

    /**
     * The run of $key reached the end of `upgrader_post_install`: the result is the install record and the check,
     * never core's return value. Done when the record names this run's commit and the check did not fail.
     */
    private function finishProgress(string $key): void
    {
        $sha = $this->progressRuns[$key] ?? null;
        if (null === $sha) {
            return;
        }
        $verdict = $this->verifier->verdict($key);
        if (in_array($verdict, ['rolled_back', 'fatal', 'restore_failed'], true)) {
            $this->failProgress($key, null);
            return;
        }
        if ($this->mappings->get($key)?->record?->sha !== $sha) {
            $this->failProgress($key, new \WP_Error('pc_theme_release_not_recorded', __('The update did not finish.', 'pc-theme-release')));
            return;
        }
        unset($this->progressRuns[$key]);
        $this->progress->finish($key, $this->env->now());
    }

    /** One line on core's update screen: what the plugin does between core's own steps (backup, checks). */
    private function say(string $text): void
    {
        $this->core->feedback($this->upgrader, $text);
    }

    public function now(): int
    {
        return $this->env->now();
    }

    public function clearFresh(): void
    {
        $this->fresh = null;
        $this->freshResult = null;
        unset($this->expected[self::FRESH], $this->runs[self::FRESH]);
    }

    /**
     * The item a core upgrader run is about: a theme's stylesheet or a plugin's basename; null for anything else
     * (a fresh install passes neither).
     *
     * @param array<string, mixed> $hookExtra
     */
    private static function itemKey(array $hookExtra): ?string
    {
        if (is_string($hookExtra['theme'] ?? null)) {
            return $hookExtra['theme'];
        }

        return is_string($hookExtra['plugin'] ?? null) ? $hookExtra['plugin'] : null;
    }

    /** The mapping a run installs: the stored one, or the provisional one of a fresh install. */
    private function mappingFor(string $key): ?Mapping
    {
        return self::FRESH === $key ? $this->fresh : $this->mappings->get($key);
    }

    /**
     * Filter `upgrader_pre_download`.
     *
     * @param array<string, mixed> $hookExtra
     */
    public function preDownload(mixed $reply, mixed $package, mixed $upgrader, array $hookExtra = []): mixed
    {
        if (false !== $reply || ! is_string($package)) {
            return $reply;
        }
        $run = $this->matchItemRun($package, $hookExtra);
        if (null === $run) {
            return $this->refuseForeign($hookExtra) ?? $reply;
        }
        $this->upgrader = $upgrader;
        $item = self::itemKey($hookExtra) ?? self::FRESH;
        // After an automatic rollback in this request, the rest of a bulk run is not installed (spec C28).
        if ($this->verifier->rolledBack()) {
            return $this->failProgress($item, new \WP_Error('pc_theme_release_stopped', __('Not updated: an earlier update in this run was rolled back automatically. Check the site, then update again.', 'pc-theme-release')));
        }
        if ($run instanceof \WP_Error) {
            return $this->failProgress($item, $run);
        }
        if (! wp_is_file_mod_allowed('pc_theme_release_install')) {
            return $this->failProgress($item, new \WP_Error('pc_theme_release_file_mods', __('File modifications are disabled on this site (DISALLOW_FILE_MODS).', 'pc-theme-release')));
        }
        // Other code's last word (a deploy window, a backup that must run first): a WP_Error stops the run, before
        // the lock, the download or any file change. Anything else lets it go on; nothing can make a package ours.
        $veto = Hooks::filter(Hooks::PRE_INSTALL, null, $run['key'], $run['type']->value, $run['tag'], $run['sha'], self::modeName($run['mode']));
        if ($veto instanceof \WP_Error) {
            $this->log->add('install_vetoed', $run['repo']->full(), $run['tag'], 0, self::typeDetail($run));

            return $this->failProgress($run['key'], $veto);
        }
        // A core update takes the lock and holds it until the run ends, so no rollback or switch can start
        // meanwhile (D3, audit S6). Taken once per request: a bulk run installs several themes under it.
        // InstallFlow's own rollback/switch already holds it, so only the core update takes it. A failed run may
        // never reach upgrader_process_complete, so the release on shutdown is registered here, before any refusal.
        if (InstallMode::Update === $run['mode'] && ! $this->holdsLock) {
            if (! $this->core->acquireLock()) {
                return new \WP_Error('pc_theme_release_locked', __('Another update or rollback is still running, or one was stopped before it finished (its lock ends 10 minutes after it started). Wait a few minutes, reload this page, then try again.', 'pc-theme-release'));
            }
            $this->holdsLock = true;
            add_action('shutdown', [$this, 'releaseLock'], 10, 0);
        }
        // Every run of an item under the lock has a progress record, whoever started it (owner decision 8); the
        // dialog's run began its own already.
        if (! isset($this->progressRuns[$run['key']])) {
            $this->beginProgress($run['key'], $run['tag'], $run['sha']);
        }
        $names = $this->confirmBeforeDownload($run);
        if ($names instanceof \WP_Error) {
            return $this->failProgress($run['key'], $names);
        }
        $file = ($this->tempFile)();
        // Owner-only from the start: the theme package never sits world-readable in the temp dir (audit N10).
        if ('' === $file || ! is_file($file) || ! chmod($file, 0600)) {
            return $this->failProgress($run['key'], self::downloadFailed($run['type']));
        }
        try {
            $mapping = $this->mappingFor($run['key']);
            $client = null === $mapping ? $this->github : $this->checker->clientFor($mapping);
            $client->downloadZip($run['repo'], $run['sha'], $file, $names);
        } catch (GitHubError $error) {
            wp_delete_file($file);
            $this->log->add('download_failed', $run['repo']->full(), $run['tag'], $error->httpStatus);
            return $this->failProgress($run['key'], self::downloadFailed($run['type']));
        }
        // The zip must be GitHub's archive of exactly this commit: its comment is the SHA (audit N7).
        if (! Zipball::matches($file, $run['sha'])) {
            wp_delete_file($file);
            $this->log->add('package_mismatch', $run['repo']->full(), $run['tag']);

            return $this->failProgress($run['key'], self::refusePackage(__('The downloaded package is not the GitHub archive of the expected commit, so it was not installed.', 'pc-theme-release')));
        }
        $this->runs[$run['key']] = $run;

        return $file;
    }

    /**
     * The fresh check right before a download (audit N3): the repository is still the mapped one and the
     * commit is in the channel branch as GitHub resolves it now. The repository's current name (after a
     * rename) for the codeload check, or the refusal.
     *
     * @param Run $run
     * @return list<RepoName>|\WP_Error
     */
    private function confirmBeforeDownload(array $run): array|\WP_Error
    {
        $mapping = $this->mappingFor($run['key']);
        if (null === $mapping) {
            return self::notOurs($run['type']);
        }
        try {
            $confirmed = $this->checker->confirmForInstall($mapping, $run['sha']);
        } catch (GitHubError $error) {
            $this->log->add('download_refused', $run['repo']->full(), $run['tag'], $error->httpStatus);
            if (GitHubErrorKind::RateLimited === $error->kind) {
                $until = $this->offers->evaluate($mapping)->rateLimitedUntil;

                return new \WP_Error('pc_theme_release_rate_limited', ItemStatus::errorText($error->kind->value, '', $mapping->repo->full(), $until) . ' ' . __('Nothing was installed.', 'pc-theme-release'));
            }

            return new \WP_Error('pc_theme_release_unconfirmed', PackageType::Plugin === $run['type']
                ? __('GitHub could not confirm the plugin version right before the download, so nothing was installed. Try again in a minute.', 'pc-theme-release')
                : __('GitHub could not confirm the theme version right before the download, so nothing was installed. Try again in a minute.', 'pc-theme-release'));
        }
        $refusal = $confirmed['refusal'];
        if (null === $refusal) {
            return $confirmed['names'];
        }
        $this->log->add('download_refused', $run['repo']->full(), $run['tag']);
        $branch = $this->offers->evaluate($mapping)->branch;
        if ('not_in_branch' === $refusal) {
            $text = PackageType::Plugin === $run['type']
                /* translators: %s: branch name. */
                ? __('This plugin version is no longer in the %s branch on GitHub, so nothing was installed. Reload the updates screen.', 'pc-theme-release')
                /* translators: %s: branch name. */
                : __('This theme version is no longer in the %s branch on GitHub, so nothing was installed. Reload the updates screen.', 'pc-theme-release');

            return new \WP_Error('pc_theme_release_not_in_branch', sprintf($text, $branch));
        }

        return new \WP_Error('pc_theme_release_repository', ItemStatus::errorText($refusal, $branch, $mapping->repo->full()) . ' ' . __('Nothing was installed.', 'pc-theme-release'));
    }

    /**
     * A theme this plugin manages is installed only from the plugin's own packages (audit N6): any other
     * package for it (wordpress.org, another updater) is refused. Themes in Git Updater conflict stay out.
     *
     * @param array<string, mixed> $hookExtra
     */
    private function refuseForeign(array $hookExtra): ?\WP_Error
    {
        $key = self::itemKey($hookExtra);
        $mapping = null === $key ? null : $this->mappings->get($key);
        if (null === $key || null === $mapping) {
            return null;
        }
        if (PackageType::Plugin === $mapping->type) {
            // A plugin another updater manages now (Git Updater header, foreign Update URI) is left to it (spec R7).
            if (null !== $this->plugins->otherUpdater($key, $mapping->repo->full())) {
                return null;
            }

            return new \WP_Error('pc_theme_release_foreign_package', __('This plugin is managed by ProCoders Release: a package from another source was refused. Nothing was installed.', 'pc-theme-release'));
        }
        if ($this->themes->managedByGitUpdater($key)) {
            return null;
        }

        return new \WP_Error('pc_theme_release_foreign_package', __('This theme is managed by ProCoders Release: a package from another source was refused. Nothing was installed.', 'pc-theme-release'));
    }

    /**
     * `upgrader_process_complete` (once per single or bulk run) and `shutdown` (failed runs end early):
     * releases the lock only when this request's core update took it, never InstallFlow's.
     */
    public function releaseLock(): void
    {
        if (! $this->holdsLock) {
            return;
        }
        $this->holdsLock = false;
        $this->core->releaseLock();
    }

    /**
     * Filter `upgrader_source_selection`: light integrity check of a package the plugin supplied.
     *
     * @param array<string, mixed> $hookExtra
     */
    public function select(mixed $source, mixed $remoteSource, mixed $upgrader = null, array $hookExtra = []): mixed
    {
        $key = self::itemKey($hookExtra) ?? self::FRESH;
        $run = $this->runs[$key] ?? null;
        // Not a package this request supplied: $source passes untouched.
        if (null === $run || ! is_string($source) || ! is_string($remoteSource)) {
            return $source;
        }
        $this->mark($key, 'package');
        $plugin = PackageType::Plugin === $run['type'];
        $result = $plugin ? $this->inspectPlugin($source, $remoteSource, $run) : $this->inspect($source, $remoteSource, $run);
        if (! $result instanceof \WP_Error) {
            return $result;
        }
        // A refusal of the plugin's own: core would leave the active theme's maintenance mode on until it expires.
        if (! $plugin) {
            $this->core->endMaintenance($upgrader, $key);
        }
        // Core returns before it lifts its working directory, and the pre-install backup is never used: both go now,
        // with the pending entry, so the refusal leaves no files and no later "not verified" (e2e fixes #8).
        $this->core->deleteWorkingDir($remoteSource);
        $this->verifier->abandon($key);

        return $this->failProgress($key, $result);
    }

    /**
     * The checks of select() for a theme package: the renamed folder, or a refusal.
     *
     * @param Run $run
     */
    private function inspect(string $source, string $remoteSource, array $run): string|\WP_Error
    {
        $stylesheet = $run['key'];
        $root = rtrim($remoteSource, '/');
        $entries = $this->core->children($root);
        if (1 !== count($entries) || ! $this->core->isDir($root . '/' . $entries[0])) {
            return self::refusePackage(__('The package must contain exactly one top-level folder.', 'pc-theme-release'));
        }
        $folder = $root . '/' . $entries[0];
        if (rtrim($source, '/') !== $folder || ! $this->core->isFile($folder . '/style.css')) {
            return self::refusePackage(__('The package has no style.css in its top-level folder.', 'pc-theme-release'));
        }
        $headers = $this->core->themeHeaders($folder . '/style.css');
        if (! $this->identifies($headers, $stylesheet)) {
            return self::refusePackage(__('The package is not the mapped theme (Theme Name and Text Domain do not match).', 'pc-theme-release'));
        }
        $run['packageVersion'] = $headers['version'];
        $this->runs[$stylesheet] = $run;
        // Strict version check (spec C4): an update or switch is refused here; a rollback never is (C6).
        if (InstallMode::Rollback !== $run['mode'] && $this->site->settings()->strictVersion && ! SemVer::matchesTag($run['tag'], $headers['version'])) {
            unset($this->runs[$stylesheet]);

            return $this->refuseVersion($run, $headers['version']);
        }

        $target = $root . '/' . $stylesheet;
        if ($folder !== $target && ! $this->core->move($folder, $target)) {
            return self::refusePackage(__('The package folder could not be renamed.', 'pc-theme-release'));
        }

        return $target . '/';
    }

    /**
     * The checks of select() for a plugin package (spec C8): exactly one top-level folder holding the recorded main
     * file with a Plugin Name header (a fresh install: the root PHP file with one, the repository-named file first),
     * the strict version check against the main file's Version, then GitHub's "owner-repo-sha" folder is renamed to
     * the installed plugin's folder. Every refusal comes before core touches the installed plugin.
     *
     * @param Run $run
     */
    private function inspectPlugin(string $source, string $remoteSource, array $run): string|\WP_Error
    {
        $basename = $run['key'];
        $root = rtrim($remoteSource, '/');
        $entries = $this->core->children($root);
        if (1 !== count($entries) || ! $this->core->isDir($root . '/' . $entries[0]) || rtrim($source, '/') !== $root . '/' . $entries[0]) {
            unset($this->runs[$basename]);

            return self::refusePackage(__('The package must contain exactly one top-level folder.', 'pc-theme-release'));
        }
        $folder = $root . '/' . $entries[0];
        $fresh = self::FRESH === $basename;
        $file = $fresh ? $this->freshMainFile($folder) : basename($basename);
        $headers = '' === $file || ! $this->core->isFile($folder . '/' . $file) ? null : $this->core->pluginHeaders($folder . '/' . $file);
        if (null === $headers || '' === trim($headers['name'])) {
            unset($this->runs[$basename]);

            return self::refusePackage(__('The package has no plugin main file with a Plugin Name header where the installed plugin has it, so nothing was replaced.', 'pc-theme-release'));
        }
        $run['packageVersion'] = $headers['version'];
        $this->runs[$basename] = $run;
        if (InstallMode::Rollback !== $run['mode'] && $this->site->settings()->strictVersion && ! SemVer::matchesTag($run['tag'], $headers['version'])) {
            unset($this->runs[$basename]);

            return $this->refuseVersion($run, $headers['version']);
        }
        $folderName = $fresh ? (string) $this->fresh?->key : dirname($basename);
        $folderName = rtrim($folderName, '/');
        if ($fresh) {
            $this->freshResult = ['basename' => $folderName . '/' . $file, 'version' => $headers['version']];
        }
        $target = $root . '/' . $folderName;
        if ($folder !== $target && ! $this->core->move($folder, $target)) {
            return self::refusePackage(__('The package folder could not be renamed.', 'pc-theme-release'));
        }

        return $target . '/';
    }

    /** The main file of a plugin installed from its repository: the "<repository>.php" file with a Plugin Name, else the first such root file. */
    private function freshMainFile(string $folder): string
    {
        $candidates = [];
        foreach ($this->core->children($folder) as $entry) {
            if (str_ends_with($entry, '.php') && $this->core->isFile($folder . '/' . $entry) && '' !== trim($this->core->pluginHeaders($folder . '/' . $entry)['name'])) {
                $candidates[] = $entry;
            }
        }
        sort($candidates);
        $preferred = strtolower((string) $this->fresh?->repo->name) . '.php';

        return in_array($preferred, $candidates, true) ? $preferred : ($candidates[0] ?? '');
    }

    /** Filter `upgrader_post_install`: records what was installed (a rollback also freezes). */
    public function afterInstall(mixed $response, mixed $hookExtra = [], mixed $result = null): mixed
    {
        $key = is_array($hookExtra) ? self::itemKey($hookExtra) ?? self::FRESH : self::FRESH;
        $run = $this->runs[$key] ?? null;
        unset($this->runs[$key]);
        if (null === $run) {
            return $response;
        }
        if (is_wp_error($response) || false === $response) {
            $this->log->add('install_failed', $run['repo']->full(), $run['tag'], 0, self::typeDetail($run));
            Hooks::action(Hooks::INSTALL_FAILED, $run['key'], $run['type']->value, $run['tag'], $run['repo']->full());
            return $response;
        }
        if (InstallMode::Install === $run['mode']) {
            // A fresh plugin install: InstallFlow maps and records it once core's run succeeded (spec D6).
            return $response;
        }
        $version = $run['packageVersion'];
        $mismatch = null !== $version && ! SemVer::matchesTag($run['tag'], $version);
        $this->mappings->recordInstall(
            $run['key'],
            new InstallRecord($run['tag'], $run['sha'], $this->env->now(), $mismatch),
            InstallMode::Rollback === $run['mode'],
        );
        $this->clearExpected($run['key']);
        $event = match ($run['mode']) {
            InstallMode::Rollback => 'rolled_back',
            InstallMode::Switch => 'switched',
            default => 'updated',
        };
        $this->log->add($event, $run['repo']->full(), $run['tag'], 0, self::typeDetail($run));
        // Every installed mismatch is logged (spec C3, C6), after the install event so it is the newest line.
        if ($mismatch) {
            $this->log->add('version_mismatch', $run['repo']->full(), $run['tag'], 0, VersionRefusal::detail($run['type'], (string) $version));
        }
        // Recorded; the post-update check (pc_theme_release_verified) still follows in this request.
        Hooks::action(Hooks::INSTALLED, $run['key'], $run['type']->value, $run['tag'], $run['sha'], self::modeName($run['mode']), $run['repo']->full());

        return $response;
    }

    /** The mode as the hooks name it: "update", "rollback", "switch" or "install". */
    public static function modeName(InstallMode $mode): string
    {
        return strtolower($mode->name);
    }

    /**
     * The strict version check's refusal: remembered on the mapping so the tag is not offered (or downloaded) again
     * while it names this commit, logged once per tag and commit, and the update notices rebuilt now (spec C5).
     *
     * @param Run $run
     */
    private function refuseVersion(array $run, string $version): \WP_Error
    {
        $fresh = self::FRESH === $run['key'];
        $remembered = ! $fresh && $this->mappings->recordRefusal($run['key'], new VersionRefusal($run['tag'], $run['sha'], VersionRefusal::cleanVersion($version)));
        if ($remembered || $fresh) {
            $this->log->add('version_mismatch_refused', $run['repo']->full(), $run['tag'], 0, VersionRefusal::detail($run['type'], $version));
        }
        UpdateTransient::refresh();

        return new \WP_Error('pc_theme_release_version_mismatch', VersionRefusal::message($run['type'], $version, $run['tag']));
    }

    /**
     * The run for one of this plugin's own packages; a WP_Error for a package of the plugin's own form
     * that is not offered now (unknown repo or SHA, another theme, frozen theme, no channel, stale update
     * transient), so core never downloads it by itself either (fail closed, audit S3). Null: not ours.
     *
     * @param array<string, mixed> $hookExtra
     * @return Run|\WP_Error|null
     */
    private function matchItemRun(string $package, array $hookExtra): array|\WP_Error|null
    {
        if (1 !== preg_match(GitHubClient::PACKAGE_PATTERN, $package, $m)) {
            return null;
        }
        $key = self::itemKey($hookExtra);
        try {
            $repo = RepoName::fromString(rawurldecode($m[1]) . '/' . rawurldecode($m[2]));
        } catch (ValidationError) {
            $repo = null;
        }
        // A plugin installed from its repository now: core's install passes no item, so the package URL decides.
        $fresh = $this->freshRun($key, $repo, $m[3]);
        if (null !== $fresh) {
            return $fresh;
        }
        $mapping = null === $repo ? null : $this->mappings->findByRepo($repo);
        // Ours: a repository mapped here, an item managed here, or an update entry this plugin wrote. Another
        // updater's GitHub zipball for an item this plugin does not manage passes through (S5, plan O3).
        $ours = null !== $mapping || (null !== $key && (null !== $this->mappings->get($key) || self::offeredByUs($key)));
        if (! $ours) {
            return null;
        }
        // The item's type: the key's (its mapping's, else its form's, MappingRepository::typeOf); with no mapping for the
        // key but one for the repository, that mapping's.
        $type = null === $this->mappings->get((string) $key) && null !== $mapping ? $mapping->type : $this->mappings->typeOf((string) $key);
        if (null === $this->site->channel() || null === $repo) {
            return self::notOurs($type);
        }
        // Core's bulk upgraders (Dashboard → Updates, Themes and Plugins AJAX) pass only 'theme' or 'plugin'.
        if (null === $mapping || null === $key || $key !== $mapping->key) {
            return self::notOurs($type);
        }
        $release = $this->offers->currentState($mapping)->releaseBySha($m[3]);
        if (null === $release) {
            return self::notOurs($type);
        }
        $expected = $this->expected[$key] ?? null;
        if (null !== $expected && $expected['sha'] === $release->sha) {
            // The tag the admin chose, when it names this commit (two tags on one commit, audit N4).
            $chosen = $this->offers->currentState($mapping)->release($expected['tag']);
            $tag = null !== $chosen && $chosen->sha === $release->sha ? $chosen->tag : $release->tag;
            $mode = $expected['mode'];
        } else {
            // A core update installs only what is offered now: never a frozen theme, never an older tag.
            $offer = $this->offers->evaluate($mapping)->offer;
            if ($offer?->sha !== $release->sha) {
                return new \WP_Error('pc_theme_release_not_offered', PackageType::Plugin === $mapping->type
                    ? __('This plugin version is not offered any more. Reload the updates screen. Nothing was installed.', 'pc-theme-release')
                    : __('This theme version is not offered any more. Reload the updates screen. Nothing was installed.', 'pc-theme-release'));
            }
            $tag = $offer->tag;
            $mode = InstallMode::Update;
        }

        return ['key' => $mapping->key, 'type' => $mapping->type, 'repo' => $repo, 'tag' => $tag, 'sha' => $release->sha, 'mode' => $mode, 'packageVersion' => null];
    }

    /**
     * The run of the fresh install InstallFlow started, when this package is its commit of its repository.
     *
     * @return Run|null
     */
    private function freshRun(?string $key, ?RepoName $repo, string $sha): ?array
    {
        $expected = $this->expected[self::FRESH] ?? null;
        if (null !== $key || null === $this->fresh || null === $repo || null === $expected || ! $repo->equals($this->fresh->repo) || $expected['sha'] !== $sha) {
            return null;
        }

        return ['key' => self::FRESH, 'type' => PackageType::Plugin, 'repo' => $repo, 'tag' => $expected['tag'], 'sha' => $sha, 'mode' => InstallMode::Install, 'packageVersion' => null];
    }

    /** Whether core's current update entry for the item was written by this plugin (marked). */
    private static function offeredByUs(string $key): bool
    {
        // No mapping holds this key: the key alone says which transient could carry the entry.
        $transient = get_site_transient(PackageType::ofKey($key)->transient());
        $entry = is_object($transient) && isset($transient->response) && is_array($transient->response) ? ($transient->response[$key] ?? null) : null;

        return UpdateTransient::isOwnEntry($entry);
    }

    /** @param array{name: string, text_domain: string, version: string} $headers */
    private function identifies(array $headers, string $stylesheet): bool
    {
        // A damaged install (an update stopped mid-copy) has no headers to compare: the package of the mapped
        // repository (pinned by its GitHub id) repairs it when it names a theme at all.
        if ($this->themes->damaged($stylesheet)) {
            return '' !== trim($headers['name']);
        }
        $domain = $this->themes->textDomain($stylesheet);
        $name = $this->themes->name($stylesheet);

        return ('' !== $domain && $headers['text_domain'] === $domain)
            || ('' !== $name && $headers['name'] === $name);
    }

    /**
     * The log detail of a run: "plugin" for a plugin (themes keep 1.7.1's rows: no detail).
     *
     * @param Run $run
     */
    private static function typeDetail(array $run): string
    {
        return PackageType::Plugin === $run['type'] ? PackageType::Plugin->value : '';
    }

    private static function notOurs(PackageType $type): \WP_Error
    {
        return new \WP_Error('pc_theme_release_unknown_package', PackageType::Plugin === $type
            ? __('This plugin package is not offered on this site now. Reload the updates screen. Nothing was installed.', 'pc-theme-release')
            : __('This theme package is not offered on this site now. Reload the updates screen. Nothing was installed.', 'pc-theme-release'));
    }

    private static function downloadFailed(PackageType $type): \WP_Error
    {
        return new \WP_Error('pc_theme_release_download', PackageType::Plugin === $type
            ? __('The plugin package could not be downloaded from GitHub. See ProCoders Release in the admin menu.', 'pc-theme-release')
            : __('The theme package could not be downloaded from GitHub. See ProCoders Release in the admin menu.', 'pc-theme-release'));
    }

    private static function refusePackage(string $message): \WP_Error
    {
        return new \WP_Error('pc_theme_release_package', $message);
    }
}
