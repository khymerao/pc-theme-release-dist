<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Admin;

use ProCoders\ThemeRelease\Core\Config\Settings;
use ProCoders\ThemeRelease\Core\GitHub\GitHubErrorKind;
use ProCoders\ThemeRelease\Domain\Release\RepoState;
use ProCoders\ThemeRelease\Core\Support\PackageType;
use ProCoders\ThemeRelease\Domain\Release\Tokens;
use ProCoders\ThemeRelease\Domain\Status\ItemStatus;

/**
 * What the Themes and the Plugins table share, one implementation for both (plugins table run, 2026-12-08; fable
 * review 3 #4, #11): the Repository and Available cells, the empty table, the row actions with their POST forms, and
 * which inline row is open and how it renders (Webhook setup, Token, Branches, Record installed tag, Change version).
 */
final class ItemCells
{
    public const string ROW_ROLLBACK = 'rollback';
    public const string ROW_RECORD = 'record';
    public const string ROW_WEBHOOK = 'webhook';
    public const string ROW_TOKEN = 'token';
    public const string ROW_BRANCHES = 'branches';
    public const string ROW_FOLDER = 'folder';

    /**
     * Which inline row the display args open, one rule for both tables: a secret shown once now; else the `webhook`
     * arg, only for a row that shows Webhook setup…; else the token view; else the branch view; else the Theme folder
     * view (themes only: the Plugins table passes ''); else `edit=` with
     * `mode=token` (an old link), `mode=record` while the item can record, or Change version while it can change.
     *
     * @param array<string, ItemStatus>   $statuses     Keyed by item key.
     * @param list<string>                $webhookLinks Keys whose row shows Webhook setup… (WebhookSetup::links()).
     * @param array{0: string, 1: string} $shown        The item and the secret generated for this user, shown once now.
     * @return array{0: string, 1: string} The item key ('' for none) and the ROW_* mode.
     */
    public static function openRow(array $statuses, bool $installsAllowed, array $webhookLinks, array $shown, string $edit, string $mode, string $webhook, string $token, string $branches, string $folder = ''): array
    {
        if ('' !== $shown[0] && isset($statuses[$shown[0]])) {
            return [$shown[0], self::ROW_WEBHOOK];
        }
        if (isset($statuses[$webhook]) && in_array($webhook, $webhookLinks, true)) {
            return [$webhook, self::ROW_WEBHOOK];
        }
        if (isset($statuses[$token])) {
            return [$token, self::ROW_TOKEN];
        }
        if (isset($statuses[$branches])) {
            return [$branches, self::ROW_BRANCHES];
        }
        if (isset($statuses[$folder])) {
            return [$folder, self::ROW_FOLDER];
        }
        $status = $statuses[$edit] ?? null;
        if (null === $status) {
            return ['', ''];
        }
        if (self::ROW_TOKEN === $mode) {
            return [$edit, self::ROW_TOKEN];
        }
        if (self::ROW_RECORD === $mode && self::canRecord($status)) {
            return [$edit, self::ROW_RECORD];
        }
        if ($status->canChangeVersion($installsAllowed)) {
            return [$edit, self::ROW_ROLLBACK];
        }

        return ['', ''];
    }

    /**
     * The open inline row under the item (openRow() chose $mode).
     *
     * @param string $webhookState WebhookSetup::SECRET_* state of the item.
     * @param string $shownSecret  The secret generated for this user, shown once now ('' when none).
     * @param int    $receivedAt   The panel's "Last delivery received" time (0: none), from Health::itemDelivery().
     */
    public static function renderOpenRow(Tab $tab, string $mode, ItemStatus $status, string $name, int $colspan, Tokens $tokens, Settings $settings, string $webhookState, string $shownSecret, bool $confirm, int $receivedAt): void
    {
        $mapping = $status->mapping;
        if (self::ROW_WEBHOOK === $mode) {
            WebhookSetup::renderRow($tab, $status, $name, $colspan, $webhookState, $shownSecret, $confirm, $receivedAt);
            return;
        }
        if (self::ROW_BRANCHES === $mode) {
            BranchSetup::renderRow($tab, $mapping, $name, $colspan, $settings, BranchSetup::kept());
            return;
        }
        if (self::ROW_TOKEN === $mode) {
            TokenSetup::renderRow($tab, $mapping->type, $mapping->key, $name, $colspan, $tokens->usesOwn($mapping->key), $tokens->hint($mapping));
            return;
        }
        if (self::ROW_RECORD === $mode) {
            self::renderRecordRow($tab, $status, $name, $colspan);
            return;
        }
        ChangeVersion::renderRow($tab, $status, $name, $colspan);
    }

