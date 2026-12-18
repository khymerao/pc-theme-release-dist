<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Admin;

use ProCoders\ThemeRelease\Core\Config\SiteContext;
use ProCoders\ThemeRelease\Core\Security\Secrets;
use ProCoders\ThemeRelease\Core\Support\Environment;
use ProCoders\ThemeRelease\Core\Support\Hooks;
use ProCoders\ThemeRelease\Core\Support\Keys;
use ProCoders\ThemeRelease\Core\Support\PackageType;
use ProCoders\ThemeRelease\Core\Support\ValidationError;
use ProCoders\ThemeRelease\Domain\Package\ItemStore;
use ProCoders\ThemeRelease\Domain\Package\PendingStore;
use ProCoders\ThemeRelease\Domain\Package\ProgressStore;
use ProCoders\ThemeRelease\Domain\Package\Plugins;
use ProCoders\ThemeRelease\Domain\Release\Checker;
use ProCoders\ThemeRelease\Domain\Release\Tokens;
use ProCoders\ThemeRelease\Domain\Release\StateStore;
use ProCoders\ThemeRelease\Domain\Release\StatusLog;
use ProCoders\ThemeRelease\Domain\Status\Health;
use ProCoders\ThemeRelease\Domain\Status\Offers;
use ProCoders\ThemeRelease\Domain\Package\MappingRepository;
use ProCoders\ThemeRelease\Domain\Package\Themes;
use ProCoders\ThemeRelease\Modules\Update\InstallFlow;

/**
 * The plugin screen (top-level ProCoders Release menu), its admin-post actions and the site-wide notices.
 * One capability rule and one request guard for all of them.
 */
final class Module
{
    /** Health findings shown as site-wide notices, and the tab where the admin fixes each. */
    private const array NOTICE_TABS = [
        'host_changed' => Tab::Channel,
        'token_undecryptable' => Tab::GitHub,
        'token_expiring' => Tab::GitHub,
        'channel_constant_invalid' => Tab::Channel,
        'token_constant_invalid' => Tab::GitHub,
        'webhook_secret_constant_invalid' => Tab::GitHub,
    ];

    /** @var (\Closure(): self)|null Builds this module (and the services it needs) on first use. */
    private static ?\Closure $factory = null;
    private static ?self $instance = null;

    private readonly Screen $screen;
    private readonly Actions $actions;
    private readonly MappingRepository $mappings;
    private readonly UpdateRequests $updates;

    /** Whether ProCoders Release is network-activated (plugin management on multisite needs it, spec D17). */
    private static bool $networkActive = false;

    public function __construct(
        SiteContext $site,
        Secrets $secrets,
        Offers $offers,
        Themes $themes,
        InstallFlow $installs,
        private readonly Health $health,
        StatusLog $log,
        MappingRepository $mappings,
        StateStore $state,
        Checker $checker,
        Environment $env,
        Tokens $tokens,
        PendingStore $pending,
        Plugins $plugins,
        ItemStore $items,
        ProgressStore $progress,
    ) {
        $this->mappings = $mappings;
        $this->updates = new UpdateRequests($mappings, $offers, $installs, $progress, $env);
        UpdateDialog::watch(static fn (string $key): ?array => $progress->view($key, $env->now(), $installs->lockAlive()));
        $webhooks = new WebhookSetup($secrets, $health);
        $this->screen = new Screen($site, $secrets, $offers, $health, $log, $mappings, new ThemesTab($offers, $themes, $webhooks, $tokens, $site), new PluginsTab($offers, $plugins, $mappings, $tokens, $webhooks, $site), new ConfirmationView($site, $offers, $themes, $plugins, $installs, $mappings), $themes, $plugins, $webhooks);
        $this->actions = new Actions($site, $secrets, $mappings, $state, $offers, $checker, $log, $env, $themes, $installs, $tokens, $pending, $plugins, $items, $progress);
        self::$networkActive = $plugins->selfNetworkActive();
    }

