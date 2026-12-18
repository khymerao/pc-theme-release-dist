<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Admin;

use ProCoders\ThemeRelease\Core\Support\PackageType;

/**
 * Every message the screen can show after an action. Only the code travels in the URL;
 * the text is fixed here, so a crafted URL cannot put words on the screen.
 */
enum MessageCode: string
{
    case SettingsSaved = 'settings_saved';
    case TokenSaved = 'token_saved';
    case TokenDeleted = 'token_deleted';
    case WebhookSecretSaved = 'webhook_secret_saved';
    case WebhookSecretDeleted = 'webhook_secret_deleted';
    case Checked = 'checked';
    case CheckSkipped = 'check_skipped';
    case CheckFailed = 'check_failed';
    case CheckPartial = 'check_partial';
    case MappingAdded = 'mapping_added';
    case MappingAddedNoTags = 'mapping_added_no_tags';
    case MappingAddedNoChannelTag = 'mapping_added_no_channel_tag';
    case MappingRemoved = 'mapping_removed';
    case TagSeeded = 'tag_seeded';
    case Unfrozen = 'unfrozen';
    case HostConfirmed = 'host_confirmed';
    case InvalidChannel = 'invalid_channel';
    case InvalidBranch = 'invalid_branch';
    case InvalidToken = 'invalid_token';
    case InvalidWebhookSecret = 'invalid_webhook_secret';
    case SecretInConstant = 'secret_in_constant';
    case WeakSalts = 'weak_salts';
    case InvalidRepo = 'invalid_repo';
    case ThemeNotInstalled = 'theme_not_installed';
    case ThemeAlreadyMapped = 'theme_already_mapped';
    case RepoAlreadyMapped = 'repo_already_mapped';
    case TagNotInChannel = 'tag_not_in_channel';
    case TagAlreadyRecorded = 'tag_already_recorded';
    case MappingGone = 'mapping_gone';
    case ItemUnavailable = 'theme_unavailable';
    case RollbackTargetGone = 'rollback_target_gone';
    case RollbackTargetChanged = 'rollback_target_changed';
    case SwitchTargetChanged = 'switch_target_changed';
    case SwitchNotNeeded = 'switch_not_needed';
    case ItemFrozen = 'theme_frozen';
    case InstallRunning = 'install_running';
    case ItemUpdating = 'item_updating';
    case FileModsDisallowed = 'file_mods_disallowed';
    case HostChanged = 'host_changed';
    case ItemSecretGenerated = 'theme_secret_generated';
    case WebhookSecretInUse = 'webhook_secret_in_use';
    case StrictVersionOn = 'strict_version_on';
    case StrictVersionOff = 'strict_version_off';
    case VersionRefused = 'version_refused';
    case PluginAdded = 'plugin_added';
    case PluginAddedNoChannelTag = 'plugin_added_no_channel_tag';
    case PluginInstalled = 'plugin_installed';
    case PluginRemoved = 'plugin_removed';
    case PluginNotInstalled = 'plugin_not_installed';
    case PluginAlreadyMapped = 'plugin_already_mapped';
    case PluginGitUpdater = 'plugin_git_updater';
    case PluginForeignUpdateUri = 'plugin_foreign_update_uri';
    case PluginFolderExists = 'plugin_folder_exists';
    case NoChannelTag = 'no_channel_tag';
    case NoVersionTags = 'no_version_tags';
    case ItemSecretDeleted = 'item_secret_deleted';
    case InstallFailed = 'install_failed';
    case ItemTokenSaved = 'item_token_saved';
    case ItemTokenDeleted = 'item_token_deleted';
    case OfferedAgain = 'offered_again';
    case CheckedAgainOk = 'checked_again_ok';
    case CheckedAgainFatal = 'checked_again_fatal';
    case CheckedAgainUnknown = 'checked_again_unknown';
    case NetworkActivationRequired = 'network_activation_required';
    case ItemBranchesSaved = 'item_branches_saved';
    case ThemeFolderChanged = 'theme_folder_changed';
    case ThemeFolderPending = 'theme_folder_pending';
    case ItemTokenUnreadable = 'item_token_unreadable';
    case ItemSecretUnreadable = 'item_secret_unreadable';
    case Failed = 'failed';

    public static function fromReason(string $reason): self
    {
        return self::tryFrom($reason) ?? self::Failed;
    }

