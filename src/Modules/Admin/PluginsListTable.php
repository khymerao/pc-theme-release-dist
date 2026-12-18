<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Admin;

use ProCoders\ThemeRelease\Core\Config\Settings;
use ProCoders\ThemeRelease\Core\Support\PackageType;
use ProCoders\ThemeRelease\Domain\Package\Plugins;
use ProCoders\ThemeRelease\Domain\Release\Tokens;
use ProCoders\ThemeRelease\Domain\Status\ItemStatus;

/**
 * The managed-plugins table of the Plugins tab, on core's list table like the Themes tab (review #10): the same row
 * actions, inline rows and shared cells (ItemCells: Record installed tag, Install vX, Change version, Webhook setup,
 * Token, Branches; Remove last), core classes only. No bulk actions, sorting or screen options.
 * Built only by PluginsTab, after it loaded the core class. Plugin names come from headers: untrusted, every value
 * escaped here.
 */
final class PluginsListTable extends \WP_List_Table
{
    // phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- core's WP_List_Table method names.

    /** Basename of the plugin whose inline row is open ('' when none) and the row's mode. */
    private readonly string $editing;
    private readonly string $editMode;

    /**
     * @param array<string, ItemStatus> $statuses      Keyed by basename.
     * @param array<string, string>     $webhookStates basename => WebhookSetup::SECRET_* state.
     * @param list<string>              $webhookLinks  Basenames whose Repository cell shows "Webhook setup…" (WebhookSetup::links()).
     * @param array<string, int>        $received      basename => time of the last valid delivery received, for the Webhook setup panel (Health::itemDelivery()).
     * @param array{0: string, 1: string} $shown       The plugin and the secret generated for this user, shown once now.
     * @param string                    $edit          The display-only `edit` query arg: the plugin whose Change version or Record row is open.
     * @param string                    $mode          The display-only `mode` query arg (`record`, or an old `token` link).
     * @param string                    $webhook       The display-only `webhook` query arg: the plugin whose Webhook setup panel is open.
     * @param string                    $token         The plugin whose token view is open (`token` arg, or a refused save).
     * @param bool                      $confirm       The display-only `confirm=1`: the panel asks to confirm replacing the secret.
     * @param string                     $branches The item whose branch edit view is open (`branches` arg, or a refused save).
     * @param Settings                   $settings The site's branches, named by the branch fields.
     */
    public function __construct(
        private readonly array $statuses,
        private readonly Plugins $plugins,
        private readonly Tokens $tokens,
        private readonly bool $installsAllowed,
        private readonly array $webhookStates,
        private readonly array $webhookLinks,
        private readonly array $received,
        private readonly array $shown,
        string $edit,
        string $mode,
        string $webhook,
        string $token,
        private readonly bool $confirm,
        string $branches,
        private readonly Settings $settings,
    ) {
        parent::__construct(['plural' => 'pctr-plugins', 'singular' => 'pctr-plugin', 'ajax' => false]);
        // The same rule as the Themes table (ItemCells::openRow(), fable review 3 #4).
        [$this->editing, $this->editMode] = ItemCells::openRow($statuses, $installsAllowed, $webhookLinks, $shown, $edit, $mode, $webhook, $token, $branches);
    }

    /** @return array<string, string> */
    public function get_columns(): array
    {
        return [
            'plugin' => __('Plugin', 'pc-theme-release'),
            'repository' => __('Repository', 'pc-theme-release'),
            'installed' => __('Installed', 'pc-theme-release'),
            'available' => __('Available', 'pc-theme-release'),
            'status' => __('Status', 'pc-theme-release'),
        ];
    }

    /** The empty table, as on Themes (ItemCells::noItems()): "No plugins are managed yet. Add plugin". */
    public function no_items(): void
    {
        echo ItemCells::noItems(PackageType::Plugin, Tab::Plugins->url(['view' => 'add'])); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in ItemCells.
    }

    public function prepare_items(): void
    {
        $this->items = array_values($this->statuses);
        $this->_column_headers = [$this->get_columns(), [], [], 'plugin'];
        $count = count($this->items);
        $this->set_pagination_args(['total_items' => $count, 'total_pages' => 1, 'per_page' => max(1, $count)]);
    }

    /**
     * The plugin's row, then its inline row (Webhook setup or Change version) when it is the one open.
     *
     * @param object|array<mixed> $item
     */
    public function single_row($item): void
    {
        parent::single_row($item);
        if (! $item instanceof ItemStatus || $item->mapping->key !== $this->editing) {
            return;
        }
        $key = $item->mapping->key;
        $shown = $key === $this->shown[0] ? $this->shown[1] : '';
        ItemCells::renderOpenRow(Tab::Plugins, $this->editMode, $item, $this->name($item), $this->get_column_count(), $this->tokens, $this->settings, $this->webhookStates[$key] ?? WebhookSetup::SECRET_NONE, $shown, $this->confirm, $this->received[$key] ?? 0);
    }

    public function column_plugin(ItemStatus $status): string
    {
        return ItemCells::nameCell($status, $this->name($status)) . ItemCells::actionForms($status);
    }

    public function column_repository(ItemStatus $status): string
    {
        $key = $status->mapping->key;

        return ItemCells::repository(Tab::Plugins, $status, $this->name($status), $this->tokens->usesOwn($key), $this->tokens->hint($status->mapping), in_array($key, $this->webhookLinks, true));
    }

    /** The installed version and "(frozen)"; Record installed tag is a row action with its inline row, as on Themes (#11). */
    public function column_installed(ItemStatus $status): string
    {
        return esc_html($status->installedLabel) . ($status->mapping->frozen ? View::note(esc_html__('(frozen)', 'pc-theme-release')) : '');
    }

    public function column_available(ItemStatus $status): string
    {
        return ItemCells::available($status, $this->name($status));
    }

    /** The same Status as the Themes table (ItemCells::status()). */
    public function column_status(ItemStatus $status): string
    {
        return ItemCells::status(Tab::Plugins, $status, $this->name($status));
    }

    /**
     * @param mixed  $item
     * @param string $column_name
     * @param string $primary
     */
    protected function handle_row_actions($item, $column_name, $primary): string
    {
        if ($column_name !== $primary || ! $item instanceof ItemStatus) {
            return '';
        }

        return $this->row_actions(ItemCells::rowActions(Tab::Plugins, $item, $this->name($item), $this->installsAllowed));
    }

    protected function get_default_primary_column_name(): string
    {
        return 'plugin';
    }

    /**
     * No tablenav (dashboard redesign, res. 11): the count is in the section heading, Check now in the heading row,
     * and there are no bulk actions or pages; two tables on one page would also repeat core's paging ids.
     *
     * @param 'top'|'bottom' $which
     */
    protected function display_tablenav($which): void
    {
    }

    /** The header name; a plugin missing on disk (or without a Name header) is named by its basename (#3). */
    private function name(ItemStatus $status): string
    {
        $name = $status->missing ? '' : $this->plugins->name($status->mapping->key);

        return '' !== $name ? $name : $status->mapping->key;
    }
}
