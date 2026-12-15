<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Core\Support;

/**
 * The plugin's own folder-tree operations: the backup it takes before a verified update, putting it back, and deleting
 * it (Verifier, removal of an item, uninstall). Backups are taken only on a direct filesystem (spec D21), so this works
 * on the local filesystem; a link is never followed: it is copied as a link and deleted as a link.
 *
 * A backup lives next to the item's folder, as a hidden folder (WordPress lists no theme or plugin whose folder starts
 * with "."): on the same disk by construction, so taking it is one rename of the folder, and every server that shares
 * the themes or plugins disk sees it (OX, 2026-12-15: themes on EFS, wp-content itself per server). Up to 1.7.15 backups
 * were copies in wp-content/pc-release-backups (and up to 1.7.8 in wp-content/upgrade); those are still read and
 * deleted. A marker file in the same folder says a backup is kept there (anyBackup(), one stat per request).
 */
final class FileTree
{
    /** Every backup folder's name starts with this; nothing else is ever deleted as one. */
    public const string BACKUP_PREFIX = 'pc-release-backup-';

    /** The folder under wp-content that holds the backups; it exists only while one is kept. */
    public const string BACKUP_DIR = 'pc-release-backups';

    /** The folder backups were kept in up to 1.7.8 (core's working folder); still read by uninstall. */
    public const string LEGACY_BACKUP_DIR = 'upgrade';

    /** Marks the folders replace() stages next to the item's folder; WordPress lists no folder starting with ".". */
    private const string STAGED_MARK = '-pc-release-';

    /** Between the item's folder name and the time in a backup's name ("." + folder + this + time). */
    public const string SIBLING_MARK = '.pc-release-backup-';

    /** The file in a themes or plugins folder that says a backup is kept next to it. */
    public const string KEPT_FILE = '.pc-release-backup-kept';

    /** The backup folder of an installed item folder, taken at $now: hidden, next to the folder. */
    public static function backupPath(string $folder, int $now): string
    {
        return dirname($folder) . '/.' . basename($folder) . self::SIBLING_MARK . $now;
    }

    /**
     * The folders item folders (and so backups) live in: the plugins folder and every theme root, extra ones
     * (register_theme_directory()) included.
     *
     * @return list<string>
     */
    public static function itemParents(): array
    {
        global $wp_theme_directories;
        $roots = is_array($wp_theme_directories) ? array_filter($wp_theme_directories, 'is_string') : [];

        return array_values(array_unique(array_merge([WP_PLUGIN_DIR, get_theme_root()], $roots)));
    }

    /**
     * The backup folders kept in $parent (a themes or plugins folder).
     *
     * @return list<string>
     */
    public static function siblings(string $parent): array
    {
        $dirs = glob($parent . '/.*' . self::SIBLING_MARK . '*', GLOB_ONLYDIR);

        return array_values(array_filter(false === $dirs ? [] : $dirs, [self::class, 'isBackup']));
    }

    /**
     * A path of WordPress's filesystem (an FTP or SSH root) as a local path PHP's own file functions can read: core's
     * own translation (class-plugin-upgrader.php). Unknown: the path as it is.
     */
    public static function localPath(string $path, ?\WP_Filesystem_Base $filesystem): string
    {
        $contentDir = null === $filesystem ? false : $filesystem->wp_content_dir();
        if (! is_string($contentDir) || '' === $contentDir) {
            return $path;
        }

        return str_replace($contentDir, trailingslashit(WP_CONTENT_DIR), $path);
    }

    /** When the backup was taken: the time its name ends with (backupPath()); 0 when the name has none. */
    public static function takenAt(string $dir): int
    {
        $suffix = substr((string) strrchr(basename($dir), '-'), 1);

        return ctype_digit($suffix) ? (int) $suffix : 0;
    }

    /** Whether $dir is one of the plugin's backup folders (by its name): a hidden one next to the item, or an old copy. */
    public static function isBackup(string $dir): bool
    {
        if ('' === $dir) {
            return false;
        }
        if (1 === preg_match('/^\..+' . preg_quote(self::SIBLING_MARK, '/') . '\d+$/', basename($dir))) {
            return true;
        }

        return str_starts_with(basename($dir), self::BACKUP_PREFIX) && str_contains($dir, '/' . self::BACKUP_PREFIX);
    }

    /**
     * Whether any backup is kept: the old folder under $contentDir, or the marker in one of $parents (the plugins
     * folder, the theme root). A few stats, cheap enough for every request.
     *
     * @param list<string> $parents
     */
    public static function anyBackup(string $contentDir, array $parents = []): bool
    {
        foreach ($parents as $parent) {
            if (is_file($parent . '/' . self::KEPT_FILE)) {
                return true;
            }
        }

        return is_dir($contentDir . '/' . self::BACKUP_DIR);
    }