    /**
     * The name cell of both tables, like core list tables (owner, 2026-12-09):
     * - the name in bold;
     * - the slug as a plain description line, with the full key in its `title`. The slug is the folder for a plugin
     *   ("acme-widget" for "acme-widget/acme-widget.php") and the stylesheet for a theme;
     * The table adds the item's inline action forms after it; the row actions follow in core `.row-actions`, from handle_row_actions().
     */
    public static function nameCell(ItemStatus $status, string $name): string
    {
        $key = $status->mapping->key;
        // A mapped plugin is always "folder/file.php" (MappingRepository::isSafeBasename()).
        $slug = $status->isPlugin() ? dirname($key) : $key;

        return '<strong>' . esc_html($name) . '</strong><br><span class="description" title="' . esc_attr($key) . '">' . esc_html($slug) . '</span>';
    }

    /**
     * The row actions of one item, the same on both tables (fable review 3 #11): Record installed tag, Install vX,
     * Unfreeze, Offer again, Check again, Change version, Remove last. Each accessible name is "<action> <name>"
     * (WCAG 3.2.4). State changes are buttons of the POST forms actionForms() prints; the rest are links.
     *
     * @return array<string, string>
     */
    public static function rowActions(Tab $tab, ItemStatus $status, string $name, bool $installsAllowed): array
    {
        $key = $status->mapping->key;
        $actions = [];
        if (self::canRecord($status)) {
            /* translators: %s: theme or plugin name. */
            $actions['record'] = View::rowLink($tab->url(['edit' => $key, 'mode' => self::ROW_RECORD]), __('Record installed tag', 'pc-theme-release'), sprintf(__('Record the installed tag of %s', 'pc-theme-release'), $name));
        }
        // No switch target while the item is missing, under another updater or frozen (Offers::evaluate()).
        if ($installsAllowed && null !== $status->switchTarget) {
            /* translators: %s: tag. */
            $label = sprintf(__('Install %s', 'pc-theme-release'), $status->switchTarget->tag);
            /* translators: 1: tag, 2: theme or plugin name. */
            $actions['switch'] = View::rowLink($tab->url(['view' => 'switch', 'item' => $key]), $label, sprintf(__('Install %1$s of %2$s', 'pc-theme-release'), $status->switchTarget->tag, $name));
        }
        if ($status->mapping->frozen) {
            /* translators: %s: theme or plugin name. */
            $actions['unfreeze'] = View::formButton(Action::Unfreeze, $key, __('Unfreeze', 'pc-theme-release'), sprintf(__('Unfreeze %s', 'pc-theme-release'), $name), 'button-link');
        }
        // A tag an automatic rollback refused, a check that did not pass (spec call M3).
        foreach (View::recoveryActions($status) as $action) {
            if (Action::OfferAgain === $action) {
                /* translators: %s: theme or plugin name. */
                $actions[$action->value] = View::formButton($action, $key, __('Offer again', 'pc-theme-release'), sprintf(__('Offer again %s', 'pc-theme-release'), $name), 'button-link');
                continue;
            }
            /* translators: %s: theme or plugin name. */
            $actions[$action->value] = View::formButton($action, $key, __('Check again', 'pc-theme-release'), sprintf(__('Check again %s', 'pc-theme-release'), $name), 'button-link');
        }
        if ($status->canChangeVersion($installsAllowed)) {
            $actions['edit'] = ChangeVersion::rowAction($tab, $key, $name);
        }
        /* translators: %s: theme or plugin name. */
        $actions['delete'] = View::formButton(Action::RemoveMapping, $key, __('Remove', 'pc-theme-release'), sprintf(__('Remove %s', 'pc-theme-release'), $name), 'button-link button-link-delete');

        return $actions;
    }

    /**
     * The Status cell of both tables: the lines of ItemStatus::lines() (the same as Site Health and the Check now
     * notice), the first as the headline, the rest under it; then at most one fix link (dashboard redesign, owner).
     */
    public static function status(Tab $tab, ItemStatus $status, string $name): string
    {
        $lines = $status->lines();
        $html = esc_html(array_shift($lines) ?? '—');
        foreach ($lines as $line) {
            $html .= View::note(esc_html($line));
        }
        $fix = self::fixLink($tab, $status, $name);

        return '' === $fix ? $html : $html . View::note($fix);
    }

