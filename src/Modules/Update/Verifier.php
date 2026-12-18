<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Update;

use ProCoders\ThemeRelease\Core\Support\Environment;
use ProCoders\ThemeRelease\Core\Support\FileTree;
use ProCoders\ThemeRelease\Core\Support\Hooks;
use ProCoders\ThemeRelease\Core\Support\PackageType;
use ProCoders\ThemeRelease\Domain\Package\InstallRecord;
use ProCoders\ThemeRelease\Domain\Package\ItemStore;
use ProCoders\ThemeRelease\Domain\Package\MappingRepository;
use ProCoders\ThemeRelease\Domain\Package\PendingStore;
use ProCoders\ThemeRelease\Domain\Package\Plugins;
use ProCoders\ThemeRelease\Domain\Release\StatusLog;
use ProCoders\ThemeRelease\Domain\Release\UpdateTransient;

/**
 * The check after an update of a mapped plugin or the active theme (spec D9, D10, R2–R4): before core touches the
 * files, the plugin probes the site (baseline) and takes its own backup of the installed folder next to it (takeBackup());
 * after core installed the package (`upgrader_post_install`), it restores the plugin's activation (core's
 * single upgrade path deactivated it) by writing the option, without loading the new code, then probes the site again
 * (SiteProbe) and decides:
 *
 * - A fatal error in the new code: the backup is put back, the previous activation, record and frozen flag stay, the
 *   failed tag is remembered (not offered again), the opcache entries are dropped and the run is logged.
 * - Every probe true: the record stays, the backup and the pending entry go.
 * - Anything else (no marker, timeout, redirect, error, other host): "not verified", the new version stays.
 *
 * The pending entry is written before the files change, so a request that dies in between is resolved on the next
 * admin request (resolveDead()). Only the "direct" filesystem method takes a backup; with FTP/SSH the run is "not
 * verified" (no automatic rollback). The item's type is its mapping's.
 */
final class Verifier
{
    /** A pending entry older than this (seconds) belongs to a request that died. */
    public const int DEAD_AFTER = 300;

    /** Set once an automatic rollback happened in this request: the rest of a bulk run is refused (C28). */
    private bool $rolledBack = false;

    /** @var array<string, bool> item → whether its baseline probe passed */
    private array $baseline = [];

    /** @var array<string, true> items whose pending entry this request wrote (before()) */
    private array $started = [];

    /** @var array<string, string> item → this request's verdict: 'pass', 'not_verified', 'fatal', 'rolled_back' or 'restore_failed' */
    private array $verdicts = [];

    public function __construct(
        private readonly MappingRepository $mappings,
        private readonly ItemStore $items,
        private readonly PendingStore $pending,
        private readonly StatusLog $log,
        private readonly Environment $env,
        private readonly Plugins $plugins,
        private readonly SiteProbe $probe,
        private readonly string $contentDir = WP_CONTENT_DIR,
    ) {
    }

    public function rolledBack(): bool
    {
        return $this->rolledBack;
    }

    /** What the check after the update of $key decided in this request (null: it did not decide). */
    public function verdict(string $key): ?string
    {
        return $this->verdicts[$key] ?? null;
    }

    /** Whether an install of $key is checked: a mapped plugin, or the active theme (an inactive theme is not, D9). */
    public function covers(string $key): bool
    {
        $mapping = $this->mappings->get($key);
        if (null === $mapping) {
            return false;
        }
        if (PackageType::Plugin === $mapping->type || get_stylesheet() === $key || get_template() === $key) {
            return true;
        }
        // A theme active (or the parent of the active theme) on another site of the network (D14).
        [$sites, $more] = $this->probe->otherSites($key, $mapping->type);

        return [] !== $sites || $more > 0;
    }

