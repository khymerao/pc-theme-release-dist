<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Domain\Package;

/**
 * Read access to the installed themes (wp_get_theme / wp_get_themes).
 */
final class Themes
{
    public function exists(string $stylesheet): bool
    {
        return '' !== $stylesheet && wp_get_theme($stylesheet)->exists();
    }

    /** @return array<string, string> Installed stylesheet → display name. */
    public function installed(): array
    {
        $list = [];
        foreach (wp_get_themes() as $stylesheet => $theme) {
            $list[(string) $stylesheet] = (string) $theme->get('Name');
        }

        return $list;
    }

    public function version(string $stylesheet): string
    {
        return (string) wp_get_theme($stylesheet)->get('Version');
    }

    public function name(string $stylesheet): string
    {
        return (string) wp_get_theme($stylesheet)->get('Name');
    }

    /**
     * Whether the theme's folder is on disk but its style.css is missing or has no Theme Name: an update that was
     * stopped while copying leaves it so, and WordPress then reports the folder name as the theme's name.
     */
    public function damaged(string $stylesheet): bool
    {
        if ('' === $stylesheet) {
            return false;
        }
        $dir = get_theme_root($stylesheet) . '/' . $stylesheet;
        if (! is_dir($dir)) {
            return false;
        }
        $file = $dir . '/style.css';
        if (! is_readable($file)) {
            return true;
        }
        $data = get_file_data($file, ['name' => 'Theme Name']);

        return '' === trim((string) ($data['name'] ?? ''));
    }

    public function textDomain(string $stylesheet): string
    {
        return (string) wp_get_theme($stylesheet)->get('TextDomain');
    }

    /** True when Git Updater is active and manages this theme (spec call 19). */
    public function managedByGitUpdater(string $stylesheet): bool
    {
        if (! Plugins::gitUpdaterActive()) {
            return false;
        }
        $file = wp_get_theme($stylesheet)->get_stylesheet_directory() . '/style.css';
        if (! is_readable($file)) {
            return false;
        }
        $headers = get_file_data($file, ['uri' => 'GitHub Theme URI']);

        return '' !== trim((string) ($headers['uri'] ?? ''));
    }
}
