<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Update;

use ProCoders\ThemeRelease\Core\Support\PackageType;

/**
 * Core's upgrader machinery: Theme_Upgrader, the WP_Upgrader option lock and WP_Filesystem on the
 * unpacked package. The boundary the install flow is tested against.
 */
interface CoreUpgrader
{
    /**
     * Runs core's upgrader for one item under the given screen heading; true on success. A theme (stylesheet) goes
     * through Theme_Upgrader::upgrade(), a plugin (basename "folder/file.php") through Plugin_Upgrader::bulk_upgrade(),
     * which keeps its activation untouched (spec D18).
     */
    public function upgrade(string $key, PackageType $type, string $title): bool|\WP_Error;

    /**
     * The Update now dialog's run (owner, 2026-12-18): core's single Theme_Upgrader::upgrade() or
     * Plugin_Upgrader::upgrade() of one item, with a skin that prints nothing and hands every line it would print to
     * $onMessage. Its return value is not the result (the install record and the check are); a WP_Error carries the
     * reason core stopped with.
     *
     * @param \Closure(string): void $onMessage
     */
    public function updateQuietly(string $key, PackageType $type, \Closure $onMessage): bool|\WP_Error;

    /** Whether the upgrader lock is held and younger than its lifetime, compared as core's create_lock() does. */
    public function lockAlive(int $now): bool;

    /** Runs core's Plugin_Upgrader::install() for a package not installed yet (left inactive); true on success. */
    public function installPlugin(string $package, string $title): bool|\WP_Error;

    /** Takes the plugin's upgrader lock; false when another run holds it. */
    public function acquireLock(): bool;

    public function releaseLock(): void;

    /**
     * Starts the held lock's lifetime again: a bulk run that installs several items may run longer than the lock
     * lasts, and another request must not take it meanwhile (fable review 2026-12-15 #1).
     */
    public function refreshLock(int $now): void;

    /**
     * Keeps this request running while files change: a closed browser connection (a proxy's timeout) no longer stops
     * PHP at its next output, and the time limit is raised to the lock's lifetime, never lowered (0, none, stays).
     */
    public function keepRunning(): void;

    /** Adds a line to the update screen core shows while it runs (its skin's progress lines); escaped here. */
    public function feedback(mixed $upgrader, string $text): void;

    /** @return list<string> Entry names directly inside $dir (no "." / ".."). */
    public function children(string $dir): array;

    public function isDir(string $path): bool;

    public function isFile(string $path): bool;

    /** @return array{name: string, text_domain: string, version: string} */
    public function themeHeaders(string $styleCss): array;

    /** @return array{name: string, version: string} The Plugin Name and Version headers of a plugin's main file. */
    public function pluginHeaders(string $mainFile): array;

    public function move(string $from, string $to): bool;

    /**
     * Ends the maintenance mode core's Theme_Upgrader started for the active theme (`upgrader_pre_install`) when
     * the plugin refuses its package in `upgrader_source_selection`: core only lifts it on `upgrader_post_install`,
     * which a refusal never reaches. A bulk run lifts it itself, so only a single run of the active theme is touched.
     */
    public function endMaintenance(mixed $upgrader, string $stylesheet): void;

    /**
     * Turns maintenance mode on for a single update of the active theme's parent: core turns it on only for the
     * active stylesheet (Theme_Upgrader::current_before()), so while the parent's folder is deleted and copied,
     * visitors would run its half-written files and opening Appearance → Themes would switch the site to the default
     * theme (validate_current_theme()). A bulk run has it on already. True when it was turned on here.
     */
    public function startParentMaintenance(mixed $upgrader, string $stylesheet): bool;

    /** Ends the maintenance mode startParentMaintenance() turned on. */
    public function stopMaintenance(mixed $upgrader): void;

    /**
     * Deletes core's working directory of an unpacked package (`wp-content/upgrade/<name>`) after the plugin refused
     * it: core lifts it only after a successful copy. A path outside the upgrade folder is never touched.
     */
    public function deleteWorkingDir(string $remoteSource): void;
}
