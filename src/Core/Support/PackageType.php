<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Core\Support;

/**
 * What a mapping manages. The key of a theme is its stylesheet (a plain folder name); the key of a plugin is its
 * basename `folder/main.php`. A stylesheet never holds a "/", a plugin basename always does, so one map can hold both.
 */
enum PackageType: string
{
    case Theme = 'theme';
    case Plugin = 'plugin';

    // The value is also the word the status log and the ciphertext scope use ('theme' or 'plugin').

    /** The type of an item key: a "/" makes it a plugin basename. */
    public static function ofKey(string $key): self
    {
        return str_contains($key, '/') ? self::Plugin : self::Theme;
    }

    /** The folder that holds the item on disk (a plugin's is the basename's directory). */
    public function folder(string $key): string
    {
        return self::Plugin === $this ? dirname($key) : $key;
    }

    /** Core's site transient that offers this type's updates. */
    public function transient(): string
    {
        return self::Plugin === $this ? 'update_plugins' : 'update_themes';
    }

    /** The capability core requires to update this type. */
    public function updateCapability(): string
    {
        return self::Plugin === $this ? 'update_plugins' : 'update_themes';
    }
}
