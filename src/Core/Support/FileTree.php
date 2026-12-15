<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Core\Support;

/**
 * The plugin's own folder-tree operations: the backup it takes before a verified update, putting it back, and deleting
 * it (Verifier, removal of an item, uninstall). Backups are taken only on a direct filesystem (spec D21), so this works
 * on the local filesystem; a link is never followed: it is copied as a link and deleted as a link.
 *
 * Backups live in wp-content/pc-release-backups, not in wp-content/upgrade: core empties that folder before it unpacks
 * any package, so another update running meanwhile would wipe a backup that is still needed (fable review, 2026-12-15).
 */
final class FileTree
{
    /** Every backup folder's name starts with this; nothing else is ever deleted as one. */
    public const string BACKUP_PREFIX = 'pc-release-backup-';

    /** The folder under wp-content that holds the backups; it exists only while one is kept. */
    public const string BACKUP_DIR = 'pc-release-backups';

    /** The folder backups were kept in up to 1.7.8 (core's working folder); still read by uninstall. */
    public const string LEGACY_BACKUP_DIR = 'upgrade';

    /** The suffix of the file a running update holds locked next to its backup (alive()). */
    private const string ALIVE_SUFFIX = '.alive';

    /** Marks the folders replace() stages next to the item's folder; WordPress lists no folder starting with ".". */
    private const string STAGED_MARK = '-pc-release-';

    /** @var array<string, resource> backup => the open, locked alive file of this request */
    private static array $held = [];

    /** The backup folder of an installed item folder, taken at $now. */
    public static function backupPath(string $contentDir, string $folder, int $now): string
    {
        return $contentDir . '/' . self::BACKUP_DIR . '/' . self::BACKUP_PREFIX . basename($folder) . '-' . $now;
    }

    /** Whether $dir is one of the plugin's backup folders (by its name). */
    public static function isBackup(string $dir): bool
    {
        return '' !== $dir && str_starts_with(basename($dir), self::BACKUP_PREFIX) && str_contains($dir, '/' . self::BACKUP_PREFIX);
    }

    /** Whether any backup is kept under $contentDir: one stat, cheap enough for every request. */
    public static function anyBackup(string $contentDir): bool
    {
        return is_dir($contentDir . '/' . self::BACKUP_DIR);
    }

    /**
     * Takes the backup of $folder at $backup: the backup folder is created closed to the web, and a copy that fails
     * part way is deleted, so no partial backup is ever left or taken for a whole one. False when it failed.
     */
    public static function backup(string $folder, string $backup): bool
    {
        $parent = dirname($backup);
        if (! is_dir($parent) && ! mkdir($parent, 0755, true)) {
            return false;
        }
        // Closed to the web: the copies hold theme and plugin PHP files.
        if (! is_file($parent . '/index.php')) {
            file_put_contents($parent . '/index.php', "<?php\n// Silence is golden.\n");
        }
        if (! is_file($parent . '/.htaccess')) {
            file_put_contents($parent . '/.htaccess', "Require all denied\nDeny from all\n");
        }
        if (self::copy($folder, $backup)) {
            return true;
        }
        self::deleteBackup($backup);

        return false;
    }

    /** Deletes a backup folder and its alive file; any other path is left alone. The backup folder goes once empty. */
    public static function deleteBackup(string $dir): void
    {
        if (! self::isBackup($dir)) {
            return;
        }
        self::delete($dir);
        $alive = $dir . self::ALIVE_SUFFIX;
        if (isset(self::$held[$dir])) {
            fclose(self::$held[$dir]);
            unset(self::$held[$dir]);
        }
        if (is_file($alive)) {
            unlink($alive);
        }
        $parent = dirname($dir);
        if (self::BACKUP_DIR !== basename($parent) || ! is_dir($parent)) {
            return;
        }
        $left = array_diff((array) scandir($parent), ['.', '..', 'index.php', '.htaccess']);
        if ([] === $left) {
            foreach (['index.php', '.htaccess'] as $file) {
                if (is_file($parent . '/' . $file)) {
                    unlink($parent . '/' . $file);
                }
            }
            rmdir($parent);
        }
    }

