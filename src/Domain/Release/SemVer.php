<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Domain\Release;

/**
 * SemVer 2.0 with an optional leading "v" or "V", extended to three or more numbers (`v1.0.40.39`). Numbers compare
 * left to right; when one version has more numbers and the rest are equal, it is the newer one (`1.0.40` <
 * `1.0.40.0`), like PHP version_compare(). Build metadata is accepted and ignored for ordering.
 */
final readonly class SemVer
{
    private const string PATTERN = '/^[vV]?((?:0|[1-9]\d*)(?:\.(?:0|[1-9]\d*)){2,})'
        . '(?:-((?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*))*))?'
        . '(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?$/';

    /**
     * @param list<int>    $numbers    three or more
     * @param list<string> $prerelease
     */
    private function __construct(
        public array $numbers,
        public array $prerelease,
    ) {
    }

    public static function parse(string $value): ?self
    {
        if (strlen($value) > 128 || 1 !== preg_match(self::PATTERN, $value, $m, PREG_UNMATCHED_AS_NULL)) {
            return null;
        }
        $pre = null === ($m[2] ?? null) ? [] : explode('.', $m[2]);

        return new self(array_map(intval(...), explode('.', $m[1])), $pre);
    }

    /**
     * Whether the style.css Version of a package is the version its tag names (strict version check spec C2): equal by
     * SemVer precedence (build metadata ignored, leading "v" accepted), or the numeric core of a pre-release tag
     * (`v1.6.0-rc.3` with `1.6.0`, one commit tagged for both channels). A Version that does not parse is compared
     * as a string with the tag without its "v". An empty Version never matches.
     */
    public static function matchesTag(string $tag, string $version): bool
    {
        if ('' === $version) {
            return false;
        }
        $tagVersion = self::parse($tag);
        $styleVersion = self::parse($version);
        if (null === $tagVersion || null === $styleVersion) {
            $bare = 1 === preg_match('/^[vV]/', $tag) ? substr($tag, 1) : $tag;

            return $bare === $version;
        }
        if (0 === $tagVersion->compare($styleVersion)) {
            return true;
        }

        return $tagVersion->isPrerelease()
            && ! $styleVersion->isPrerelease()
            && 0 === (new self($tagVersion->numbers, []))->compare($styleVersion);
    }

    /**
     * A tag name that starts like a version (`v1.2`, `1.1.1rc-1`, `v1.1.2.rc-1`) but is not one: the check ignores it,
     * so the Status says so (owner, 2026-12-18). Not for names that do not start with numbers (`latest`, `release-3`).
     */
    public static function looksMalformed(string $name): bool
    {
        return 1 === preg_match('/^[vV]?\d+\.\d+/', $name) && null === self::parse($name);
    }

    /**
     * The well-formed tag a malformed one most likely meant: the suffix after a dash, its number after a dot
     * (`v1.1.1rc-1` and `v1.1.2.rc-1` → `v1.1.1-rc.1`, `v1.1.2-rc.1`). Null for a well-formed tag and when there is
     * no safe guess.
     */
    public static function suggestion(string $name): ?string
    {
        if (null !== self::parse($name) || 1 !== preg_match('/^([vV]?)((?:0|[1-9]\d*)(?:\.(?:0|[1-9]\d*)){2,})[.\-_]?([A-Za-z]+)(?:[.\-_]?(\d+))?$/', $name, $m)) {
            return null;
        }
        $fixed = $m[1] . $m[2] . '-' . $m[3] . (isset($m[4]) ? '.' . (string) (int) $m[4] : '');

        return null !== self::parse($fixed) ? $fixed : null;
    }

    public function isPrerelease(): bool
    {
        return [] !== $this->prerelease;
    }

    /** -1, 0 or 1 by SemVer precedence. */
    public function compare(self $other): int
    {
        $count = max(count($this->numbers), count($other->numbers));
        for ($i = 0; $i < $count; $i++) {
            if (! isset($this->numbers[$i])) {
                return -1;
            }
            if (! isset($other->numbers[$i])) {
                return 1;
            }
            if ($this->numbers[$i] !== $other->numbers[$i]) {
                return $this->numbers[$i] <=> $other->numbers[$i];
            }
        }
        if ($this->isPrerelease() !== $other->isPrerelease()) {
            return $this->isPrerelease() ? -1 : 1;
        }
        $count = max(count($this->prerelease), count($other->prerelease));
        for ($i = 0; $i < $count; $i++) {
            if (! isset($this->prerelease[$i])) {
                return -1;
            }
            if (! isset($other->prerelease[$i])) {
                return 1;
            }
            $result = self::compareIdentifier($this->prerelease[$i], $other->prerelease[$i]);
            if (0 !== $result) {
                return $result;
            }
        }

        return 0;
    }

    private static function compareIdentifier(string $a, string $b): int
    {
        $aNumeric = ctype_digit($a);
        $bNumeric = ctype_digit($b);
        if ($aNumeric && $bNumeric) {
            return (int) $a <=> (int) $b;
        }
        if ($aNumeric !== $bNumeric) {
            return $aNumeric ? -1 : 1;
        }

        return strcmp($a, $b) <=> 0;
    }
}
