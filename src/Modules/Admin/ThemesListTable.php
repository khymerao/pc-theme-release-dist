<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Admin;

use ProCoders\ThemeRelease\Core\Support\Environment;
use ProCoders\ThemeRelease\Core\Config\Settings;
use ProCoders\ThemeRelease\Core\Support\PackageType;
use ProCoders\ThemeRelease\Domain\Status\ItemStatus;
use ProCoders\ThemeRelease\Domain\Package\Themes;
use ProCoders\ThemeRelease\Domain\Release\Tokens;

/**
 * The managed-themes table of the Themes tab, on core's list table: the row actions, the inline row (ItemCells::openRow():
 * Webhook setup, Token, Branches, Record installed tag, Change version) and the cells it shares with the Plugins table
 * (ItemCells), the item count in the top tablenav (Check now is in the heading row). No bulk actions, sorting,
 * pagination or screen options. Built only by ThemesTab, after it loaded the core class.
 * Every value is escaped here; core echoes what the column methods return.
 */
final class ThemesListTable extends \WP_List_Table
{
    // phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- core's WP_List_Table method names.
    /** Stylesheet of the theme whose inline row is open ('' when none) and the row's mode. */
    private readonly string $editing;
    private readonly string $editMode;
    /** @var array<string, string>|null */
    private ?array $folderChoices = null;

    /**
     * @param array<string, ItemStatus> $statuses Keyed by stylesheet.
     * @param string                     $addUrl   Where "Add theme" leads; '' when every installed theme is managed.
     * @param array<string, string>      $webhookStates stylesheet => WebhookSetup::SECRET_* state.
     * @param list<string>               $webhookLinks  Stylesheets whose row shows "Webhook setup…" (ThemesTab decides).
     * @param array<string, int>        $received      stylesheet => time of the last valid delivery received, for the Webhook setup panel (Health::itemDelivery()).
     * @param array{0: string, 1: string} $shown   The theme and the secret generated for this user, shown once now.
     * @param string                     $edit     The display-only `edit` query arg (honoured only when valid).
     * @param string                     $mode     The display-only `mode` query arg.
     * @param string                     $webhook  The display-only `webhook` query arg: the theme whose Webhook setup panel is open.
     * @param string                     $token    The theme whose token view is open (`token` arg, or a refused save).
     * @param bool                       $confirm  The display-only `confirm=1`: the panel asks to confirm replacing the secret.
     * @param string                     $branches The item whose branch edit view is open (`branches` arg, or a refused save).
     * @param Settings                   $settings The site's branches, named by the branch fields.
     * @param string                     $folder   The theme whose Theme folder view is open (`folder` arg, or a refused move).
     */
    public function __construct(
        private readonly array $statuses,
        private readonly Themes $themes,
        private readonly Tokens $tokens,
        private readonly bool $installsAllowed,
        private readonly string $addUrl,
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
        string $folder = '',
    ) {
        parent::__construct(['plural' => 'pctr-themes', 'singular' => 'pctr-theme', 'ajax' => false]);
        // The same rule as the Plugins table (ItemCells::openRow(), fable review 3 #4).
        [$this->editing, $this->editMode] = ItemCells::openRow($statuses, $installsAllowed, $webhookLinks, $shown, $edit, $mode, $webhook, $token, $branches, $folder);
    }

    /** @return array<string, string> */
    public function get_columns(): array
    {
        return [
            'theme' => __('Theme', 'pc-theme-release'),
            'repository' => __('Repository', 'pc-theme-release'),
            'installed' => __('Installed', 'pc-theme-release'),
            'available' => __('Available', 'pc-theme-release'),
            'status' => __('Status', 'pc-theme-release'),
        ];
    }

    public function prepare_items(): void
    {
        $this->items = array_values($this->statuses);
        // Set directly: no hidden or sortable columns, so core never reads screen options.
        $this->_column_headers = [$this->get_columns(), [], [], 'theme'];
        $count = count($this->items);
        $this->set_pagination_args(['total_items' => $count, 'total_pages' => 1, 'per_page' => max(1, $count)]);
    }

    public function no_items(): void
    {
        echo ItemCells::noItems(PackageType::Theme, $this->addUrl); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in ItemCells.
    }

    /**
     * The theme's row, then its inline row when it is the one being edited.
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
        if (ItemCells::ROW_FOLDER === $this->editMode) {
            ThemeFolder::renderRow(Tab::Themes, $item->mapping, $this->name($item), $this->get_column_count(), $this->folderChoices(), Screen::query('pctr_' . ThemeFolder::FIELD));
            return;
        }
        $shown = $key === $this->shown[0] ? $this->shown[1] : '';
        ItemCells::renderOpenRow(Tab::Themes, $this->editMode, $item, $this->name($item), $this->get_column_count(), $this->tokens, $this->settings, $this->webhookStates[$key] ?? WebhookSetup::SECRET_NONE, $shown, $this->confirm, $this->received[$key] ?? 0);
    }

    public function column_theme(ItemStatus $status): string
    {
        return ItemCells::nameCell($status, $this->name($status)) . ItemCells::actionForms($status);
    }

    /** @return array<string, string> The installed theme folders no mapping holds (ThemeFolder::choices()). */
    private function folderChoices(): array
    {
        return $this->folderChoices ??= ThemeFolder::choices($this->themes->installed(), $this->statuses);
    }

    public function column_repository(ItemStatus $status): string
    {
        $key = $status->mapping->key;

        return ItemCells::repository(Tab::Themes, $status, $this->name($status), $this->tokens->usesOwn($key), $this->tokens->hint($status->mapping), in_array($key, $this->webhookLinks, true));
    }

    public function column_installed(ItemStatus $status): string
    {
        $record = $status->mapping->record;
        $html = esc_html('' !== $status->installedLabel ? $status->installedLabel : '—');
        if (null === $record) {
            return $html . View::note(esc_html__('(from style.css)', 'pc-theme-release'));
        }

        return $html . View::note(esc_html(substr($record->sha, 0, 7) . ' · ' . Environment::date('Y-m-d', $record->installedAt)));
    }

    public function column_available(ItemStatus $status): string
    {
        return ItemCells::available($status, $this->name($status));
    }

    /** The same Status as the Plugins table (ItemCells::status()). */
    public function column_status(ItemStatus $status): string
    {
        return ItemCells::status(Tab::Themes, $status, $this->name($status));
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

        $actions = ItemCells::rowActions(Tab::Themes, $item, $this->name($item), $this->installsAllowed);
        if ([] !== $this->folderChoices()) {
            // Themes only, right after Change version (before Remove), owner request 2026-12-15.
            $delete = ['delete' => $actions['delete']];
            unset($actions['delete']);
            $actions += ['folder' => ThemeFolder::link(Tab::Themes, $item->mapping->key, $this->name($item))] + $delete;
        }

        return $this->row_actions($actions);
    }

    protected function get_default_primary_column_name(): string
    {
        return 'theme';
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

    private function name(ItemStatus $status): string
    {
        return $status->missing ? $status->mapping->key : $this->themes->name($status->mapping->key);
    }
}