    /**
     * Whether the plugin takes the backup of $key itself: a checked item, its folder here (not a link, which is never
     * moved or copied), a direct filesystem. Installer::packageOptions() then lets core skip its own temporary backup.
     */
    public function takesBackup(string $key): bool
    {
        if (! $this->covers($key) || 'direct' !== get_filesystem_method()) {
            return false;
        }
        $folder = $this->folderOf($key, $this->mappings->typeOf($key));

        return is_dir($folder) && ! is_link($folder);
    }

    /**
     * `upgrader_pre_install`, for a run of ours: baseline probe and the pending entry, which names the backup takeBackup()
     * takes once the package passed its checks. Never refuses the install.
     *
     * @param array{tag: string, sha: string} $run
     * @param (\Closure(string): void)|null $say A line on core's update screen.
     */
    public function before(string $key, array $run, ?\Closure $say = null): void
    {
        if (! $this->covers($key)) {
            return;
        }
        $say ??= static function (string $text): void {
        };
        $mapping = $this->mappings->get($key);
        $type = $this->mappings->typeOf($key);
        $kept = $this->pending->get($key);
        if (null !== $kept && self::hasBackup($kept)) {
            // An earlier run of this item never finished and its backup is still here (its restore failed, or it was
            // not due yet): the files now are not known to be whole, the backup is. This run keeps that backup and
            // what was in force before it, so whatever happens to this run, the last whole version is what comes back.
            $say(__('Keeping the backup copy of the earlier update that did not finish.', 'pc-theme-release'));
            $this->baseline[$key] = true === ($kept['baseline'] ?? false);
            $this->pending->add($key, ['tag' => $run['tag'], 'sha' => $run['sha'], 'started' => $this->env->now(), 'previous' => $kept] + array_diff_key($kept, ['restore_failed' => true, 'previous' => true]));
            $this->started[$key] = true;
            return;
        }
        $folder = $this->folderOf($key, $type);
        $backup = $this->takesBackup($key) ? FileTree::backupPath($folder, $this->env->now()) : '';
        // The check runs while the current version is still in its folder; the entry keeps the folder's path (an extra
        // theme root, register_theme_directory(), is not found again once the folder moved).
        $say(__('Checking that the site works before the update…', 'pc-theme-release'));
        $verdict = $this->probe->probe($key, $type);
        $this->baseline[$key] = 'pass' === $verdict['state'];
        if (! $this->baseline[$key]) {
            $this->log->add('baseline_failed', null === $mapping ? '' : $mapping->repo->full(), $run['tag'], 0, $type->value);
        }
        $plugin = PackageType::Plugin === $type;
        $this->pending->add($key, [
            'tag' => $run['tag'],
            'sha' => $run['sha'],
            'record' => null === $mapping?->record ? null : $mapping->record->toArray(),
            'frozen' => true === $mapping?->frozen,
            'active' => $plugin && $this->plugins->isActive($key),
            'network' => $plugin && $this->plugins->networkActive($key),
            'backup' => $backup,
            'folder' => $folder,
            'baseline' => $this->baseline[$key],
            'started' => $this->env->now(),
        ]);
        $this->started[$key] = true;
    }

