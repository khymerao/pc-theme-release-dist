<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Admin;

use ProCoders\ThemeRelease\Core\Support\Keys;
use ProCoders\ThemeRelease\Core\Support\PackageType;

/**
 * The tabs of the plugin screen (dashboard redesign, revision 2): three screen tabs, `items` (Themes & Plugins),
 * `settings` (Channel & GitHub) and `health` (Health & log). The old values stay as section cases: they render their
 * merged tab, and Themes / Plugins carry the item type (`type=theme|plugin`) into the URLs the plugin builds.
 * The active tab lives only in the `tab` (and `type`) query args; anything else opens Themes & Plugins.
 */
enum Tab: string
{
    case Items = 'items';
    case Settings = 'settings';
    case Health = 'health';
    case Themes = 'themes';
    case Plugins = 'plugins';
    case Channel = 'channel';
    case GitHub = 'github';

    /** The three tabs of the nav and the sub-menu, in order. */
    public const array SCREENS = [self::Items, self::Settings, self::Health];

    /** The label of a screen tab (no count: the menu and the browser title are built on every admin page). */
    public function label(): string
    {
        return match ($this) {
            self::Items => __('Themes & Plugins', 'pc-theme-release'),
            self::Settings => __('Channel & GitHub', 'pc-theme-release'),
            self::Themes => __('Themes', 'pc-theme-release'),
            self::Plugins => __('Plugins', 'pc-theme-release'),
            self::Channel => __('Channel', 'pc-theme-release'),
            self::GitHub => __('GitHub', 'pc-theme-release'),
            default => __('Health & log', 'pc-theme-release'),
        };
    }

    /** The screen tab this tab or section is rendered on. */
    public function screen(): self
    {
        return match ($this) {
            self::Themes, self::Plugins, self::Items => self::Items,
            self::Channel, self::GitHub, self::Settings => self::Settings,
            default => self::Health,
        };
    }

    /** The item type a section carries: Themes a theme, Plugins a plugin, the rest none. */
    public function type(): ?PackageType
    {
        return match ($this) {
            self::Themes => PackageType::Theme,
            self::Plugins => PackageType::Plugin,
            default => null,
        };
    }

    /** The section of items of this type: a plugin's pages belong to Plugins, a theme's to Themes. */
    public static function of(PackageType $type): self
    {
        return PackageType::Plugin === $type ? self::Plugins : self::Themes;
    }

    /** Missing, empty or unknown value: Themes & Plugins. Old values come back as their section. */
    public static function fromQuery(string $value): self
    {
        return self::tryFrom($value) ?? self::Items;
    }

    /**
     * The tab and section of this request: the `tab` value (an old value is its own section), and on Themes & Plugins
     * the `type` arg (`theme` or `plugin`; anything else is ignored).
     */
    public static function current(): self
    {
        $tab = self::fromQuery(Screen::query('tab'));
        if (self::Items !== $tab) {
            return $tab;
        }

        return match (Screen::query('type')) {
            'plugin' => self::Plugins,
            'theme' => self::Themes,
            default => self::Items,
        };
    }

    /**
     * The one place that builds the screen URL: page and tab first, then the given extra args. Core's
     * add_query_arg() does not encode values, so each extra value is rawurlencoded here (a stylesheet may hold
     * `+`, `&` or `#`; a kept field may hold anything).
     *
     * @param array<string, string> $extra
     */
    public function url(array $extra = []): string
    {
        return add_query_arg(['page' => Keys::PAGE_SLUG] + $this->args() + array_map('rawurlencode', $extra), self::base());
    }

    /**
     * url() with the section's anchor (`#themes`, `#plugins`, `#channel`, `#github`): for links that point at a section
     * (the summary boxes, the site-wide notices). Row links and save redirects stay without one, so the answer notice
     * at the top stays in view.
     *
     * @param array<string, string> $extra
     */
    public function anchored(array $extra = []): string
    {
        $url = $this->url($extra);

        return $this->screen() === $this ? $url : $url . '#' . $this->value;
    }

    /** The hidden `tab` (and `type`) fields of a GET form to the screen; the caller prints `page`. */
    public function hiddenFields(): void
    {
        foreach ($this->args() as $name => $value) {
            View::hidden($name, $value);
        }
    }

    /** @return array<string, string> `tab` (the screen tab) and, for Themes and Plugins, `type`. */
    private function args(): array
    {
        $args = ['tab' => $this->screen()->value];
        $type = $this->type();
        if (null !== $type) {
            $args['type'] = $type->value;
        }

        return $args;
    }

    /**
     * The screen's own page: the top-level "ProCoders Release" menu (spec D2), in Network Admin on a network (D3).
     * Values are rawurlencoded like url().
     *
     * @param array<string, string> $args
     */
    public static function page(array $args = []): string
    {
        return add_query_arg(['page' => Keys::PAGE_SLUG] + array_map('rawurlencode', $args), self::base());
    }

    /** `admin.php` of the admin area the menu lives in (a GET form's action; its `page` field is hidden). */
    public static function base(): string
    {
        return is_multisite() ? network_admin_url('admin.php') : admin_url('admin.php');
    }

    /** The sub-menu slug of this tab's screen: the page itself for Themes & Plugins, the page with its tab for the others. */
    public function menuSlug(): string
    {
        $screen = $this->screen();

        return self::Items === $screen ? Keys::PAGE_SLUG : Keys::PAGE_SLUG . '&tab=' . $screen->value;
    }
}
