<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Domain\Package;

use ProCoders\ThemeRelease\Core\GitHub\RepoName;
use ProCoders\ThemeRelease\Core\Support\Keys;
use ProCoders\ThemeRelease\Core\Support\Storage;
use ProCoders\ThemeRelease\Core\Support\ValidationError;
use ProCoders\ThemeRelease\Core\Support\PackageType;

/**
 * Theme ↔ repository and plugin ↔ repository pairs, keyed by stylesheet or basename (never by display name). Themes
 * stay in the 1.7.x option, plugins have their own (plan R9): 1.7.x code reads and rewrites only the theme option.
 */
final class MappingRepository
{
    public function __construct(private readonly Storage $storage, private readonly Themes $themes, private readonly Plugins $plugins)
    {
    }

    /** @return array<string, Mapping> Themes first, then plugins; a key never collides (PackageType). */
    public function all(): array
    {
        return $this->ofType(PackageType::Theme) + $this->ofType(PackageType::Plugin);
    }

    /** @return array<string, Mapping> */
    public function ofType(PackageType $type): array
    {
        $mappings = [];
        foreach ($this->storage->getArray(self::option($type)) as $key => $data) {
            $mapping = is_array($data) ? self::hydrate((string) $key, $data, $type) : null;
            if (null !== $mapping) {
                $mappings[$mapping->key] = $mapping;
            }
        }

        return $mappings;
    }

    /** The option that holds mappings of this type. */
    public static function option(PackageType $type): string
    {
        return PackageType::Plugin === $type ? Keys::PLUGINS : Keys::THEMES;
    }