    /**
     * Admin requests only; the screen and its services are built when a hook below fires.
     *
     * @param \Closure(): self $factory
     */
    public static function hook(\Closure $factory): void
    {
        self::$factory = $factory;
        self::$instance = null;
        // The whole menu lives in Network Admin on a network (spec D3), as a top-level menu elsewhere (D2).
        add_action(is_multisite() ? 'network_admin_menu' : 'admin_menu', [self::class, 'onMenu']);
        add_filter('submenu_file', [self::class, 'currentSubmenu'], 10, 2);
        add_filter('admin_title', [self::class, 'adminTitle'], 10, 2);
        // Old Appearance → Theme Release bookmarks (themes.php?page=pc-theme-release&…) land on the new page.
        add_action('admin_menu', [self::class, 'redirectLegacyUrl'], 1);
        add_action('admin_notices', [self::class, 'onNotices']);
        if (is_multisite()) {
            add_action('network_admin_notices', [self::class, 'onNotices']);
        }
        add_action('deleted_plugin', [self::class, 'onDeletedPlugin'], 10, 2);
        foreach (Action::adminPost() as $action) {
            add_action('admin_post_' . $action->value, [self::class, 'onAdminPost']);
        }
        // The Update now dialog: the run and its progress (UpdateRequests), logged-in admins only.
        add_action('wp_ajax_' . UpdateRequests::START, [self::class, 'onUpdateStart']);
        add_action('wp_ajax_' . UpdateRequests::POLL, [self::class, 'onUpdatePoll']);
    }

    /** `wp_ajax_pctr_update_now`. */
    public static function onUpdateStart(): void
    {
        self::sendJson(self::instance()->updates->start(Input::fromGlobals()));
    }

    /** `wp_ajax_pctr_update_progress`: a GET; its fields are read from the query. */
    public static function onUpdatePoll(): void
    {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD']))) : 'GET';
        // Nonce and capability are verified by UpdateRequests before any value is used.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $query = 'GET' === $method ? wp_unslash($_GET) : [];
        self::sendJson(self::instance()->updates->poll(new Input($method, $query)));
    }

    /** @param array{status: int, body: array<string, mixed>} $answer */
    private static function sendJson(array $answer): never
    {
        nocache_headers();
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private');
        wp_send_json($answer['body'], $answer['status']);
    }

    /** Whether ProCoders Release is network-activated (plugin management on a network needs it). */
    public static function networkActive(): bool
    {
        return self::$networkActive;
    }

    /** The module, built on the first hook that needs it. */
    private static function instance(): self
    {
        if (null === self::$instance) {
            $factory = self::$factory ?? throw new \LogicException('Module not hooked.');
            self::$instance = $factory();
        }

        return self::$instance;
    }

    /** Whether anything in this request needed the module (frontend requests never do). */
    public static function built(): bool
    {
        return null !== self::$instance;
    }

    public static function onMenu(): void
    {
        self::instance()->addMenu();
    }

    /**
     * `admin_menu` @1: a GET of the old screen URL under Appearance is redirected, query and all, to the same tab
     * of the new page (Network Admin on a network). A POST there is left to core (no page: not allowed).
     */
    public static function redirectLegacyUrl(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a redirect of a GET; nothing is changed.
        $query = map_deep(wp_unslash($_GET), 'sanitize_text_field');
        $url = self::legacyTarget((string) ($GLOBALS['pagenow'] ?? ''), $query, Input::fromGlobals()->method);
        if (null === $url) {
            return;
        }
        wp_safe_redirect($url, 301);
        exit;
    }

    /**
     * The new URL for a request to the old screen URL, or null for any other request.
     *
     * @param array<array-key, mixed> $query The request's `$_GET`, unslashed and sanitized.
     */
    public static function legacyTarget(string $pagenow, array $query, string $method): ?string
    {
        if ('themes.php' !== $pagenow || 'GET' !== strtoupper($method) || Keys::PAGE_SLUG !== ($query['page'] ?? null)) {
            return null;
        }
        $args = [];
        foreach ($query as $key => $value) {
            if ('page' !== $key && is_string($value)) {
                $args[(string) $key] = $value;
            }
        }

        return Tab::page($args);
    }

    /**
     * `submenu_file`: the sub-item of the open tab is the current one (core compares the page slug only, so it
     * would always mark Themes).
     */
    public static function currentSubmenu(mixed $submenuFile = null, mixed $parentFile = null): mixed
    {
        if (Keys::PAGE_SLUG !== $parentFile || Keys::PAGE_SLUG !== Screen::query('page')) {
            return $submenuFile;
        }
        return Tab::current()->menuSlug();
    }

    /**
     * `admin_title`: the browser title names the open tab (e2e fixes #6). Core builds it from the page's menu title,
     * which is Themes on every tab (they share one page); the tab's label replaces it. Core escapes the result.
     */
    public static function adminTitle(mixed $adminTitle = '', mixed $title = ''): mixed
    {
        if (! is_string($adminTitle) || ! is_string($title) || '' === $title || Keys::PAGE_SLUG !== Screen::query('page')) {
            return $adminTitle;
        }
        $position = strpos($adminTitle, $title);
        if (false === $position) {
            return $adminTitle;
        }

        return substr_replace($adminTitle, Tab::current()->screen()->label(), $position, strlen($title));
    }