    /**
     * The fix link of a row's Status (fix-link map of the dashboard redesign plan): a token problem opens the row's
     * Token… panel (it explains the GitHub permission), a missing branch its Branches… panel, a site without a
     * channel the Channel section. Errors with no fix inside the plugin (rate limit, GitHub down, public or replaced
     * repository) get none; no link leads to github.com. '' when there is no link.
     */
    public static function fixLink(Tab $tab, ItemStatus $status, string $name): string
    {
        $key = $status->mapping->key;

        return match (self::fixKind($status)) {
            /* translators: %s: theme or plugin name. */
            TokenSetup::ARG => View::rowLink($tab->url([TokenSetup::ARG => $key]), __('Fix the GitHub token', 'pc-theme-release'), sprintf(__('Fix the GitHub token of %s', 'pc-theme-release'), $name)),
            /* translators: %s: theme or plugin name. */
            BranchSetup::ARG => View::rowLink($tab->url([BranchSetup::ARG => $key]), __('Fix the branches', 'pc-theme-release'), sprintf(__('Fix the branches of %s', 'pc-theme-release'), $name)),
            /* translators: %s: theme or plugin name. */
            Tab::Channel->value => View::rowLink(Tab::Channel->anchored(), __('Choose the channel', 'pc-theme-release'), sprintf(__('Choose the channel of this site to check %s', 'pc-theme-release'), $name)),
            default => '',
        };
    }

    /**
     * Where the summary's "Show repository errors" leads for one failing row: its Token… or Branches… panel, scrolled
     * to the open row (#pctr-inline-edit); '' when the row's fix is not a row panel.
     */
    public static function fixPanelUrl(Tab $tab, ItemStatus $status): string
    {
        $kind = self::fixKind($status);
        if (TokenSetup::ARG !== $kind && BranchSetup::ARG !== $kind) {
            return '';
        }

        return $tab->url([$kind => $status->mapping->key]) . '#pctr-inline-edit';
    }

    /** Which fix a row needs: TokenSetup::ARG, BranchSetup::ARG, 'channel' or '' (none). First match wins. */
    private static function fixKind(ItemStatus $status): string
    {
        if ($status->ownTokenMissing) {
            return TokenSetup::ARG;
        }
        $error = $status->state->error;
        $tokenErrors = [GitHubErrorKind::Unauthorized->value, GitHubErrorKind::NotFound->value, GitHubErrorKind::Forbidden->value, GitHubErrorKind::NoToken->value];
        if (null !== $error && in_array($error, $tokenErrors, true)) {
            return TokenSetup::ARG;
        }
        if (RepoState::BRANCH_MISSING === $error) {
            return BranchSetup::ARG;
        }

        return null === $status->channel ? Tab::Channel->value : '';
    }

    /**
     * The one-button POST forms whose buttons sit in the row actions (form= attribute), so no form nests or breaks
     * the line: Unfreeze, the recovery actions, Remove.
     */
    public static function actionForms(ItemStatus $status): string
    {
        $key = $status->mapping->key;
        $html = $status->mapping->frozen ? View::postForm(Action::Unfreeze, $key) : '';
        foreach (View::recoveryActions($status) as $action) {
            $html .= View::postForm($action, $key);
        }

        return $html . View::postForm(Action::RemoveMapping, $key);
    }

    /** Nothing recorded yet and the channel's tags are known (Actions::seedTag() re-checks both). */
    public static function canRecord(ItemStatus $status): bool
    {
        return null === $status->mapping->record && [] !== $status->state->releases;
    }
    /**
     * Repository: `owner/repo`, the current channel's "branch: X (override)" or "(site default)" with Branches…
     * (BranchSetup::cellLine()), then one line with the token status, the
     * Token… link (TokenSetup) and, when $webhookLink, Webhook setup…. Not row actions: a third row action wraps in the
     * name column. One line, so the link targets keep the WCAG 2.5.8 spacing (stacked lines would not).
     */
    public static function repository(Tab $tab, ItemStatus $status, string $name, bool $ownToken, ?string $hint, bool $webhookLink): string
    {
        $mapping = $status->mapping;
        $html = esc_html($mapping->repo->full()) . BranchSetup::cellLine($tab, $mapping, $status->channel, $status->branch, $name);
        $links = [esc_html(TokenSetup::statusText($ownToken, $hint)), TokenSetup::link($tab, $mapping->key, $name)];
        if ($webhookLink) {
            /* translators: %s: theme or plugin name. */
            $links[] = View::rowLink($tab->url(['webhook' => $mapping->key]), __('Webhook setup…', 'pc-theme-release'), sprintf(__('Webhook setup for %s', 'pc-theme-release'), $name));
        }

        return $html . View::note(implode(' · ', $links));
    }