    public function get(string $key): ?Mapping
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * The item as stored now, read past this request's option cache: what a write starts from. An update request
     * reads the mappings when it starts and writes its record minutes later; a mapping added, moved or changed
     * meanwhile by another request must not be written back as it was (fable review 2026-12-15 #2).
     */
    private function fresh(string $key): ?Mapping
    {
        $type = $this->typeOf($key);
        $data = $this->storage->freshArray(self::option($type))[$key] ?? null;

        return is_array($data) ? self::hydrate($key, $data, $type) : null;
    }

    /**
     * The type of the item a request names: its mapping's; a key no mapping holds (removed meanwhile) is judged by its
     * form, so a plugin key is never treated as a theme. The one place of this fallback (review 2, C6).
     */
    public function typeOf(string $key): PackageType
    {
        return $this->get($key)->type ?? PackageType::ofKey($key);
    }

    /** @throws ValidationError "mapping_gone" when the item is not managed (any more). */
    public function require(string $key): Mapping
    {
        return $this->get($key) ?? throw new ValidationError('mapping_gone');
    }

    public function findByRepo(RepoName $repo): ?Mapping
    {
        foreach ($this->all() as $mapping) {
            if ($mapping->repo->equals($repo)) {
                return $mapping;
            }
        }

        return null;
    }

    /**
     * A plugin basename `folder/main.php`: exactly one "/", a safe folder (isSafeStylesheet) and a safe file name
     * ending in .php, at most 200 bytes in all. Core deletes the folder by this name on update (audit S2).
     */
    public static function isSafeBasename(string $basename): bool
    {
        $parts = explode('/', $basename);

        return 2 === count($parts)
            && strlen($basename) <= 200
            && self::isSafeStylesheet($parts[0])
            && self::isSafeStylesheet($parts[1])
            && str_ends_with(strtolower($parts[1]), '.php')
            && '.php' !== strtolower($parts[1]);
    }

    /**
     * A plain theme directory name: no path separator, no leading dot (so never "." or ".."), no control
     * character. Core deletes the old theme directory by this name on update or rollback (audit S2).
     * Dots inside a name ("a..b") are an ordinary directory name.
     */
    public static function isSafeStylesheet(string $stylesheet): bool
    {
        return '' !== $stylesheet
            && strlen($stylesheet) <= 200
            && '.' !== $stylesheet[0]
            && 1 !== preg_match('#[/\\\\\x00-\x1F\x7F]#', $stylesheet);
    }

    public function findByRepoId(int $repoId): ?Mapping
    {
        foreach ($this->all() as $mapping) {
            if ($repoId === $mapping->repoId) {
                return $mapping;
            }
        }

        return null;
    }

    /** Stores the repository's GitHub id (trust on first use); never overwrites one already stored. */
    public function setRepoId(string $key, int $repoId): void
    {
        $mapping = $this->fresh($key);
        if (null !== $mapping && null === $mapping->repoId) {
            $this->save($mapping->withRepoId($repoId));
        }
    }

    /**
     * Every managed item's key → owner/repo, themes and plugins (the shared webhook secret is in use while one of them
     * has no secret of its own).
     *
     * @return array<string, string>
     */
    public function repoNames(): array
    {
        $names = [];
        foreach ($this->all() as $key => $mapping) {
            $names[(string) $key] = $mapping->repo->full();
        }

        return $names;
    }

    /**
     * @param (callable(RepoName): ?int)|null $identify Runs after every other check and before the save:
     *        the repository's id (null: not known yet), or a ValidationError (a public repository).
     *
     * @throws ValidationError
     */
    public function add(string $stylesheet, string $repo, BranchOverrides $branches, ?callable $identify = null): Mapping
    {
        // Only a key of wp_get_themes(): wp_get_theme() also "finds" paths such as ../uploads.
        if (! self::isSafeStylesheet($stylesheet) || ! array_key_exists($stylesheet, $this->themes->installed())) {
            throw new ValidationError('theme_not_installed');
        }

        return $this->addChecked($stylesheet, PackageType::Theme, $repo, $branches, $identify, 'theme_already_mapped');
    }

    /**
     * Adopts an installed plugin (spec D6, C7, C10): a manageable basename, not managed by another updater (R7).
     *
     * @param (callable(RepoName): ?int)|null $identify As in add().
     *
     * @throws ValidationError
     */
    public function addPlugin(string $basename, string $repo, BranchOverrides $branches, ?callable $identify = null): Mapping
    {
        if (! self::isSafeBasename($basename) || ! array_key_exists($basename, $this->plugins->installed())) {
            throw new ValidationError('plugin_not_installed');
        }
        $name = RepoName::fromInput($repo);
        if (null !== $this->get($basename)) {
            throw new ValidationError('plugin_already_mapped');
        }
        $other = $this->plugins->otherUpdater($basename, $name->full());
        if (null !== $other) {
            throw new ValidationError('plugin_' . $other);
        }

        return $this->addChecked($basename, PackageType::Plugin, $repo, $branches, $identify, 'plugin_already_mapped');
    }

    /**
     * The checks every new mapping passes, then the save: a valid repository and branches (BranchOverrides::fromInput()),
     * the key and the repository
     * not mapped yet (one repository, one mapping, whatever the type: R13).
     *
     * @param (callable(RepoName): ?int)|null $identify
     *
     * @throws ValidationError
     */
    private function addChecked(string $key, PackageType $type, string $repo, BranchOverrides $branches, ?callable $identify, string $alreadyMapped): Mapping
    {
        $name = RepoName::fromInput($repo);
        if (null !== $this->get($key)) {
            throw new ValidationError($alreadyMapped);
        }
        if (null !== $this->findByRepo($name)) {
            throw new ValidationError('repo_already_mapped');
        }
        $mapping = new Mapping($key, $name, $branches, null, false, null === $identify ? null : $identify($name), null, $type);
        $this->save($mapping);

        return $mapping;
    }

    /**
     * Whether a managed theme can move to another installed theme folder (moveTheme()): it is still managed, the
     * target is another installed theme that no mapping holds.
     *
     * @throws ValidationError mapping_gone, theme_not_installed, theme_already_mapped
     */
    public function requireMovable(string $from, string $to): Mapping
    {
        $mapping = $this->get($from);
        if (null === $mapping || PackageType::Theme !== $mapping->type) {
            throw new ValidationError('mapping_gone');
        }
        if (! self::isSafeStylesheet($to) || ! array_key_exists($to, $this->themes->installed())) {
            throw new ValidationError('theme_not_installed');
        }
        if ($from === $to || null !== $this->get($to)) {
            throw new ValidationError('theme_already_mapped');
        }

        return $mapping;
    }

    /**
     * Moves a managed theme to another installed theme folder (the site was switched to a copy installed by hand): the
     * repository, its id, the branches and the refused tag stay; the install record and the freeze do not, they
     * described the old folder's files. One write of the option, so the repository is never unmapped in between.
     *
     * @throws ValidationError As requireMovable().
     */
    public function moveTheme(string $from, string $to): Mapping
    {
        $mapping = $this->requireMovable($from, $to);
        $moved = new Mapping($to, $mapping->repo, $mapping->branches, null, false, $mapping->repoId, $mapping->refusal, PackageType::Theme);
        $option = self::option(PackageType::Theme);
        $raw = $this->storage->freshArray($option);
        unset($raw[$from]);
        $raw[$to] = $moved->toArray();
        $this->storage->set($option, $raw, false);

        return $moved;
    }

    /**
     * Stores new branch fields for a mapped item (the edit view): the rest of the mapping is kept as stored.
     *
     * @throws ValidationError mapping_gone
     */
    public function saveBranches(string $key, BranchOverrides $branches): Mapping
    {
        $mapping = $this->fresh($key) ?? throw new ValidationError('mapping_gone');
        $updated = $mapping->withBranches($branches);
        $this->save($updated);

        return $updated;
    }

    public function save(Mapping $mapping): void
    {
        $option = self::option($mapping->type);
        $raw = $this->storage->freshArray($option);
        $raw[$mapping->key] = $mapping->toArray();
        $this->storage->set($option, $raw, false);
    }

    /** Stores what was installed; a rollback also freezes the theme, an update or switch leaves it unfrozen. */
    public function recordInstall(string $key, InstallRecord $record, bool $frozen): void
    {
        $mapping = $this->fresh($key);
        if (null !== $mapping) {
            $this->save($mapping->withRecord($record, $frozen));
        }
    }

    /**
     * Stores the strict version check's refusal of a tag; true when it is new (another tag or commit than the one
     * stored), so the caller logs each refused commit once (strict version check spec C5).
     */
    public function recordRefusal(string $key, VersionRefusal $refusal): bool
    {
        $mapping = $this->fresh($key);
        if (null === $mapping) {
            return false;
        }
        $stored = $mapping->refusal;
        if (null !== $stored && $stored->tag === $refusal->tag && $stored->sha === $refusal->sha) {
            return false;
        }
        $this->save($mapping->withRefusal($refusal));

        return true;
    }

    /** Forgets every refusal (strict mode turned off: the tags are offered again at once). */
    public function clearRefusals(): void
    {
        foreach ($this->all() as $mapping) {
            if (null !== $mapping->refusal) {
                $this->save($mapping->withRefusal(null));
            }
        }
    }

    /** After an automatic rollback (spec D9): the record and frozen flag exactly as they were before the run. */
    public function restore(string $key, ?InstallRecord $record, bool $frozen): void
    {
        $mapping = $this->fresh($key);
        if (null === $mapping) {
            return;
        }
        $this->save(new Mapping($mapping->key, $mapping->repo, $mapping->branches, $record, $frozen, $mapping->repoId, $mapping->refusal, $mapping->type));
    }

    public function setFrozen(string $key, bool $frozen): void
    {
        $mapping = $this->fresh($key);
        if (null !== $mapping) {
            $this->save($mapping->withFrozen($frozen));
        }
    }

    /**
     * Removes stored pairs that all() ignores (unsafe key, invalid repository) and returns their keys, so the caller
     * can report each one once. Each type is checked in its own option, by its own key rule.
     *
     * @return list<string>
     */
    public function dropInvalid(): array
    {
        $dropped = [];
        foreach (PackageType::cases() as $type) {
            $option = self::option($type);
            $raw = $this->storage->get($option, []);
            if (! is_array($raw)) {
                continue;
            }
            $before = count($dropped);
            foreach ($raw as $key => $data) {
                if (! is_array($data) || null === self::hydrate((string) $key, $data, $type)) {
                    $dropped[] = (string) $key;
                    unset($raw[$key]);
                }
            }
            if (count($dropped) > $before) {
                $this->storage->set($option, $raw, false);
            }
        }

        return $dropped;
    }

    /** Removes the pair with its record and freeze flag; theme and plugin files are not touched. */
    public function remove(string $key): ?Mapping
    {
        $mapping = $this->fresh($key);
        $option = self::option(PackageType::ofKey($key));
        $raw = $this->storage->freshArray($option);
        if (isset($raw[$key])) {
            unset($raw[$key]);
            $this->storage->set($option, $raw, false);
        }

        return $mapping;
    }

    /** @param array<mixed> $data */
    private static function hydrate(string $key, array $data, PackageType $type): ?Mapping
    {
        // The shape only: a mapping of an item that is missing on disk right now is kept (status "missing").
        $valid = PackageType::Plugin === $type ? self::isSafeBasename($key) : self::isSafeStylesheet($key);
        if (! $valid) {
            return null;
        }
        try {
            $repo = RepoName::fromString(is_string($data['repo'] ?? null) ? $data['repo'] : '');
        } catch (ValidationError) {
            return null;
        }
        $record = is_array($data['record'] ?? null) ? InstallRecord::fromArray($data['record']) : null;

        return new Mapping(
            $key,
            $repo,
            BranchOverrides::fromStored($data),
            $record,
            true === ($data['frozen'] ?? false),
            is_int($data['repo_id'] ?? null) && $data['repo_id'] > 0 ? $data['repo_id'] : null,
            VersionRefusal::fromArray($data['refused'] ?? null),
            $type,
        );
    }
}