    public static function onNotices(): void
    {
        self::instance()->renderNotices();
    }

    /** `deleted_plugin`: WordPress deleted a plugin's files; a mapped one is unmapped the same way as Remove (A13). */
    public static function onDeletedPlugin(mixed $file = '', mixed $deleted = false): void
    {
        if (true !== $deleted || ! is_string($file) || PackageType::Plugin !== PackageType::ofKey($file)) {
            return;
        }
        self::instance()->actions->pluginDeleted($file);
    }

    /** `admin_post_{action}`. */
    public static function onAdminPost(): void
    {
        self::instance()->actions->dispatch();
    }

    /**
     * The one capability rule for the plugin's screen and every plugin action: the configuration feeds core's
     * theme-update flow, so it needs `manage_options` and `update_themes` (audit S1). Where file modifications
     * are disallowed (DISALLOW_FILE_MODS) core grants `update_themes` to nobody and nothing can be installed,
     * so `manage_options` alone keeps the settings usable there (parent spec); installs stay disabled.
     */
    public static function canManage(): bool
    {
        if (is_multisite() && ! is_super_admin()) {
            return false;
        }

        $allowed = current_user_can('manage_options')
            && (current_user_can('update_themes') || ! wp_is_file_mod_allowed('pc_theme_release_install'));

        // Other code may keep the screen to fewer people (named admins only); it can never let anyone else in.
        return Hooks::allows(Hooks::CAN_MANAGE, $allowed, get_current_user_id());
    }

    /** `admin_menu`. Users without both capabilities get no menu entry and core's own "not allowed" page. */
    public function addMenu(): void
    {
        if (! self::canManage()) {
            return;
        }
        $hook = add_menu_page(
            __('ProCoders Release', 'pc-theme-release'),
            __('ProCoders Release', 'pc-theme-release'),
            'manage_options',
            Keys::PAGE_SLUG,
            [$this->screen, 'render'],
            'dashicons-update',
            61
        );
        if ('' === $hook) {
            return;
        }
        add_action('load-' . $hook, [$this, 'authorize']);
        // One sub-item per tab (three since the dashboard redesign; old `tab=` bookmarks resolve through the page slug).
        // Themes & Plugins reuses the page's own slug (core then names it, not the menu title, first);
        // the others are "pc-theme-release&tab=x", which core links as admin.php?page=pc-theme-release&tab=x only
        // when the item has a callback (their own hooks never fire: the request's page is pc-theme-release).
        foreach (Tab::SCREENS as $tab) {
            add_submenu_page(Keys::PAGE_SLUG, $tab->label(), $tab->label(), 'manage_options', $tab->menuSlug(), [$this->screen, 'render']);
        }
    }

    /** The handle of the plugin's one stylesheet, assets/summary.css (DESIGN.md style rule). */
    public const string STYLE = 'pctr-summary';

    /**
     * `admin_enqueue_scripts`, registered by authorize() (this screen only), on the list view that shows the summary:
     * - core's `dashboard` handle first, because the block is core's `.welcome-panel`;
     * - then the one plugin stylesheet, scoped to `.pctr-summary` and versioned with the plugin.
     * No script, ever.
     */
    public static function enqueueStyles(): void
    {
        if (! Screen::showsSummary()) {
            return;
        }
        wp_enqueue_style('dashboard');
        wp_enqueue_style(self::STYLE, self::assetUrl('summary.css'), ['dashboard'], self::pluginVersion());
    }

    /** The URL of a file under assets/, from this plugin's own folder (also under Network Admin). */
    public static function assetUrl(string $file): string
    {
        return plugins_url('assets/' . $file, dirname(__DIR__, 3) . '/pc-theme-release.php');
    }

    /** The plugin header's Version, so a release busts the browser cache of the stylesheet. */
    private static function pluginVersion(): string
    {
        $headers = get_file_data(dirname(__DIR__, 3) . '/pc-theme-release.php', ['version' => 'Version']);

        return (string) ($headers['version'] ?? '');
    }

    /**
     * `load-{page}`: runs before any output. Never cache the screen (it can carry a one-time secret,
     * plan O10), and refuse a POST without capability or nonce here, so the refusal is a real 403/405.
     */
    public function authorize(): void
    {
        nocache_headers();
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private');
        if (! self::canManage()) {
            self::deny(403);
        }
        self::guardScreenPost(Input::fromGlobals(), $this->mappings);
        // This screen only, after its own checks: the summary's stylesheet (DESIGN.md style rule).
        add_action('admin_enqueue_scripts', [self::class, 'enqueueStyles']);
    }