    /**
     * The empty-table row of both tables (core's `no-items` row prints it): "No <type>s are managed yet.", then the
     * "Add <type>" link when $addUrl is not ''. Only the type's words differ between Themes and Plugins.
     */
    public static function noItems(PackageType $type, string $addUrl): string
    {
        $text = PackageType::Plugin === $type ? __('No plugins are managed yet.', 'pc-theme-release') : __('No themes are managed yet.', 'pc-theme-release');
        $add = PackageType::Plugin === $type ? __('Add plugin', 'pc-theme-release') : __('Add theme', 'pc-theme-release');
        $html = esc_html($text);
        if ('' !== $addUrl) {
            $html .= ' <a href="' . esc_url($addUrl) . '">' . esc_html($add) . '</a>';
        }

        return $html;
    }

    /** Available: the switch target and its channel, the offered tag (Dashboard → Updates), a tag held back while frozen, or —. */
    public static function available(ItemStatus $status, string $name = ''): string
    {
        // An update of the item runs now, whoever started it: no second one can start from the row (owner decision 8).
        $updating = UpdateDialog::updating($status, '' !== $name ? $name : $status->mapping->key);
        if ('' !== $updating) {
            return $updating;
        }
        $channel = $status->channel;
        if (null !== $status->switchTarget && null !== $channel) {
            /* translators: %s: channel name (staging or production). */
            return esc_html($status->switchTarget->tag) . View::note(esc_html(sprintf(__('%s channel', 'pc-theme-release'), $channel->lowerLabel())));
        }
        if (null !== $status->offer) {
            return esc_html($status->offer->tag) . View::note('<a href="' . esc_url(admin_url('update-core.php')) . '">' . esc_html__('update in Dashboard → Updates', 'pc-theme-release') . '</a>')
                . self::updateButton($status, $name);
        }
        $held = $status->heldBack();
        if (null !== $held) {
            return esc_html($held->tag) . View::note(esc_html__('not offered while frozen', 'pc-theme-release'));
        }

        return '—';
    }

    /** The "Update now" button under the offer (UpdateDialog), on its own line; '' when the row has none. */
    private static function updateButton(ItemStatus $status, string $name): string
    {
        $button = UpdateDialog::button($status, '' !== $name ? $name : $status->mapping->key);

        return '' !== $button ? '<br>' . $button : '';
    }

    /**
     * Record installed tag: a plain cell (core's padding and type), not core's Quick Edit row. The installed version
     * (style.css or the plugin header) is preselected when a tag of the channel matches it; "tag — sha7 — date" labels.
     */
    private static function renderRecordRow(Tab $tab, ItemStatus $status, string $name, int $colspan): void
    {
        echo '<tr class="pctr-inline-row" id="pctr-inline-edit"><td colspan="' . esc_attr((string) $colspan) . '" class="colspanchange">';
        View::formStart(Action::SeedTag);
        View::hidden('item', $status->mapping->key);
        // Nothing is recorded here, so the label is the installed header version ('' when the item is missing).
        $installed = ltrim($status->installedLabel, 'vV');
        /* translators: %s: theme or plugin name. */
        echo '<p><label for="pctr-inline-tag"><strong>' . esc_html(sprintf(__('Record the installed tag of %s', 'pc-theme-release'), $name)) . '</strong></label><br>'
            . '<select id="pctr-inline-tag" name="tag">';
        foreach ($status->state->releases as $release) {
            $selected = '' !== $installed && $release->versionLabel() === $installed;
            echo '<option value="' . esc_attr($release->tag) . '"' . selected($selected, true, false) . '>' . esc_html(ChangeVersion::optionLabel($release)) . '</option>';
        }
        echo '</select> ';
        View::submit(__('Record', 'pc-theme-release'), 'primary', false);
        echo ' <a class="button" href="' . esc_url($tab->url()) . '">' . esc_html__('Cancel', 'pc-theme-release') . '</a></p>'
            . '<p class="description">' . esc_html__('Choose the tag of this site\'s channel that is installed now.', 'pc-theme-release') . '</p></form></td></tr>';
    }
}