    public function isError(): bool
    {
        return ! in_array($this, [
            self::SettingsSaved, self::TokenSaved, self::TokenDeleted, self::WebhookSecretSaved,
            self::WebhookSecretDeleted, self::Checked, self::MappingAdded, self::MappingAddedNoTags, self::MappingAddedNoChannelTag, self::MappingRemoved,
            self::TagSeeded, self::Unfrozen, self::HostConfirmed, self::ItemSecretGenerated,
            self::StrictVersionOn, self::StrictVersionOff,
            self::PluginAdded, self::PluginAddedNoChannelTag, self::PluginInstalled, self::PluginRemoved, self::ItemTokenSaved, self::ItemBranchesSaved, self::ThemeFolderChanged, self::ItemTokenDeleted, self::OfferedAgain, self::ItemSecretDeleted,
            self::CheckedAgainOk,
        ], true);
    }

    /** Notice level: success, warning (some repositories failed) or error. */
    public function level(): string
    {
        if (self::CheckPartial === $this || self::CheckedAgainUnknown === $this) {
            return 'warning';
        }

        return $this->isError() ? 'error' : 'success';
    }

    public function message(): string
    {
        return match ($this) {
            self::SettingsSaved => __('Settings saved.', 'pc-theme-release'),
            self::TokenSaved => __('GitHub token saved (encrypted).', 'pc-theme-release'),
            self::TokenDeleted => __('GitHub token deleted.', 'pc-theme-release'),
            self::WebhookSecretSaved => __('Webhook secret saved (encrypted).', 'pc-theme-release'),
            self::WebhookSecretDeleted => __('Webhook secret deleted. Webhook deliveries are refused until a new one is set.', 'pc-theme-release'),
            self::Checked => __('GitHub checked. Update notices are refreshed.', 'pc-theme-release'),
            self::CheckFailed => __('Error: GitHub could not be checked. Update notices may be out of date:', 'pc-theme-release'),
            self::CheckPartial => __('Warning: GitHub was checked, but not for every theme or plugin. Their update notices may be out of date:', 'pc-theme-release'),
            self::CheckSkipped => __('Nothing was checked: choose the channel and set the GitHub token first.', 'pc-theme-release'),
            self::MappingAdded => __('Theme added. Now pick the tag that is installed now.', 'pc-theme-release'),
            self::MappingAddedNoTags => __('Theme added. No tag list yet: the installed tag can be picked here after the channel and GitHub token are set and a check succeeded.', 'pc-theme-release'),
            self::MappingAddedNoChannelTag => __('Theme added. The repository has no tag for this channel yet. Staging takes tags with a suffix, such as v1.2.3-rc.1; production takes tags without one, such as v1.2.3.', 'pc-theme-release'),
            self::MappingRemoved => __('Theme removed from ProCoders Release. Its files were not touched.', 'pc-theme-release'),
            self::TagSeeded => __('Installed tag recorded.', 'pc-theme-release'),
            self::Unfrozen => __('Theme unfrozen. Newer tags are offered again.', 'pc-theme-release'),
            self::HostConfirmed => __('Site address confirmed.', 'pc-theme-release'),
            self::InvalidChannel => __('Error: choose Staging or Production.', 'pc-theme-release'),
            self::InvalidBranch => __('Error: a branch name may contain letters, digits, ".", "_", "-" and "/" (up to 255 characters).', 'pc-theme-release'),
            self::InvalidToken => __('Error: the token must be a fine-grained personal access token: it starts with github_pat_ and has 20–255 letters, digits and "_". Nothing was saved.', 'pc-theme-release'),
            self::InvalidWebhookSecret => __('Error: the webhook secret must be at least 16 characters without control characters. Nothing was saved.', 'pc-theme-release'),
            self::SecretInConstant => __('Error: this secret is defined in wp-config.php; change it there.', 'pc-theme-release'),
            self::WeakSalts => __('Error: AUTH_KEY / SECURE_AUTH_KEY in wp-config.php are missing or weak, so secrets cannot be stored safely. Define PC_THEME_RELEASE_GITHUB_TOKEN / PC_THEME_RELEASE_WEBHOOK_SECRET in wp-config.php instead.', 'pc-theme-release'),
            self::InvalidRepo => __('Error: enter the repository as owner/repo.', 'pc-theme-release'),
            self::ThemeNotInstalled => __('Error: choose an installed theme.', 'pc-theme-release'),
            self::ThemeAlreadyMapped => __('Error: this theme is already managed.', 'pc-theme-release'),
            self::RepoAlreadyMapped => __('Error: this repository is already mapped to another theme or plugin.', 'pc-theme-release'),
            self::TagNotInChannel => __('Error: that tag is not a tag of this site\'s channel. Run Check now and try again.', 'pc-theme-release'),
            self::TagAlreadyRecorded => __('Error: an installed tag is already recorded for this theme. Nothing was changed.', 'pc-theme-release'),
            self::MappingGone => __('Error: this theme is no longer managed.', 'pc-theme-release'),
            self::ItemUnavailable => __('Error: the theme is missing on disk or managed by Git Updater.', 'pc-theme-release'),
            self::RollbackTargetGone => __('Error: that tag is no longer available for this channel. Nothing was installed.', 'pc-theme-release'),
            self::RollbackTargetChanged => __('Error: the tag now points to a different commit than the one you confirmed. Review it again. Nothing was installed.', 'pc-theme-release'),
            self::SwitchTargetChanged => __('Error: the newest tag of this channel changed since you reviewed it. Review it again. Nothing was installed.', 'pc-theme-release'),
            self::SwitchNotNeeded => __('Error: the installed tag already belongs to this channel, or this channel has no tag to install. Nothing was installed.', 'pc-theme-release'),
            self::ItemFrozen => __('Error: the theme is frozen. Unfreeze it first. Nothing was installed.', 'pc-theme-release'),
            self::ItemUpdating => __('Error: this item is being updated. Try again when it finishes.', 'pc-theme-release'),
            self::InstallRunning => __('Error: another update or rollback is still running, or one was stopped before it finished (its lock ends 10 minutes after it started). Wait a few minutes, reload this page, then try again.', 'pc-theme-release'),
            self::FileModsDisallowed => __('Error: file modifications are disabled on this site (DISALLOW_FILE_MODS).', 'pc-theme-release'),
            self::HostChanged => __('Error: the site address changed. Confirm this site first (top of the screen).', 'pc-theme-release'),
            self::ItemSecretGenerated => self::secretGeneratedText(PackageType::Theme),
            self::WebhookSecretInUse => __('Error: a theme or plugin still uses the shared webhook secret. Generate its own secret first (Webhook setup… on its row of the Themes & Plugins tab). Nothing was deleted.', 'pc-theme-release'),
            self::StrictVersionOn => __('Strict version check is on. An update whose Version (a theme\'s style.css, a plugin\'s main file) differs from its tag is refused and logged.', 'pc-theme-release'),
            self::StrictVersionOff => __('Strict version check is off. An update whose Version (a theme\'s style.css, a plugin\'s main file) differs from its tag installs, and the difference is logged.', 'pc-theme-release'),
            self::VersionRefused => __('Error: the strict version check refused this tag (the package\'s Version differs from the tag). Nothing was installed.', 'pc-theme-release'),
            self::PluginAdded => __('Plugin added. Pick the tag that is installed now if none was recorded.', 'pc-theme-release'),
            self::PluginAddedNoChannelTag => __('Plugin added. The repository has no tag for this channel yet. Staging takes tags with a suffix, such as v1.2.3-rc.1; production takes tags without one, such as v1.2.3.', 'pc-theme-release'),
            self::PluginInstalled => __('Plugin installed from its repository. It is not active: activate it on the Plugins screen.', 'pc-theme-release'),
            self::PluginRemoved => __('Plugin removed from ProCoders Release. Its files and activation were not touched.', 'pc-theme-release'),
            self::PluginNotInstalled => __('Error: choose an installed plugin in its own folder (not a single-file, must-use or drop-in plugin, and not ProCoders Release itself).', 'pc-theme-release'),
            self::PluginAlreadyMapped => __('Error: this plugin is already managed.', 'pc-theme-release'),
            self::PluginGitUpdater => __('Error: this plugin has a GitHub Plugin URI header, so Git Updater manages it. Remove the header to manage it here.', 'pc-theme-release'),
            self::PluginForeignUpdateUri => __('Error: this plugin\'s Update URI names another host or repository, so another updater manages it.', 'pc-theme-release'),
            self::PluginFolderExists => __('Error: a plugin folder with the repository\'s name already exists. Add the installed plugin instead. Nothing was installed.', 'pc-theme-release'),
            self::NoChannelTag => __('Error: the repository has no tag of this site\'s channel yet. Staging takes tags with a suffix, such as v1.2.3-rc.1; production takes tags without one, such as v1.2.3. Nothing was installed.', 'pc-theme-release'),
            self::NoVersionTags => __('Error: none of the repository\'s tags is a version tag. Tags must look like v1.2.3 (vX.Y.Z; three numbers), with a suffix such as v1.2.3-rc.1 for staging. Nothing was installed.', 'pc-theme-release'),
            self::ItemSecretDeleted => __('Webhook secret deleted. Deliveries for this item now need the shared secret from the Channel & GitHub tab, or are refused.', 'pc-theme-release'),
            self::InstallFailed => __('Error: WordPress could not install the package. Nothing was mapped.', 'pc-theme-release'),
            self::ItemTokenSaved => __('Own token saved (encrypted). This item now uses only its own token.', 'pc-theme-release'),
            self::ItemTokenDeleted => __('Own token removed. This item uses the shared token again.', 'pc-theme-release'),
            self::OfferedAgain => __('The failed tag is offered again.', 'pc-theme-release'),
            self::CheckedAgainOk => __('Checked again: the site works with the installed version.', 'pc-theme-release'),
            self::CheckedAgainFatal => __('Error: checked again, the site shows a fatal error with the installed version. Roll back to an earlier version.', 'pc-theme-release'),
            self::CheckedAgainUnknown => __('Checked again: the check still could not tell whether the site works. The row stays "Not verified".', 'pc-theme-release'),
            self::ItemBranchesSaved => __('Branches saved. Only tags in the branch of this site\'s channel are offered.', 'pc-theme-release'),
            self::ThemeFolderChanged => __('Theme folder changed. The repository, its own token, its webhook secret and its branches moved with it; nothing changes on GitHub. Pick the tag that is installed in this folder.', 'pc-theme-release'),
            self::ThemeFolderPending => __('Error: an update of this theme is still being checked. Wait a few minutes, reload this page, then try again. Nothing was changed.', 'pc-theme-release'),
            self::ItemTokenUnreadable => __('Error: the own token of this theme cannot be read here (the site address or the keys in wp-config.php changed), so it cannot move. Enter the token again or remove it first. Nothing was changed.', 'pc-theme-release'),
            self::ItemSecretUnreadable => __('Error: the webhook secret of this theme cannot be read here (the keys in wp-config.php changed), so it cannot move. Generate a new one first. Nothing was changed.', 'pc-theme-release'),
            self::NetworkActivationRequired => __('Error: on a multisite network ProCoders Release must be network-activated to manage plugins.', 'pc-theme-release'),
            default => __('Error: the action failed.', 'pc-theme-release'),
        };
    }