    /**
     * The action a POST to the plugin screen asks for, after its guard (nonce, the capability rule, and
     * `update_themes` for installs); null for any other request. Run by the load- hook and again by the
     * page itself, so the page never acts on a request the hook did not see.
     */
    public static function guardScreenPost(Input $input, MappingRepository $mappings): ?Action
    {
        $action = Action::tryFrom($input->text('action'));
        if ('POST' !== $input->method || null === $action || ! $action->postsToScreen()) {
            return null;
        }
        self::guard($action, $input);
        if ($action->installs() && ! current_user_can('update_themes')) {
            self::deny(403);
        }
        // A rollback or switch of a plugin row is plugin management (A62, review F1): the plugin capabilities, and on a
        // network the network activation. The type is the mapping's; a key no mapping holds is judged by its form
        // (MappingRepository::typeOf), so a plugin key never passes on theme rights.
        if ($action->installs() && PackageType::Plugin === $mappings->typeOf($input->item())) {
            self::requirePluginCaps(false);
            if (is_multisite() && ! self::$networkActive) {
                self::deny(403);
            }
        }

        return $action;
    }

    /** POST only, the capability rule, and the action's own nonce. */
    public static function guard(Action $action, Input $input): void
    {
        if ('POST' !== $input->method) {
            self::deny(405);
        }
        if (! self::canManage()) {
            self::deny(403);
        }
        if (false === wp_verify_nonce($input->nonce(), $action->value)) {
            self::deny(403);
        }
        if ($action->forPlugins()) {
            self::requirePluginCaps(Action::InstallPlugin === $action);
        }
    }

    /**
     * Plugin management (spec C13): `update_plugins` (an install also `install_plugins`) on a single site, a super
     * admin on a network. With file modifications disallowed core grants them to nobody, so the configuration stays
     * usable and every install is refused by the install flow itself (file_mods_disallowed).
     */
    public static function requirePluginCaps(bool $install): void
    {
        if (is_multisite()) {
            if (! is_super_admin()) {
                self::deny(403);
            }
            return;
        }
        $fileMods = wp_is_file_mod_allowed('pc_theme_release_install');
        if (! current_user_can('update_plugins') && $fileMods) {
            self::deny(403);
        }
        if ($install && ! current_user_can('install_plugins') && $fileMods) {
            self::deny(403);
        }
    }

    /**
     * On a network, plugins are managed only while ProCoders Release is network-activated (spec D17).
     *
     * @throws ValidationError
     */
    public static function requireNetworkActivation(): void
    {
        if (is_multisite() && ! self::$networkActive) {
            throw new ValidationError('network_activation_required');
        }
    }

    public static function deny(int $status): never
    {
        wp_die(
            esc_html__('Sorry, you are not allowed to do that.', 'pc-theme-release'),
            esc_html__('Not allowed', 'pc-theme-release'),
            ['response' => absint($status)]
        );
    }

    /**
     * Back to the tab (and sub-view) the form lives on, with the message code, then the kept fields.
     *
     * @param array<string, string> $keep Non-secret inputs to show again after an error.
     */
    public static function redirect(MessageCode $code, Tab $tab, array $keep = [], string $view = ''): never
    {
        wp_safe_redirect(self::redirectUrl($code, $tab, $keep, $view));
        exit;
    }

    /** @param array<string, string> $keep */
    public static function redirectUrl(MessageCode $code, Tab $tab, array $keep = [], string $view = ''): string
    {
        $args = '' === $view ? [] : ['view' => $view];
        $args['pctr_msg'] = $code->value;
        foreach ($keep as $key => $value) {
            $args['pctr_' . $key] = $value; // Tab::url() encodes it.
        }

        return $tab->url($args);
    }

    /**
     * `admin_notices`: the problems that need the admin's action, for administrators, on every screen
     * but the plugin's own (it shows them inline).
     */
    public function renderNotices(): void
    {
        if (! self::canManage()) {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (null !== $screen && str_contains((string) $screen->id, Keys::PAGE_SLUG)) {
            return;
        }
        foreach ($this->health->config() as $item) {
            $tab = self::NOTICE_TABS[$item->code] ?? null;
            if (null === $tab) {
                continue;
            }
            printf(
                '<div class="notice notice-%1$s"><p><strong>%2$s</strong> %3$s <a href="%4$s">%5$s</a></p></div>',
                esc_attr($item->noticeLevel()),
                esc_html__('ProCoders Release:', 'pc-theme-release'),
                esc_html($item->label),
                esc_url($tab->anchored()),
                esc_html__('Open settings', 'pc-theme-release')
            );
        }
        View::deliveryAlert($this->health->delivery()->deliveryAlerts());
    }
}
