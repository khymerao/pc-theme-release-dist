<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Update;

use ProCoders\ThemeRelease\Core\Support\Environment;
use ProCoders\ThemeRelease\Core\Support\FileTree;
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
 * files, the plugin copies the installed folder into its own backup under wp-content/pc-release-backups and probes the site
 * (baseline); after core installed the package (`upgrader_post_install`), it restores the plugin's activation (core's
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

    /** The time limit a restore runs under (as long as the install lock). */
    private const int RESTORE_SECONDS = 600;

    /** A restore that failed is tried again after this many seconds, this many times in all. */
    private const int RETRY_AFTER = 3600;
    private const int MAX_ATTEMPTS = 5;

    /** What restoreUnfinished() did: put the backup back, kept it after a failed try, or had none to put back. */
    private const string RESTORED = 'restored';
    private const string KEPT = 'kept';
    private const string NO_BACKUP = 'no_backup';

    /** Set once an automatic rollback happened in this request: the rest of a bulk run is refused (C28). */
    private bool $rolledBack = false;

    /** @var array<string, bool> item → whether its baseline probe passed */
    private array $baseline = [];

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
     * `upgrader_pre_install`, for a run of ours: baseline probe, own backup, pending entry. Never refuses the install.
     *
     * @param array{tag: string, sha: string} $run
     */
    public function before(string $key, array $run): void
    {
        if (! $this->covers($key)) {
            return;
        }
        $mapping = $this->mappings->get($key);
        $type = $this->mappings->typeOf($key);
        $folder = $this->folderOf($key, $type);
        $backup = '';
        if (null !== $mapping && '' !== $folder && 'direct' === get_filesystem_method()) {
            $backup = FileTree::backupPath($this->contentDir, $folder, $this->env->now());
            if (FileTree::backup($folder, $backup)) {
                FileTree::holdAlive($backup);
            } else {
                $backup = '';
            }
        }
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
            'baseline' => $this->baseline[$key],
            'started' => $this->env->now(),
        ]);
    }

    /**
     * The install of $key was refused before core touched its files (source selection): the backup copy made in
     * before() and the pending entry go, so nothing is restored or judged later (e2e fixes #8).
     */
    public function abandon(string $key): void
    {
        $entry = $this->pending->get($key);
        if (null === $entry) {
            return;
        }
        FileTree::deleteBackup(is_string($entry['backup'] ?? null) ? $entry['backup'] : '');
        $this->pending->remove($key);
    }

    /** `upgrader_post_install`, after the install record was written: restore activation, probe, decide. */
    public function after(string $key): void
    {
        $entry = $this->pending->get($key);
        if (null === $entry) {
            return;
        }
        $type = $this->mappings->typeOf($key);
        if (PackageType::Plugin === $type) {
            $this->restoreActivation($key, true === ($entry['active'] ?? false), true === ($entry['network'] ?? false));
        }
        $this->decide($key, $entry, $this->probe->probe($key, $type));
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
            if (! $this->dead($entry)) {
                continue;
            }
            if ($this->env->now() < (is_int($entry['retry_at'] ?? null) ? $entry['retry_at'] : 0)) {
                // A restore failed: nothing is probed or decided until it is tried again.
                continue;
            }
            if (! $this->finished($key, $entry)) {
                if (self::NO_BACKUP === $this->restoreUnfinished($key, $entry)) {
                    $this->unfinishedWithoutBackup($key, $entry);
                }
                continue;
            }
            $verdict = $this->probe->probe($key, $this->mappings->typeOf($key));
            $this->decide($key, $entry, 'pass' === $verdict['state'] ? ['state' => 'unknown', 'detail' => '', 'skipped' => 0] : $verdict);
        }
    }

    /**
     * Deletes the backups no pending check names, whose worker is gone and which are older than DEAD_AFTER: a worker
     * killed after its backup but before its pending entry, or an entry replaced by a later run of the same item.
     * Otherwise the backup folder would stay, and setup_theme would read the pending option on every request.
     */
    private function sweepBackups(): void
    {
        $named = [];
        foreach ($this->pending->all() as $entry) {
            if (is_string($entry['backup'] ?? null)) {
                $named[$entry['backup']] = true;
            }
        }
        $dirs = glob($this->contentDir . '/' . FileTree::BACKUP_DIR . '/' . FileTree::BACKUP_PREFIX . '*', GLOB_ONLYDIR);
        foreach (false === $dirs ? [] : $dirs as $dir) {
            if (! isset($named[$dir]) && FileTree::age($dir, $this->env->now()) >= self::DEAD_AFTER && ! FileTree::alive($dir)) {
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
            if ($this->dead($entry) && ! $this->finished($key, $entry)) {
                $this->restoreUnfinished($key, $entry);
            }
        }
    }

    /**
     * Whether the request of a pending entry is over: DEAD_AFTER seconds passed, and the worker no longer holds the
     * alive file next to its backup (a slow update that still copies is left alone, however long it takes).
     *
     * @param array<string, mixed> $entry
     */
    private function dead(array $entry): bool
    {
        $started = is_int($entry['started'] ?? null) ? $entry['started'] : 0;
        if ($this->env->now() - $started < self::DEAD_AFTER) {
            return false;
        }
        $backup = is_string($entry['backup'] ?? null) ? $entry['backup'] : '';

        return '' === $backup || ! FileTree::alive($backup);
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
    private function restoreUnfinished(string $key, array $entry): string
    {
        $mapping = $this->mappings->get($key);
        $backup = is_string($entry['backup'] ?? null) ? $entry['backup'] : '';
        if (null === $mapping || '' === $backup || ! is_dir($backup)) {
            return self::NO_BACKUP;
        }
        $type = $this->mappings->typeOf($key);
        $folder = $this->folderOf($key, $type);
        if ('' === $folder) {
            return self::NO_BACKUP;
        }
        if (! $this->putBack($key, $entry, $backup, $folder)) {
            return self::KEPT;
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
        $this->pending->remove($key);
        UpdateTransient::refresh();

        return self::RESTORED;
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
     * FileTree::replace() for a restore, which must not stop half way: the request keeps running. When it fails, the
     * backup and the pending entry stay, so a later request tries again (at most once an hour); the first failure is
     * logged and shown on the row with where the backup is.
     *
     * @param array<string, mixed> $entry
     */
    private function putBack(string $key, array $entry, string $backup, string $folder): bool
    {
        $retryAt = is_int($entry['retry_at'] ?? null) ? $entry['retry_at'] : 0;
        if ($this->env->now() < $retryAt) {
            return false;
        }
        FileTree::uninterrupted(self::RESTORE_SECONDS);
        if (FileTree::replace($backup, $folder)) {
            return true;
        }
        $tag = is_string($entry['tag'] ?? null) ? $entry['tag'] : '';
        if (0 === $retryAt) {
            $type = $this->mappings->typeOf($key);
            $this->log->add('restore_failed', $this->mappings->get($key)?->repo->full() ?? '', $tag, 0, $type->value . ' ' . $backup);
            $this->items->setVerification($key, ItemStore::FATAL, $this->env->now(), $tag, ItemStore::RESTORE_FAILED . ':' . $backup);
        }
        $attempts = (is_int($entry['attempts'] ?? null) ? $entry['attempts'] : 0) + 1;
        // After the last try the entry and its backup stay for the owner (the row says where), nothing is tried again.
        $retryAt = $attempts < self::MAX_ATTEMPTS ? $this->env->now() + self::RETRY_AFTER : PHP_INT_MAX;
        $this->pending->add($key, ['retry_at' => $retryAt, 'attempts' => $attempts] + $entry);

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
     */
    private function decide(string $key, array $entry, array $verdict): void
    {
        $mapping = $this->mappings->get($key);
        $type = $this->mappings->typeOf($key);
        $repo = null === $mapping ? '' : $mapping->repo->full();
        $tag = is_string($entry['tag'] ?? null) ? $entry['tag'] : '';
        $sha = is_string($entry['sha'] ?? null) ? $entry['sha'] : '';
        $backup = is_string($entry['backup'] ?? null) ? $entry['backup'] : '';
        $canRestore = '' !== $backup && is_dir($backup) && true === ($entry['baseline'] ?? false);
        if ('fatal' === $verdict['state'] && $canRestore && null !== $mapping) {
            $folder = $this->folderOf($key, $type);
            $restored = '' !== $folder && $this->putBack($key, $entry, $backup, $folder);
            if (! $restored && '' !== $folder) {
                // The backup and the entry stay for the next try; nothing below may delete them.
                return;
            }
            if ($restored) {
                self::invalidateOpcache($folder);
                $record = is_array($entry['record'] ?? null) ? InstallRecord::fromArray($entry['record']) : null;
                $this->mappings->restore($key, $record, true === ($entry['frozen'] ?? false));
                $this->items->setFailed($key, $tag, $sha);
                $this->items->setVerification($key, ItemStore::ROLLED_BACK, $this->env->now(), $tag, $verdict['detail']);
                $this->rolledBack = true;
                $this->log->add('auto_rollback', $repo, $tag, 0, trim($type->value . ' ' . $verdict['detail']));
                $this->pending->remove($key);
                UpdateTransient::refresh();
                return;
            }
        }
        if ('pass' === $verdict['state']) {
            $this->items->clearVerification($key);
        } elseif ('fatal' === $verdict['state'] && true === ($entry['baseline'] ?? false)) {
            // The site worked before and fails now, but no backup to restore (an FTP/SSH filesystem, spec D21, or a
            // copy that failed): the row says so and offers the manual rollback; nothing is restored. A site that
            // already failed before the update stays "not verified" (the fatal is not this version's).
            $this->items->setVerification($key, ItemStore::FATAL, $this->env->now(), $tag, $verdict['detail']);
            $this->log->add('fatal_no_rollback', $repo, $tag, 0, trim($type->value . ' ' . $verdict['detail']));
        } else {
            $this->items->setVerification($key, ItemStore::NOT_VERIFIED, $this->env->now(), $tag, '', $verdict['skipped']);
            $this->log->add('not_verified', $repo, $tag, 0, $type->value);
        }
        FileTree::deleteBackup($backup);
        $this->pending->remove($key);
    }

    /** The installed folder of an item: wp-content/plugins/<folder> or the theme's directory. */
    private function folderOf(string $key, PackageType $type): string
    {
        if (PackageType::Plugin === $type) {
            return WP_PLUGIN_DIR . '/' . $type->folder($key);
        }

        return get_theme_root($key) . '/' . $key;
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