    /**
     * Marks the update that took $backup as running, until this request ends: a file next to the backup, locked. The
     * operating system drops the lock when the PHP worker stops in any way, so alive() tells a slow update from one
     * whose worker was killed.
     */
    public static function holdAlive(string $backup): void
    {
        if (! self::isBackup($backup) || isset(self::$held[$backup])) {
            return;
        }
        $handle = fopen($backup . self::ALIVE_SUFFIX, 'c');
        if (false === $handle) {
            return;
        }
        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return;
        }
        self::$held[$backup] = $handle;
    }

    /**
     * Whether the update that took $backup is still running in another request: its alive file is locked. False when
     * there is no alive file or it can be locked (the worker stopped). A filesystem without locks says false, so the
     * time rule alone decides there, as before.
     */
    public static function alive(string $backup): bool
    {
        if (isset(self::$held[$backup])) {
            return true;
        }
        $file = $backup . self::ALIVE_SUFFIX;
        if (! self::isBackup($backup) || ! is_file($file)) {
            return false;
        }
        $handle = fopen($file, 'c');
        if (false === $handle) {
            return false;
        }
        $free = flock($handle, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);

        return ! $free;
    }

    /** Seconds from when $path was last written to $now. */
    public static function age(string $path, int $now): int
    {
        $written = filemtime($path);

        return false === $written ? 0 : $now - $written;
    }

    /**
     * Keeps this request running until the files are in place: a closed browser connection (a proxy's timeout) no
     * longer stops PHP at its next output, and the time limit is raised to $seconds, never lowered (0 is none).
     */
    public static function uninterrupted(int $seconds): void
    {
        ignore_user_abort(true);
        $limit = (int) ini_get('max_execution_time');
        if (function_exists('set_time_limit') && 0 !== $limit && $limit < $seconds) {
            set_time_limit($seconds);
        }
    }

    /**
     * Copies a folder tree; false when the source is not a folder or anything could not be written. Links are copied
     * as links (never followed), and every file and folder keeps its permission bits.
     */
    public static function copy(string $from, string $to): bool
    {
        if (! is_dir($from) || is_link($from) || (! is_dir($to) && ! mkdir($to, 0755, true))) {
            return false;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($items as $item) {
            if (! $item instanceof \SplFileInfo) {
                continue;
            }
            $target = $to . substr($item->getPathname(), strlen($from));
            if ($item->isLink()) {
                $link = readlink($item->getPathname());
                if (false === $link || ! symlink($link, $target)) {
                    return false;
                }
                continue;
            }
            if ($item->isDir()) {
                if (! is_dir($target) && ! mkdir($target, 0755, true)) {
                    return false;
                }
                self::keepMode($item->getPathname(), $target);
                continue;
            }
            if (! copy($item->getPathname(), $target)) {
                return false;
            }
            self::keepMode($item->getPathname(), $target);
        }
        self::keepMode($from, $to);

        return true;
    }

    /** Deletes a folder tree (links are removed, never followed). */
    public static function delete(string $dir): void
    {
        if (! is_dir($dir) || is_link($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            if (! $item instanceof \SplFileInfo) {
                continue;
            }
            if ($item->isDir() && ! $item->isLink()) {
                rmdir($item->getPathname());
                continue;
            }
            unlink($item->getPathname());
        }
        rmdir($dir);
    }

    /**
     * Puts the backup in place of the installed folder, so that whatever fails, a whole copy is left: the backup is
     * first copied next to the folder (a rename from another filesystem can fail half way, a copy fails cleanly), then
     * the folder is renamed aside and the copy renamed in, two renames in one folder; only then are the old folder and
     * the backup deleted. On failure the folder is put back as it was and the backup stays. Copies staged by an
     * earlier attempt that stopped are cleared first.
     */
    public static function replace(string $backup, string $folder): bool
    {
        if (! is_dir($backup) || is_link($backup)) {
            return false;
        }
        $parent = dirname($folder);
        $base = '.' . basename($folder) . self::STAGED_MARK;
        foreach ((array) glob($parent . '/' . $base . '*', GLOB_ONLYDIR) as $stale) {
            self::delete((string) $stale);
        }
        $token = bin2hex(random_bytes(4));
        $staged = $parent . '/' . $base . 'restore-' . $token;
        $aside = $parent . '/' . $base . 'old-' . $token;
        if (! self::copy($backup, $staged)) {
            self::delete($staged);
            return false;
        }
        $had = is_dir($folder) || is_link($folder);
        if ($had && ! rename($folder, $aside)) {
            self::delete($staged);
            return false;
        }
        if (! rename($staged, $folder)) {
            if ($had) {
                rename($aside, $folder);
            }
            self::delete($staged);
            return false;
        }
        if ($had) {
            is_link($aside) ? unlink($aside) : self::delete($aside);
        }
        self::deleteBackup($backup);

        return true;
    }

    private static function keepMode(string $from, string $to): void
    {
        $mode = fileperms($from);
        if (false !== $mode) {
            chmod($to, $mode & 0777);
        }
    }
}
