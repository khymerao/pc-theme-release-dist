<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Core\Support;

/**
 * The plugin's own folder-tree operations: the backup it takes before a verified update, putting it back, and deleting
 * it (Verifier, removal of an item, uninstall). Backups are taken only on a direct filesystem (spec D21), so this works
 * on the local filesystem; a link is never followed: copied links are skipped, deleted links are removed as links.
 */
final class FileTree
{
    /** Every backup folder's name starts with this, under wp-content/upgrade; nothing else is ever deleted as one. */
    public const string BACKUP_PREFIX = 'pc-release-backup-';

    /** The backup folder of an installed item folder, taken at $now. */
    public static function backupPath(string $contentDir, string $folder, int $now): string
    {
        return $contentDir . '/upgrade/' . self::BACKUP_PREFIX . basename($folder) . '-' . $now;
    }

    /** Whether $dir is one of the plugin's backup folders (by its name). */
    public static function isBackup(string $dir): bool
    {
        return '' !== $dir && str_starts_with(basename($dir), self::BACKUP_PREFIX) && str_contains($dir, '/' . self::BACKUP_PREFIX);
    }

    /** Deletes a backup folder; any other path is left alone. */
    public static function deleteBackup(string $dir): void
    {
        if (self::isBackup($dir)) {
            self::delete($dir);
        }
    }

    /** Copies a folder tree; false when the source is not a folder or anything could not be written. */
    public static function copy(string $from, string $to): bool
    {
        if (! is_dir($from) || is_link($from) || (! is_dir($to) && ! mkdir($to, 0755, true))) {
            return false;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($items as $item) {
            if (! $item instanceof \SplFileInfo || $item->isLink()) {
                continue;
            }
            $target = $to . substr($item->getPathname(), strlen($from));
            if ($item->isDir()) {
                if (! is_dir($target) && ! mkdir($target, 0755, true)) {
                    return false;
                }
                continue;
            }
            if (! copy($item->getPathname(), $target)) {
                return false;
            }
        }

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

    /** Puts the backup in place of the installed folder (the backup folder is moved, so it is gone afterwards). */
    public static function replace(string $backup, string $folder): bool
    {
        if (is_dir($folder)) {
            self::delete($folder);
        }

        return rename($backup, $folder);
    }
}
