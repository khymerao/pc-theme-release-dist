<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Health;

use ProCoders\ThemeRelease\Core\Support\Hooks;
use ProCoders\ThemeRelease\Domain\Status\Health;
use ProCoders\ThemeRelease\Domain\Status\HealthItem;

/**
 * Four direct Site Health tests (Tools → Site Health is admin-only in core).
 */
final class Module
{
    /** Site Health test id → the Health group it shows. */
    private const array TESTS = [
        'pc_theme_release_config' => 'configTest',
        'pc_theme_release_cron' => 'cronTest',
        'pc_theme_release_repos' => 'reposTest',
        'pc_theme_release_webhook' => 'webhookTest',
    ];

    /** @var (\Closure(): self)|null Builds this module (and the services it needs) on first use. */
    private static ?\Closure $factory = null;
    private static ?self $instance = null;

    public function __construct(private readonly Health $health)
    {
    }

    /**
     * Built only when Site Health asks for its tests.
     *
     * @param \Closure(): self $factory
     */
    public static function hook(\Closure $factory): void
    {
        self::$factory = $factory;
        self::$instance = null;
        add_filter('site_status_tests', [self::class, 'onTests']);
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

    public static function onTests(mixed $tests): mixed
    {
        return is_array($tests) ? self::instance()->addTests($tests) : $tests;
    }

    /**
     * Filter `site_status_tests`.
     *
     * @param array<string, mixed> $tests
     * @return array<string, mixed>
     */
    public function addTests(array $tests): array
    {
        foreach (self::TESTS as $id => $method) {
            $tests['direct'][$id] = ['label' => self::label($id), 'test' => [$this, $method]];
        }

        return $tests;
    }

    /** @return array<string, mixed> */
    public function configTest(): array
    {
        return self::result('pc_theme_release_config', $this->health->config());
    }

    /** @return array<string, mixed> */
    public function cronTest(): array
    {
        $result = self::result('pc_theme_release_cron', $this->health->cron());
        if (HealthItem::GOOD !== $result['status']) {
            $result['description'] .= '<p>' . esc_html(Health::serverCronHint()) . '</p>';
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public function reposTest(): array
    {
        return self::result('pc_theme_release_repos', $this->health->repos());
    }

    /** @return array<string, mixed> Webhook deliveries to this site, as the last check read them from GitHub. */
    public function webhookTest(): array
    {
        $items = $this->health->webhook();
        if ([] === $items) {
            $items[] = new HealthItem(HealthItem::GOOD, 'webhook_not_checked', __('Nothing to report: webhook deliveries are read from GitHub by the 12-hour check and Check now while a webhook secret is set.', 'pc-theme-release'));
        }

        return self::result('pc_theme_release_webhook', $items);
    }

    private static function label(string $test): string
    {
        return match ($test) {
            'pc_theme_release_config' => __('ProCoders Release configuration', 'pc-theme-release'),
            'pc_theme_release_cron' => __('ProCoders Release scheduled check', 'pc-theme-release'),
            'pc_theme_release_webhook' => __('ProCoders Release webhook deliveries', 'pc-theme-release'),
            default => __('ProCoders Release repositories', 'pc-theme-release'),
        };
    }

    /**
     * @param list<HealthItem> $items
     * @return array{label: string, status: string, badge: array{label: string, color: string}, description: string, test: string}
     */
    private static function result(string $test, array $items): array
    {
        // Other code may add its own lines to a test (or drop one); only HealthItem objects count.
        $filtered = Hooks::filter(Hooks::HEALTH_ITEMS, $items, $test);
        if (is_array($filtered)) {
            $statuses = [HealthItem::GOOD, HealthItem::RECOMMENDED, HealthItem::CRITICAL];
            $items = array_values(array_filter($filtered, static fn (mixed $item): bool => $item instanceof HealthItem && in_array($item->status, $statuses, true)));
        }
        $description = '';
        foreach ($items as $item) {
            $description .= '<p>' . esc_html($item->label) . '</p>';
        }

        return [
            'label' => self::label($test),
            'status' => HealthItem::worst($items),
            'badge' => ['label' => __('ProCoders Release', 'pc-theme-release'), 'color' => 'blue'],
            'description' => $description,
            'test' => $test,
        ];
    }
}