    /**
     * Takes the backup of $folder at $backup: the backup folder is created closed to the web, and a copy that fails
     * part way is deleted, so no partial backup is ever left or taken for a whole one. False when it failed.
     */
    public static function backup(string $folder, string $backup): bool
    {
        if (! self::backupParent($backup)) {
            return false;
        }
        self::markKept($backup);
        if (self::copy($folder, $backup)) {
            return true;
        }
        self::deleteBackup($backup);

        return false;
    }

    /**
     * Takes the backup of $folder by moving the folder itself to $backup: one rename, however many files, when both
     * are on one disk (wp-content). On a shared network disk (EFS, NFS) a copy of a theme's thousands of files takes
     * as long as core's own copy of the new version. False when the folder could not move; it is then where it was.
     */
    public static function moveAside(string $folder, string $backup): bool
    {
        if (! is_dir($folder) || is_link($folder) || ! self::backupParent($backup)) {
            return false;
        }
        self::markKept($backup);
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a refused rename falls back to a copy (the caller).
        if (@rename($folder, $backup)) {
            return true;
        }
        self::unmarkKept(dirname($backup));

        return false;
    }

    /** The folder a backup goes in: the item's own parent, or the old backups folder (created closed to the web). */
    private static function backupParent(string $backup): bool
    {
        $parent = dirname($backup);
        if (self::BACKUP_DIR !== basename($parent)) {
            return is_dir($parent);
        }
        if (! is_dir($parent) && ! mkdir($parent, 0755, true)) {
            return false;
        }
        if (! is_file($parent . '/index.php')) {
            file_put_contents($parent . '/index.php', "<?php\n// Silence is golden.\n");
        }
        if (! is_file($parent . '/.htaccess')) {
            file_put_contents($parent . '/.htaccess', "Require all denied\nDeny from all\n");
        }

        return true;
    }

    /** A hidden backup next to the item: the marker in its folder says one is kept there (anyBackup()). */
    private static function markKept(string $backup): void
    {
        $parent = dirname($backup);
        if (self::BACKUP_DIR !== basename($parent) && ! is_file($parent . '/' . self::KEPT_FILE)) {
            // A warning here would end up in an AJAX update's JSON answer; without the marker only the early restore
            // of a killed update waits for the scheduled check.
            @file_put_contents($parent . '/' . self::KEPT_FILE, ''); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see above.
        }
    }

    /** The marker goes once no backup is left next to it. */
    private static function unmarkKept(string $parent): void
    {
        if (is_file($parent . '/' . self::KEPT_FILE) && [] === self::siblings($parent)) {
            unlink($parent . '/' . self::KEPT_FILE);
        }
    }

    /** Deletes a backup folder; any other path is left alone. The backup folder (or the marker) goes once empty. */
    public static function deleteBackup(string $dir): void
    {
        if (! self::isBackup($dir)) {
            return;
        }
        self::delete($dir);
        self::unmarkKept(dirname($dir));
        // 1.7.10 kept a lock file next to each backup.
        if (is_file($dir . '.alive')) {
            unlink($dir . '.alive');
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
     * Puts the backup in place of the installed folder so that, whatever fails, a whole copy is left. Backups and the
     * items' folders both live under wp-content, so two renames in place usually do it: the folder aside, the backup
     * in; nothing is copied, so a worker stopped in between leaves both whole. When a rename is refused (another
     * filesystem, an overlay layer), the backup is copied next to the folder and renamed in; when even the folder cannot
     * be moved aside, it is emptied and the backup copied into it. The backup is deleted only once the folder is back;
     * on failure the folder is put back when it can be and the backup always stays. Folders staged by an earlier attempt
     * that stopped are cleared first (WordPress lists no folder whose name starts with ".").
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
        $aside = $parent . '/' . $base . 'old-' . bin2hex(random_bytes(4));
        $present = is_dir($folder) || is_link($folder);
        if ($present && ! @rename($folder, $aside)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a refused rename has a fallback below.
            // The folder cannot move: empty it and copy the backup in; the backup stays until that copy is whole.
            self::delete($folder);
            if (! self::copy($backup, $folder)) {
                return false;
            }
            self::deleteBackup($backup);

            return true;
        }
        if (! @rename($backup, $folder) && ! self::copyIn($backup, $folder, $parent . '/' . $base . 'restore-' . bin2hex(random_bytes(4)))) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a refused rename falls back to a copy.
            if ($present) {
                rename($aside, $folder);
            }
            return false;
        }
        if ($present) {
            is_link($aside) ? unlink($aside) : self::delete($aside);
        }
        // Gone when it was renamed in; a copied backup goes now. Either way the backup folder goes once empty.
        self::deleteBackup($backup);

        return true;
    }

    /** Copies $backup to $staged next to the folder, then renames it in; nothing is left behind on failure. */
    private static function copyIn(string $backup, string $folder, string $staged): bool
    {
        if (self::copy($backup, $staged) && rename($staged, $folder)) {
            return true;
        }
        self::delete($staged);

        return false;
    }

    private static function keepMode(string $from, string $to): void
    {
        $mode = fileperms($from);
        if (false !== $mode) {
            chmod($to, $mode & 0777);
        }
    }
}