    /**
     * `upgrader_source_selection`, after every check of the package (late priority) and right before core replaces the
     * folder: the backup the pending entry names (before()) is taken. Not earlier: the folder stays in place while
     * maintenance mode starts (pre-install) and while a package may still be refused. The entry names the backup
     * before it exists, so a worker killed in between leaves no backup the sweep would take for an orphan.
     *
     * $move (core takes no temporary backup of this item, Installer::packageOptions()): the folder itself moves aside,
     * one rename on its own disk, else a copy; with neither the install must not go on (false, the entry goes). Without
     * $move core moves the folder to its temporary backup itself, so this is a copy, and a failed copy only means no
     * automatic rollback (core still puts its own backup back if the install fails).
     *
     * @param (\Closure(string): void)|null $say A line on core's update screen.
     */
    public function takeBackup(string $key, bool $move, ?\Closure $say = null): bool
    {
        $say ??= static function (string $text): void {
        };
        $entry = isset($this->started[$key]) ? $this->pending->get($key) : null;
        $backup = is_string($entry['backup'] ?? null) ? $entry['backup'] : '';
        // Nothing to take, or the backup kept from an earlier run that did not finish (before()).
        if (null === $entry || '' === $backup || is_dir($backup)) {
            return true;
        }
        $folder = $this->entryFolder($key, $entry);
        if ($move && FileTree::moveAside($folder, $backup)) {
            $say(__('The current version was moved aside as a backup.', 'pc-theme-release'));
            return true;
        }
        $say(__('Making a backup copy of the current version…', 'pc-theme-release'));
        if (FileTree::backup($folder, $backup)) {
            return true;
        }
        if (! $move) {
            $this->pending->add($key, ['backup' => ''] + $entry);
            $say(__('The backup copy could not be made: the update goes on without an automatic rollback.', 'pc-theme-release'));
            return true;
        }
        $this->pending->remove($key);
        unset($this->started[$key]);
        // The files were not touched, but core's single plugin update deactivated the plugin before this filter.
        $this->restoreActivationOf($key, $entry);
        $say(__('The backup copy could not be made: the update was stopped and the current version stays.', 'pc-theme-release'));

        return false;
    }

    /**
     * `upgrader_install_package_result` with an error, for a run this request started: core stopped after the folder
     * was moved aside or emptied (a copy that failed). Core's own temporary backup was not taken (takesBackup()), so
     * the backup goes back now, as core would have put its own back.
     */
    public function failed(string $key): void
    {
        $entry = isset($this->started[$key]) ? $this->pending->get($key) : null;
        unset($this->started[$key]);
        if (null === $entry || true === ($entry['restore_failed'] ?? false)) {
            return;
        }
        if (! self::hasBackup($entry)) {
            $this->pending->remove($key);
            return;
        }
        $this->restoreUnfinished($key, $entry);
    }

    /**
     * The install of $key was refused before core touched its files (source selection): the pending entry goes, so
     * nothing is restored or judged later (e2e fixes #8).
     */
    public function abandon(string $key): void
    {
        $entry = $this->pending->get($key);
        if (null === $entry) {
            return;
        }
        // Refused before core touched the files: a plugin core's single update deactivated is active again.
        $this->restoreActivationOf($key, $entry);
        if (is_array($entry['previous'] ?? null)) {
            // This run reused a kept backup (before()): the entry it replaced comes back, the backup stays.
            $this->pending->add($key, $entry['previous']);
            return;
        }
        unset($this->started[$key]);
        // Refused before takeBackup() ran: no backup was taken, the folder is untouched.
        FileTree::deleteBackup(is_string($entry['backup'] ?? null) ? $entry['backup'] : '');
        $this->pending->remove($key);
    }

    /**
     * `upgrader_post_install`, after the install record was written: restore activation, probe, decide.
     *
     * @param (\Closure(string): void)|null $say A line on core's update screen.
     */
    public function after(string $key, ?\Closure $say = null): void
    {
        unset($this->started[$key]);
        $entry = $this->pending->get($key);
        if (null === $entry) {
            return;
        }
        $type = $this->mappings->typeOf($key);
        if (PackageType::Plugin === $type) {
            $this->restoreActivation($key, true === ($entry['active'] ?? false), true === ($entry['network'] ?? false));
        }
        if (null !== $say) {
            $say(__('Checking that the site works with the new version…', 'pc-theme-release'));
        }
        $this->decide($key, $entry, $this->probe->probe($key, $type), $say);
    }

