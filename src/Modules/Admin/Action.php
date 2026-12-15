<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Admin;

/**
 * Every state-changing request of the plugin screen. Most go to admin-post.php; three are posted to the
 * screen itself, because their answer is a page (the one-time secret, the install result).
 */
enum Action: string
{
    case SaveSettings = 'pctr_save_settings';
    case SaveToken = 'pctr_save_token';
    case DeleteToken = 'pctr_delete_token';
    case SaveWebhookSecret = 'pctr_save_webhook_secret';
    case DeleteWebhookSecret = 'pctr_delete_webhook_secret';
    case CheckNow = 'pctr_check_now';
    case AddMapping = 'pctr_add_mapping';
    case RemoveMapping = 'pctr_remove_mapping';
    case SeedTag = 'pctr_seed_tag';
    case Unfreeze = 'pctr_unfreeze';
    case ConfirmHost = 'pctr_confirm_host';
    case GenerateWebhookSecret = 'pctr_generate_webhook_secret';
    case Rollback = 'pctr_rollback';
    case SwitchChannel = 'pctr_switch_channel';
    case GenerateItemSecret = 'pctr_generate_theme_secret';
    case SaveStrictVersion = 'pctr_save_strict_version';
    case AddPlugin = 'pctr_add_plugin';
    case InstallPlugin = 'pctr_install_plugin';
    case SaveItemToken = 'pctr_save_item_token';
    case DeleteItemToken = 'pctr_delete_item_token';
    case OfferAgain = 'pctr_offer_again';
    case CheckAgain = 'pctr_check_again';
    case DeleteItemSecret = 'pctr_delete_item_secret';
    case SaveItemBranches = 'pctr_save_item_branches';
    case ChangeThemeFolder = 'pctr_change_theme_folder';

    /** @return list<self> The actions handled by admin-post.php, in registration order. */
    public static function adminPost(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $action): bool => ! $action->postsToScreen()));
    }

    /** Posted to the plugin screen itself (guarded in its load- hook), not to admin-post.php. */
    public function postsToScreen(): bool
    {
        return in_array($this, [self::GenerateWebhookSecret, self::Rollback, self::SwitchChannel], true);
    }

    /** Installs a theme or plugin: needs update_themes, and a plugin's key also the plugin capabilities (Module). */
    public function installs(): bool
    {
        return self::Rollback === $this || self::SwitchChannel === $this;
    }

    /**
     * Acts on one mapped item named by the `item` (or old `theme`) field: a row action of the Themes or Plugins table.
     * Its tab and capabilities follow the item's type.
     */
    public function actsOnItem(): bool
    {
        return in_array($this, [self::RemoveMapping, self::SeedTag, self::Unfreeze, self::GenerateItemSecret, self::Rollback, self::SwitchChannel, self::SaveItemToken, self::DeleteItemToken, self::OfferAgain, self::CheckAgain, self::DeleteItemSecret, self::SaveItemBranches, self::ChangeThemeFolder], true);
    }

    /** Manages plugins: also needs update_plugins (an install from a repository also install_plugins). */
    public function forPlugins(): bool
    {
        return in_array($this, [self::AddPlugin, self::InstallPlugin], true);
    }

    /** The tab whose form submits the action; the redirect goes back there. */
    public function tab(): Tab
    {
        return match ($this) {
            self::SaveSettings, self::ConfirmHost => Tab::Channel,
            self::SaveToken, self::DeleteToken, self::SaveWebhookSecret, self::DeleteWebhookSecret, self::GenerateWebhookSecret, self::SaveStrictVersion => Tab::GitHub,
            self::AddPlugin, self::InstallPlugin => Tab::Plugins,
            self::CheckNow => Tab::Items,
            default => Tab::Themes,
        };
    }

    /** The view of its tab a refusal goes back to ('' for the tab itself): Add theme has its own sub-view. */
    public function errorView(): string
    {
        if (self::SaveItemToken === $this) {
            // A refused token reopens the item's token view (TokenSetup), the item named by the answer's context.
            return TokenSetup::ARG;
        }
        if (self::SaveItemBranches === $this) {
            // A refused save reopens the item's edit view (BranchSetup) with the typed values.
            return BranchSetup::ARG;
        }
        if (self::ChangeThemeFolder === $this) {
            // A refused move reopens the theme's Theme folder view with the chosen folder.
            return ThemeFolder::ARG;
        }

        return self::AddMapping === $this || self::AddPlugin === $this || self::InstallPlugin === $this ? 'add' : '';
    }

    /**
     * The answer's URL key for the item it is about (`pctr_theme`: a wire value in bookmarks, kept for plugins too,
     * review 2 C1). Only the answers of carriesItem() actions set it.
     */
    public const string ITEM_CONTEXT_KEY = 'theme';

    /** Whether every answer carries the item back (the message is about that item). */
    public function carriesItem(): bool
    {
        return in_array($this, [self::GenerateItemSecret, self::SaveItemToken, self::DeleteItemToken, self::OfferAgain, self::CheckAgain, self::DeleteItemSecret, self::SaveItemBranches, self::ChangeThemeFolder], true);
    }

    /**
     * Which form of a view with two forms was submitted (e2e fixes 2 #4): the Add plugin view's "Installed custom
     * plugin" (adopt) or "Install from repository" (install). Carried back as `pctr_form` with the kept fields so only
     * that form is filled in again; '' for actions whose view has one form.
     */
    public function formMarker(): string
    {
        return match ($this) {
            self::AddPlugin => 'adopt',
            self::InstallPlugin => 'install',
            default => '',
        };
    }

    /** @return list<string> Non-secret fields shown again after a refusal. */
    public function keptFields(): array
    {
        return match ($this) {
            self::AddMapping => ['repo', 'theme', BranchSetup::STAGING, BranchSetup::PRODUCTION],
            self::AddPlugin => ['repo', 'plugin', BranchSetup::STAGING, BranchSetup::PRODUCTION],
            self::InstallPlugin => ['repo', BranchSetup::STAGING, BranchSetup::PRODUCTION],
            self::SaveItemBranches => [BranchSetup::STAGING, BranchSetup::PRODUCTION],
            self::ChangeThemeFolder => [ThemeFolder::FIELD],
            default => [],
        };
    }
}