    /**
     * The message for an item of $type (e2e fixes #6): the codes that name the item say "plugin" for a plugin; every
     * other code, and a theme, gets message().
     */
    public function textFor(?PackageType $type): string
    {
        if (PackageType::Plugin !== $type) {
            return $this->message();
        }

        return match ($this) {
            self::ItemSecretGenerated => self::secretGeneratedText(PackageType::Plugin),
            self::MappingAddedNoTags => __('Plugin added. No tag list yet: the installed tag can be picked here after the channel and GitHub token are set and a check succeeded.', 'pc-theme-release'),
            self::Unfrozen => __('Plugin unfrozen. Newer tags are offered again.', 'pc-theme-release'),
            self::TagAlreadyRecorded => __('Error: an installed tag is already recorded for this plugin. Nothing was changed.', 'pc-theme-release'),
            self::MappingGone => __('Error: this plugin is no longer managed.', 'pc-theme-release'),
            self::ItemUnavailable => __('Error: the plugin is missing on disk or managed by another updater.', 'pc-theme-release'),
            self::ItemFrozen => __('Error: the plugin is frozen. Unfreeze it first. Nothing was installed.', 'pc-theme-release'),
            default => $this->message(),
        };
    }

    /** The message of ItemSecretGenerated for the item's type (review 2, C1): it names a theme or a plugin. */
    public static function secretGeneratedText(PackageType $type): string
    {
        return PackageType::Plugin === $type
            ? __('New webhook secret generated for this plugin. Copy it into the webhook on GitHub now: it is shown only this once. Any previous secret of this plugin no longer works.', 'pc-theme-release')
            : __('New webhook secret generated for this theme. Copy it into the webhook on GitHub now: it is shown only this once. Any previous secret of this theme no longer works.', 'pc-theme-release');
    }
}