    /**
     * A pending entry whose request died (no verdict after DEAD_AFTER seconds) is resolved on the next admin request.
     * When core never finished installing the new files, the backup goes back. Otherwise one probe: a fatal restores
     * the backup, anything else is "not verified" (R3).
     */
    public function resolveDead(): void
    {
        $this->sweepBackups();
        foreach ($this->pending->all() as $key => $entry) {
            $key = (string) $key;
            if (! $this->dead($entry) || true === ($entry['restore_failed'] ?? false)) {
                // Running, or a restore that failed: it waits for the owner (Update again reuses its backup).
                continue;
            }
            if (! $this->finished($key, $entry)) {
                if (self::hasBackup($entry)) {
                    $this->restoreUnfinished($key, $entry);
                } else {
                    $this->unfinishedWithoutBackup($key, $entry);
                }
                continue;
            }
            $verdict = $this->probe->probe($key, $this->mappings->typeOf($key));
            $this->decide($key, $entry, 'pass' === $verdict['state'] ? ['state' => 'unknown', 'detail' => '', 'skipped' => 0] : $verdict);
        }
    }

    /**
     * Deletes the backups no pending check names (a worker killed after its backup but before its pending entry).
     * Runs under the install lock; a backup younger than a run's lifetime is still left alone, in case its run is
     * between those two steps (the baseline probe sits there). Compared by name: an entry keeps its absolute path, and
     * a site moved to another path still names its backup.
     */
    private function sweepBackups(): void
    {
        $named = [];
        foreach ($this->pending->all() as $entry) {
            if (is_string($entry['backup'] ?? null) && '' !== $entry['backup']) {
                $named[basename($entry['backup'])] = true;
            }
        }
        $dirs = glob($this->contentDir . '/' . FileTree::BACKUP_DIR . '/' . FileTree::BACKUP_PREFIX . '*', GLOB_ONLYDIR);
        $dirs = false === $dirs ? [] : $dirs;
        foreach (FileTree::itemParents() as $parent) {
            $dirs = array_merge($dirs, FileTree::siblings($parent));
        }
        foreach ($dirs as $dir) {
            if (! isset($named[basename($dir)]) && $this->env->now() - FileTree::takenAt($dir) >= Environment::RUN_SECONDS) {
                FileTree::deleteBackup($dir);
            }
        }
    }

    /**
     * `setup_theme`, on any request, before the active theme's code loads: an update whose worker died while it copied
     * files left the theme folder half written, and that theme then fails every request, the admin and cron included,
     * so resolveDead() would never run. Only the backup is put back here; nothing is probed (no request is sent for an
     * anonymous visitor), the rest waits for resolveDead().
     */
    public function restoreDeadUnfinished(): void
    {
        foreach ($this->pending->all() as $key => $entry) {
            $key = (string) $key;
            if ($this->restorable($key, $entry)) {
                $this->restoreUnfinished($key, $entry);
            }
        }
    }

    /**
     * Whether restoreDeadUnfinished() has anything to do: the one test, asked before the install lock is taken, so a
     * visitor's request that would do nothing takes no lock.
     */
    public function hasRestorable(): bool
    {
        foreach ($this->pending->all() as $key => $entry) {
            if ($this->restorable((string) $key, $entry)) {
                return true;
            }
        }

        return false;
    }

