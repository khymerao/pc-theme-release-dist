<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Domain\Package;

use ProCoders\ThemeRelease\Core\Support\PackageType;

/**
 * A tag the strict version check refused (strict version check spec C5): its commit and the Version (style.css or the
 * plugin's main file) the package carried. Also the one source of the refusal's message and log detail, for both types. The tag is not offered again while it still names this commit and strict mode stays on.
 */
final readonly class VersionRefusal
{
    /** Longest style.css Version kept for display, storage and the log (the header is repository text). */
    public const int VERSION_MAX = 64;

    public function __construct(
        public string $tag,
        public string $sha,
        public string $version,
    ) {
    }

    /** The style.css Version as it may be shown, stored or logged: `[A-Za-z0-9._+-]`, at most VERSION_MAX characters. */
    public static function cleanVersion(string $version): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9._+-]/', '', $version), 0, self::VERSION_MAX);
    }

    /**
     * The log detail of a mismatch: where the Version came from and what it said ("style.css 1.5.6",
     * "plugin main file no Version").
     */
    public static function detail(PackageType $type, string $version): string
    {
        $clean = self::cleanVersion($version);
        $source = PackageType::Plugin === $type ? 'plugin main file' : 'style.css';

        return $source . ' ' . ('' === $clean ? 'no Version' : $clean);
    }

    /** The strict version check's refusal, as the upgrader screen shows it. */
    public static function message(PackageType $type, string $version, string $tag): string
    {
        $clean = self::cleanVersion($version);
        $shown = '' === $clean ? __('(none)', 'pc-theme-release') : $clean;
        if (PackageType::Plugin === $type) {
            return sprintf(
                /* translators: 1: Version header of the plugin's main file, 2: tag, e.g. v1.5.1 */
                __('Strict version check: the plugin\'s main file says Version %1$s, but the tag is %2$s, so nothing was installed. To install it anyway, turn off Strict version check under ProCoders Release → GitHub.', 'pc-theme-release'),
                $shown,
                $tag
            );
        }

        return sprintf(
            /* translators: 1: style.css Version, 2: tag, e.g. v1.5.1 */
            __('Strict version check: style.css says Version %1$s, but the tag is %2$s, so nothing was installed. To install it anyway, turn off Strict version check under ProCoders Release → GitHub.', 'pc-theme-release'),
            $shown,
            $tag
        );
    }

    /** @return array{tag: string, sha: string, version: string} */
    public function toArray(): array
    {
        return ['tag' => $this->tag, 'sha' => $this->sha, 'version' => $this->version];
    }

    /** A stored refusal, or null when it is malformed (the mapping itself is kept). */
    public static function fromArray(mixed $data): ?self
    {
        if (! is_array($data)) {
            return null;
        }
        $tag = $data['tag'] ?? null;
        $sha = $data['sha'] ?? null;
        $version = $data['version'] ?? null;
        if (! is_string($tag) || '' === $tag || ! is_string($sha) || 1 !== preg_match('/^[0-9a-f]{40}$/', $sha) || ! is_string($version)) {
            return null;
        }

        return new self($tag, $sha, self::cleanVersion($version));
    }
}