    /** Whether resolveDead() has anything to do: an entry whose request is over and whose restore did not fail. */
    public function hasDue(): bool
    {
        foreach ($this->pending->all() as $entry) {
            if ($this->dead($entry) && true !== ($entry['restore_failed'] ?? false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * An entry setup_theme puts back: its request is over, core never finished, its backup is here, no restore failed.
     *
     * @param array<string, mixed> $entry
     */
    private function restorable(string $key, array $entry): bool
    {
        return $this->dead($entry) && true !== ($entry['restore_failed'] ?? false) && self::hasBackup($entry) && ! $this->finished($key, $entry);
    }

    /**
     * Whether the request of a pending entry is over: DEAD_AFTER seconds passed. Every caller runs under the install
     * lock, which a running update holds for its whole run.
     *
     * @param array<string, mixed> $entry
     */
    private function dead(array $entry): bool
    {
        $started = is_int($entry['started'] ?? null) ? $entry['started'] : 0;

        return $this->env->now() - $started >= self::DEAD_AFTER;
    }

    /** @param array<string, mixed> $entry */
    private static function hasBackup(array $entry): bool
    {
        $backup = $entry['backup'] ?? null;

        return is_string($backup) && '' !== $backup && is_dir($backup);
    }

    /**
     * Whether the dead request got as far as core's `upgrader_post_install`: the install record names the entry's
     * tag and was written after the entry started. Short of that, core had deleted the old folder and may have copied
     * only part of the new one (a PHP worker stopped mid-copy).
     *
     * @param array<string, mixed> $entry
     */
    private function finished(string $key, array $entry): bool
    {
        $record = $this->mappings->get($key)?->record;
        $started = is_int($entry['started'] ?? null) ? $entry['started'] : 0;

        return null !== $record && $record->tag === ($entry['tag'] ?? null) && $record->installedAt >= $started;
    }

    /**
     * Puts the backup of an update that never finished back, whatever the site answers now: the folder may be
     * missing or half copied, and only the backup is known to be whole. The previous record, frozen flag and plugin
     * activation stay; the tag is not marked failed (nothing is known against it), so it is offered again.
     *
     * @param array<string, mixed> $entry
     */
    private function restoreUnfinished(string $key, array $entry): void
    {
        $mapping = $this->mappings->get($key);
        $backup = (string) $entry['backup'];
        $type = $this->mappings->typeOf($key);
        $folder = $this->entryFolder($key, $entry);
        if (null === $mapping || '' === $folder || ! $this->putBack($key, $entry, $backup, $folder)) {
            return;
        }
        self::invalidateOpcache($folder);
        $record = is_array($entry['record'] ?? null) ? InstallRecord::fromArray($entry['record']) : null;
        $this->mappings->restore($key, $record, true === ($entry['frozen'] ?? false));
        if (PackageType::Plugin === $type) {
            $this->restoreActivation($key, true === ($entry['active'] ?? false), true === ($entry['network'] ?? false));
        }
        $tag = is_string($entry['tag'] ?? null) ? $entry['tag'] : '';
        $this->items->setVerification($key, ItemStore::ROLLED_BACK, $this->env->now(), $tag, ItemStore::UNFINISHED);
        $this->log->add('auto_rollback', $mapping->repo->full(), $tag, 0, $type->value . ' the update did not finish');
        Hooks::action(Hooks::AUTO_ROLLED_BACK, $key, $type->value, $tag, 'the update did not finish');
        $this->pending->remove($key);
        UpdateTransient::refresh();
    }

    /**
     * An update that never finished, with no backup to put back (an FTP/SSH filesystem, spec D21, or a backup copy
     * that failed): the files may be half written whatever a probe says, so the row asks for the update again instead
     * of "not verified".
     *
     * @param array<string, mixed> $entry
     */
    private function unfinishedWithoutBackup(string $key, array $entry): void
    {
        $tag = is_string($entry['tag'] ?? null) ? $entry['tag'] : '';
        $this->items->setVerification($key, ItemStore::NOT_VERIFIED, $this->env->now(), $tag, ItemStore::UNFINISHED);
        $this->log->add('not_verified', $this->mappings->get($key)?->repo->full() ?? '', $tag, 0, $this->mappings->typeOf($key)->value . ' the update did not finish');
        FileTree::deleteBackup(is_string($entry['backup'] ?? null) ? $entry['backup'] : '');
        $this->pending->remove($key);
    }

    /**
     * FileTree::replace() for a restore. A failure is not a passing state (permissions, a full disk): it is tried
     * once; the backup and the pending entry stay, marked, and the row says where the backup is. "Update again" then
     * reuses that backup (before()).
     *
     * @param array<string, mixed> $entry
     */
    private function putBack(string $key, array $entry, string $backup, string $folder): bool
    {
        if (FileTree::replace($backup, $folder)) {
            return true;
        }
        $tag = is_string($entry['tag'] ?? null) ? $entry['tag'] : '';
        $this->log->add('restore_failed', $this->mappings->get($key)?->repo->full() ?? '', $tag, 0, $this->mappings->typeOf($key)->value . ' ' . $backup);
        $this->items->setVerification($key, ItemStore::FATAL, $this->env->now(), $tag, ItemStore::RESTORE_FAILED . ':' . $backup);
        $this->pending->add($key, ['restore_failed' => true] + $entry);

        return false;
    }

    /**
     * "Check again" on a "not verified" row after the request ended (R11): only marks the row; a fatal offers the
     * manual rollback.
     */
    public function checkAgain(string $key): string
    {
        $mapping = $this->mappings->get($key);
        if (null === $mapping) {
            return 'unknown';
        }
        $verdict = $this->probe->probe($key, $mapping->type);
        $tag = null === $mapping->record ? '' : $mapping->record->tag;
        if ('fatal' === $verdict['state']) {
            $this->items->setVerification($key, ItemStore::FATAL, $this->env->now(), $tag, $verdict['detail']);
        } elseif ('pass' === $verdict['state']) {
            $this->items->clearVerification($key);
        } else {
            $this->items->setVerification($key, ItemStore::NOT_VERIFIED, $this->env->now(), $tag, '', $verdict['skipped']);
        }

        return $verdict['state'];
    }

    /**
     * @param array<string, mixed> $entry
     * @param array{state: string, detail: string, skipped: int} $verdict
     * @param (\Closure(string): void)|null $say A line on core's update screen (none when a later request decides).
     */
    private function decide(string $key, array $entry, array $verdict, ?\Closure $say = null): void
    {
        $say ??= static function (string $text): void {
        };
        $mapping = $this->mappings->get($key);
        $type = $this->mappings->typeOf($key);
        $repo = null === $mapping ? '' : $mapping->repo->full();
        $tag = is_string($entry['tag'] ?? null) ? $entry['tag'] : '';
        $sha = is_string($entry['sha'] ?? null) ? $entry['sha'] : '';
        $backup = is_string($entry['backup'] ?? null) ? $entry['backup'] : '';
        $canRestore = '' !== $backup && is_dir($backup) && true === ($entry['baseline'] ?? false);
        if ('fatal' === $verdict['state'] && $canRestore && null !== $mapping) {
            $folder = $this->entryFolder($key, $entry);
            $restored = '' !== $folder && $this->putBack($key, $entry, $backup, $folder);
            if (! $restored && '' !== $folder) {
                $this->verdicts[$key] = 'restore_failed';
                // The backup and the entry stay; nothing below may delete them.
                $say(__('Fatal error with the new version, and the previous version could not be put back. See ProCoders Release.', 'pc-theme-release'));
                return;
            }
            if ($restored) {
                self::invalidateOpcache($folder);
                $record = is_array($entry['record'] ?? null) ? InstallRecord::fromArray($entry['record']) : null;
                $this->mappings->restore($key, $record, true === ($entry['frozen'] ?? false));
                $this->items->setFailed($key, $tag, $sha);
                $this->items->setVerification($key, ItemStore::ROLLED_BACK, $this->env->now(), $tag, $verdict['detail']);
                $this->rolledBack = true;
                $this->verdicts[$key] = 'rolled_back';
                $this->log->add('auto_rollback', $repo, $tag, 0, trim($type->value . ' ' . $verdict['detail']));
                $this->pending->remove($key);
                UpdateTransient::refresh();
                Hooks::action(Hooks::VERIFIED, $key, $type->value, 'fatal', $tag, $verdict['detail']);
                Hooks::action(Hooks::AUTO_ROLLED_BACK, $key, $type->value, $tag, $verdict['detail']);
                /* translators: %s: short error */
                $say(sprintf(__('Fatal error with the new version (%s): the previous version was restored.', 'pc-theme-release'), $verdict['detail']));
                return;
            }
        }
        if ('pass' === $verdict['state']) {
            $this->verdicts[$key] = 'pass';
            $this->items->clearVerification($key);
            $say(__('The site works with the new version.', 'pc-theme-release'));
        } elseif ('fatal' === $verdict['state'] && true === ($entry['baseline'] ?? false)) {
            // The site worked before and fails now, but no backup to restore (an FTP/SSH filesystem, spec D21, or a
            // copy that failed): the row says so and offers the manual rollback; nothing is restored. A site that
            // already failed before the update stays "not verified" (the fatal is not this version's).
            $this->verdicts[$key] = 'fatal';
            $this->items->setVerification($key, ItemStore::FATAL, $this->env->now(), $tag, $verdict['detail']);
            $this->log->add('fatal_no_rollback', $repo, $tag, 0, trim($type->value . ' ' . $verdict['detail']));
            /* translators: %s: short error */
            $say(sprintf(__('Fatal error with the new version (%s), and no backup to restore. Roll back in ProCoders Release.', 'pc-theme-release'), $verdict['detail']));
        } else {
            $this->verdicts[$key] = 'not_verified';
            $this->items->setVerification($key, ItemStore::NOT_VERIFIED, $this->env->now(), $tag, '', $verdict['skipped']);
            $this->log->add('not_verified', $repo, $tag, 0, $type->value);
            $say(__('Not verified: the check could not tell whether the site works. The new version stays.', 'pc-theme-release'));
        }
        // The entry goes first: a worker killed while the backup is deleted leaves an orphan the sweep removes, never a
        // half-deleted backup an entry still names.
        $this->pending->remove($key);
        FileTree::deleteBackup($backup);
        // The verdict as the row shows it: a fatal on a site that already failed before the update is "unknown".
        $state = 'pass' === $verdict['state'] || ('fatal' === $verdict['state'] && true === ($entry['baseline'] ?? false)) ? $verdict['state'] : 'unknown';
        Hooks::action(Hooks::VERIFIED, $key, $type->value, $state, $tag, $verdict['detail']);
    }

    /**
     * The folder a pending entry's backup belongs to: the path before() stored (1.7.16+), else the item's folder now.
     *
     * @param array<string, mixed> $entry
     */
    private function entryFolder(string $key, array $entry): string
    {
        $folder = $entry['folder'] ?? null;

        return is_string($folder) && '' !== $folder ? $folder : $this->folderOf($key, $this->mappings->typeOf($key));
    }

    /** The installed folder of an item: wp-content/plugins/<folder> or the theme's directory. */
    private function folderOf(string $key, PackageType $type): string
    {
        if (PackageType::Plugin === $type) {
            return WP_PLUGIN_DIR . '/' . $type->folder($key);
        }

        return get_theme_root($key) . '/' . $key;
    }

    /**
     * The activation a pending entry recorded, written back for a plugin (before() stores it before core deactivates).
     *
     * @param array<string, mixed> $entry
     */
    private function restoreActivationOf(string $key, array $entry): void
    {
        if (PackageType::Plugin === $this->mappings->typeOf($key)) {
            $this->restoreActivation($key, true === ($entry['active'] ?? false), true === ($entry['network'] ?? false));
        }
    }

    /** Writes the activation back as it was before core's single upgrade deactivated the plugin; loads no code. */
    private function restoreActivation(string $basename, bool $active, bool $network): void
    {
        if ($network) {
            $sitewide = get_site_option('active_sitewide_plugins', []);
            $sitewide = is_array($sitewide) ? $sitewide : [];
            if (! isset($sitewide[$basename])) {
                $sitewide[$basename] = $this->env->now();
                update_site_option('active_sitewide_plugins', $sitewide);
            }
            return;
        }
        if (! $active || $this->plugins->isActive($basename)) {
            return;
        }
        $list = get_option('active_plugins', []);
        $list = is_array($list) ? $list : [];
        $list[] = $basename;
        sort($list);
        update_option('active_plugins', $list);
    }

    private static function invalidateOpcache(string $folder): void
    {
        if (! function_exists('opcache_invalidate') || ! is_dir($folder)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && 'php' === $file->getExtension()) {
                opcache_invalidate($file->getPathname(), true);
            }
        }
    }
}
