<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Admin;

use ProCoders\ThemeRelease\Core\Config\Channel;
use ProCoders\ThemeRelease\Core\Config\SiteContext;
use ProCoders\ThemeRelease\Core\Security\SecretKind;
use ProCoders\ThemeRelease\Core\Security\Secrets;
use ProCoders\ThemeRelease\Core\Support\Environment;
use ProCoders\ThemeRelease\Core\Support\FileTree;
use ProCoders\ThemeRelease\Core\Support\Hooks;
use ProCoders\ThemeRelease\Core\GitHub\RepoName;
use ProCoders\ThemeRelease\Core\Support\PackageType;
use ProCoders\ThemeRelease\Core\Support\ValidationError;
use ProCoders\ThemeRelease\Domain\Package\ItemStore;
use ProCoders\ThemeRelease\Domain\Package\Mapping;
use ProCoders\ThemeRelease\Domain\Package\PendingStore;
use ProCoders\ThemeRelease\Domain\Package\Plugins;
use ProCoders\ThemeRelease\Domain\Release\Checker;
use ProCoders\ThemeRelease\Domain\Release\Tokens;
use ProCoders\ThemeRelease\Domain\Release\SemVer;
use ProCoders\ThemeRelease\Domain\Release\StateStore;
use ProCoders\ThemeRelease\Domain\Release\StatusLog;
use ProCoders\ThemeRelease\Domain\Release\UpdateTransient;
use ProCoders\ThemeRelease\Domain\Status\DeliveryHealth;
use ProCoders\ThemeRelease\Domain\Status\Health;
use ProCoders\ThemeRelease\Domain\Status\Offers;
use ProCoders\ThemeRelease\Domain\Status\ItemStatus;
use ProCoders\ThemeRelease\Domain\Package\InstallRecord;
use ProCoders\ThemeRelease\Domain\Package\MappingRepository;
use ProCoders\ThemeRelease\Domain\Package\ProgressStore;
use ProCoders\ThemeRelease\Domain\Package\Themes;
use ProCoders\ThemeRelease\Domain\Package\VersionRefusal;
use ProCoders\ThemeRelease\Modules\Update\InstallFlow;

/**
 * The admin-post.php handlers of the plugin screen: each one is guarded, changes one thing and
 * redirects back to its tab with a message code.
 */
final class Actions
{
    public function __construct(
        private readonly SiteContext $site,
        private readonly Secrets $secrets,
        private readonly MappingRepository $mappings,
        private readonly StateStore $state,
        private readonly Offers $offers,
        private readonly Checker $checker,
        private readonly StatusLog $log,
        private readonly Environment $env,
        private readonly Themes $themes,
        private readonly InstallFlow $installs,
        private readonly Tokens $tokens,
        private readonly PendingStore $pending,
        private readonly Plugins $plugins,
        private readonly ItemStore $items,
        private readonly ProgressStore $progress,
    ) {
    }

    /** admin_post_{action} entry point. */
    public function dispatch(): void
    {
        $current = current_action();
        $action = is_string($current) ? (string) preg_replace('/^admin_post_/', '', $current) : '';
        $this->handle($action, Input::fromGlobals());
    }

    public function handle(string $name, Input $input): never
    {
        $action = Action::tryFrom($name);
        if (null === $action || $action->postsToScreen()) {
            Module::deny(400);
        }
        Module::guard($action, $input);
        // A row action on a plugin also needs the plugin capabilities, and answers on Plugins. The type is the mapping's;
        // a key no mapping holds (removed meanwhile) is judged by its form, so a plugin key never passes on theme rights.
        $tab = $action->tab();
        // Check now answers on Themes & Plugins, the only tab whose heading row has the button (Action::tab()).
        if ($action->actsOnItem() && PackageType::Plugin === $this->mappings->typeOf($input->item())) {
            Module::requirePluginCaps(false);
            $tab = Tab::Plugins;
        }
        $context = $action->carriesItem() ? [Action::ITEM_CONTEXT_KEY => $input->item()] : [];
        $item = $action->actsOnItem() ? $input->item() : '';
        try {
            $code = $this->run($action, $input);
        } catch (ValidationError $error) {
            Hooks::action(Hooks::ADMIN_ACTION_FAILED, $action->value, $error->reason, $item);
            $keep = $context;
            foreach ($action->keptFields() as $field) {
                $keep[$field] = $input->text($field);
            }
            if ('' !== $action->formMarker()) {
                $keep['form'] = $action->formMarker();
            }
            Module::redirect(MessageCode::fromReason($error->reason), $tab, $keep, $action->errorView());
        }
        if (Action::ChangeThemeFolder === $action) {
            // The theme is now managed in the folder it moved to: the answer is about that one.
            $context = [Action::ITEM_CONTEXT_KEY => $input->text(ThemeFolder::FIELD)];
        }
        // Done and stored: an audit trail or a notification may follow (nothing secret is passed).
        Hooks::action(Hooks::ADMIN_ACTION, $action->value, $code->value, $item);
        Module::redirect($code, $tab, $context);
    }

    /** @throws ValidationError */
    private function run(Action $action, Input $input): MessageCode
    {
        return match ($action) {
            Action::SaveSettings => $this->saveSettings($input),
            Action::SaveToken => $this->saveSecret(SecretKind::Token, $input->secret('token'), MessageCode::TokenSaved),
            Action::DeleteToken => $this->deleteSecret(SecretKind::Token, MessageCode::TokenDeleted),
            Action::SaveWebhookSecret => $this->rekeyed(fn (): MessageCode => $this->saveSecret(SecretKind::WebhookSecret, $input->secret('webhook_secret'), MessageCode::WebhookSecretSaved)),
            Action::DeleteWebhookSecret => $this->rekeyed(fn (): MessageCode => $this->deleteGlobalWebhookSecret()),
            Action::CheckNow => $this->checkNow(),
            Action::AddMapping => $this->addItem(PackageType::Theme, $input),
            Action::RemoveMapping => $this->removeMapping($input->item()),
            Action::SeedTag => $this->seedTag($input->item(), $input->text('tag')),
            Action::Unfreeze => $this->unfreeze($input->item()),
            Action::ConfirmHost => $this->confirmHost($input),
            Action::GenerateItemSecret => $this->rekeyed(fn (): MessageCode => $this->generateItemSecret($input->item())),
            Action::SaveStrictVersion => $this->saveStrictVersion('1' === $input->text('strict_version')),
            Action::AddPlugin => $this->addItem(PackageType::Plugin, $input),
            Action::InstallPlugin => $this->installPlugin($input),
            Action::SaveItemToken => $this->saveItemToken($input->item(), $input->secret('item_token')),
            Action::DeleteItemToken => $this->deleteItemToken($input->item()),
            Action::OfferAgain => $this->offerAgain($input->item()),
            Action::CheckAgain => $this->checkAgain($input->item()),
            Action::DeleteItemSecret => $this->rekeyed(fn (): MessageCode => $this->deleteItemSecret($input->item())),
            Action::SaveItemBranches => $this->saveItemBranches($input->item(), $input),
            Action::ChangeThemeFolder => $this->changeThemeFolder($input->item(), $input->text(ThemeFolder::FIELD)),
            default => throw new \LogicException('Not an admin-post action: ' . $action->value),
        };
    }

    /** @throws ValidationError */
    private function saveSettings(Input $input): MessageCode
    {
        $fromConstant = $this->site->settings()->channelFromConstant;
        if ($this->site->hostChanged() && ! $fromConstant) {
            // A cloned site must go through the confirmation, which also drops the copied secrets.
            throw new ValidationError('host_changed');
        }
        $channel = $fromConstant ? null : self::requireChannel($input);
        $this->site->save($channel, $input->text('staging_branch'), $input->text('production_branch'));
        UpdateTransient::refresh();

        return MessageCode::SettingsSaved;
    }

    /**
     * A webhook secret write that forgets the receive time of every repository whose verifying secret it changes
     * (DeliveryHealth::rekey(), e2e notes review F1).
     *
     * @param \Closure(): MessageCode $change
     */
    private function rekeyed(\Closure $change): MessageCode
    {
        return DeliveryHealth::rekey($this->secrets, $this->state, $this->mappings->all(), $change);
    }

    /** @throws ValidationError */
    private function saveSecret(SecretKind $kind, string $value, MessageCode $saved): MessageCode
    {
        $this->secrets->save($kind, $value);

        return $saved;
    }

    private function deleteSecret(SecretKind $kind, MessageCode $deleted): MessageCode
    {
        $this->secrets->delete($kind);

        return $deleted;
    }

    private function checkNow(): MessageCode
    {
        $checked = $this->checker->checkAll('check_now');
        if (0 === $checked && ! $this->site->isOperational()) {
            return MessageCode::CheckSkipped;
        }
        // Judged from what this round stored, so a missing branch (no exception) and an unconfirmed branch
        // (a failed compare, kept as a warning) count as failures too.
        $statuses = $this->offers->all();
        $failed = count(ItemStatus::failures($statuses));
        if (0 === $failed) {
            return MessageCode::Checked;
        }

        return $failed < count($statuses) ? MessageCode::CheckPartial : MessageCode::CheckFailed;
    }

    /**
     * Add theme and Add plugin, one body (fable review 3 #5): store the mapping (a public repository is refused before
     * anything is stored, audit N1; without a token the id is learnt at the next check), offer the item's secret, check
     * the repository, then answer with one of three outcomes: a tag list to pick from, no tag of this channel, or no
     * tag list yet. A plugin is adopted as installed (spec D6): no record until a tag is picked or installed.
     *
     * @throws ValidationError
     */
    private function addItem(PackageType $type, Input $input): MessageCode
    {
        $plugin = PackageType::Plugin === $type;
        if ($plugin) {
            Module::requireNetworkActivation();
        }
        $identify = $this->site->isOperational() ? [$this->checker, 'idForNewMapping'] : null;
        $branches = BranchSetup::fromInput($input);
        $mapping = $plugin
            ? $this->mappings->addPlugin($input->text('plugin'), $input->text('repo'), $branches, $identify)
            : $this->mappings->add($input->text('theme'), $input->text('repo'), $branches, $identify);
        // Themes keep 1.7.1's log rows (no detail).
        $this->log->add('mapping_added', $mapping->repo->full(), '', 0, self::pluginDetail($mapping));
        Hooks::action(Hooks::ITEM_ADDED, $mapping);
        $this->offerItemSecret($mapping);
        if ($this->site->isOperational()) {
            $this->checker->checkRepo($mapping->repo, 'mapping_added');
        }
        // Only promise a pick when the row will have a tag list to pick from.
        $status = $this->offers->evaluate($mapping);
        if ([] !== $status->state->releases) {
            return $plugin ? MessageCode::PluginAdded : MessageCode::MappingAdded;
        }
        if ($this->noChannelTag($status)) {
            return $plugin ? MessageCode::PluginAddedNoChannelTag : MessageCode::MappingAddedNoChannelTag;
        }

        return MessageCode::MappingAddedNoTags;
    }

    /**
     * Checked fine (same rule as Check now) but nothing to pick: the repository has no tag of this channel yet. Its
     * message names the tag format of each channel (item channel branches spec M3).
     */
    private function noChannelTag(ItemStatus $status): bool
    {
        // The row's Status rule (e2e fixes 2 #1, ItemStatus::noChannelTag()); a check stopped by the compare limit also
        // found no tag to pick, and its row has its own text for that.
        return $this->site->isOperational() && ($status->noChannelTag() || ($status->nothingConfirmed() && null === $status->problem()));
    }

    /** @throws ValidationError */
    private function removeMapping(string $key): MessageCode
    {
        // Its update runs now (a live lock): the run would record an item that is gone.
        $record = $this->progress->view($key, $this->env->now(), $this->installs->lockAlive());
        if (null !== $record && ProgressStore::RUNNING === $record['state']) {
            throw new ValidationError('item_updating');
        }
        $removed = $this->removeItem($key) ?? throw new ValidationError('mapping_gone');

        return PackageType::Plugin === $removed->type ? MessageCode::PluginRemoved : MessageCode::MappingRemoved;
    }

    /** A mapped plugin whose files WordPress deleted: its mapping and everything kept for it go (spec C12). */
    public function pluginDeleted(string $basename): void
    {
        $this->removeItem($basename);
    }

    /** The one removal path (Remove and deleted_plugin): the mapping, everything kept for it, its repository's state. */
    private function removeItem(string $key): ?Mapping
    {
        $removed = $this->mappings->remove($key);
        if (null === $removed) {
            return null;
        }
        $this->forgetItem($removed->key);
        $this->state->forgetRepo($removed->repo);
        // Themes keep 1.7.1's log rows (no detail).
        $this->log->add('mapping_removed', $removed->repo->full(), '', 0, self::pluginDetail($removed));
        UpdateTransient::refresh();
        Hooks::action(Hooks::ITEM_REMOVED, $removed);

        return $removed;
    }

    /**
     * Everything the plugin keeps for an item besides its mapping (spec C12): webhook secret, own token, item meta
     * (failed tag, verification), pending verification and its backup. Files and activation are never touched.
     */
    public function forgetItem(string $key): void
    {
        $this->secrets->deleteItemSecret($key);
        $this->tokens->removeOwn($key);
        $this->items->forget($key);
        $this->progress->delete($key);
        $pending = $this->pending->get($key);
        $this->pending->remove($key);
        $backup = is_array($pending) && is_string($pending['backup'] ?? null) ? $pending['backup'] : '';
        // Only a folder of the plugin's own backup form is ever deleted (FileTree checks it).
        FileTree::deleteBackup($backup);
    }

    /** @throws ValidationError */
    private function installPlugin(Input $input): MessageCode
    {
        Module::requireNetworkActivation();
        $repo = RepoName::fromInput($input->text('repo'));
        $basename = $this->installs->installFromRepository($repo, BranchSetup::fromInput($input));
        $mapping = $this->mappings->get($basename);
        if (null !== $mapping) {
            $this->offerItemSecret($mapping);
        }
        UpdateTransient::refresh();

        return MessageCode::PluginInstalled;
    }

    /**
     * The edit view's Save branches (item channel branches spec M2): stores both fields, then checks the repository
     * again at once, as Add does, because the stored offer only holds for the branch it was found on.
     *
     * @throws ValidationError
     */
    private function saveItemBranches(string $key, Input $input): MessageCode
    {
        $mapping = $this->mappings->saveBranches($key, BranchSetup::fromInput($input));
        $this->log->add('item_branches_saved', $mapping->repo->full(), '', 0, sprintf('%s staging:%s production:%s', $mapping->type->value, $mapping->branches->staging, $mapping->branches->production));
        if ($this->site->isOperational()) {
            $this->checker->checkRepo($mapping->repo, 'branches_saved');
        }
        UpdateTransient::refresh();

        return MessageCode::ItemBranchesSaved;
    }

    /**
     * Theme folder (owner, 2026-12-15): moves a managed theme to another installed theme folder with its repository,
     * own token, webhook secret and branches. Everything is read first and a value that cannot be carried (encrypted
     * for another site address or salts) refuses the move, so nothing is lost. Then the new folder's token and secret
     * are written, the mapping moves in one write (the repository is never unmapped, a webhook in between is still
     * accepted), and only then is the old folder's data forgotten. The repository's state stays: it is the same
     * repository.
     *
     * @throws ValidationError
     */
    private function changeThemeFolder(string $from, string $to): MessageCode
    {
        // Under the install lock: an update that starts meanwhile would check and record the folder being moved.
        return $this->installs->underLock(fn (): MessageCode => $this->moveThemeFolder($from, $to));
    }

    /** @throws ValidationError */
    private function moveThemeFolder(string $from, string $to): MessageCode
    {
        $mapping = $this->mappings->requireMovable($from, $to);
        if (null !== $this->pending->get($from)) {
            throw new ValidationError('theme_folder_pending');
        }
        $repo = $mapping->repo->full();
        $flagged = $this->tokens->usesOwn($from);
        $token = $this->tokens->ownToMove($mapping);
        $secret = $this->secrets->itemSecretToMove($from, $repo);
        try {
            $this->tokens->adoptOwn($to, $repo, $token, $flagged);
            if (null !== $secret) {
                $this->secrets->storeItemSecret($to, $repo, $secret);
            }
            $moved = $this->mappings->moveTheme($from, $to);
        } catch (ValidationError $error) {
            // "Nothing was changed": what was written for the new folder goes again.
            $this->tokens->removeOwn($to);
            $this->secrets->deleteItemSecret($to);
            throw $error;
        }
        $this->forgetItem($from);
        $this->log->add('theme_folder_changed', $repo, '', 0, 'from ' . $from . ' to ' . $to);
        if ($this->site->isOperational()) {
            $this->checker->checkRepo($moved->repo, 'theme_folder_changed');
        }
        UpdateTransient::refresh();

        return MessageCode::ThemeFolderChanged;
    }

    /** @throws ValidationError */
    private function saveItemToken(string $key, string $value): MessageCode
    {
        $mapping = $this->mappings->require($key);
        if ($this->site->hostChanged()) {
            throw new ValidationError('host_changed');
        }
        // Validated once, where it is stored (ItemTokens::save: the shared token's rule).
        $this->tokens->saveOwn($mapping, $value);
        $this->log->add('item_token_saved', $mapping->repo->full(), '', 0, $mapping->type->value);

        return MessageCode::ItemTokenSaved;
    }

    /** @throws ValidationError */
    private function deleteItemToken(string $key): MessageCode
    {
        $mapping = $this->mappings->require($key);
        $this->tokens->removeOwn($mapping->key);
        $this->log->add('item_token_deleted', $mapping->repo->full(), '', 0, $mapping->type->value);

        return MessageCode::ItemTokenDeleted;
    }

    /** "Offer again" (spec R11): forgets the tag that was rolled back automatically, so it is offered again. */
    private function offerAgain(string $key): MessageCode
    {
        $mapping = $this->mappings->require($key);
        $this->items->clearFailed($mapping->key);
        $this->items->clearVerification($mapping->key);
        $this->log->add('offered_again', $mapping->repo->full(), '', 0, self::pluginDetail($mapping));
        UpdateTransient::refresh();

        return MessageCode::OfferedAgain;
    }

    /**
     * "Check again" (R11): probes the site now and only marks the row; a fatal offers the manual rollback (the backup
     * of the update request is gone).
     *
     * @throws ValidationError
     */
    private function checkAgain(string $key): MessageCode
    {
        $mapping = $this->mappings->require($key);
        $state = $this->installs->checkAgain($mapping->key);
        $this->log->add('checked_again', $mapping->repo->full(), null === $mapping->record ? '' : $mapping->record->tag, 0, $state);

        return match ($state) {
            'pass' => MessageCode::CheckedAgainOk,
            'fatal' => MessageCode::CheckedAgainFatal,
            default => MessageCode::CheckedAgainUnknown,
        };
    }

    /**
     * Records the tag that is installed now. Only when nothing is recorded yet; it never rewrites a
     * record (audit S8).
     *
     * @throws ValidationError
     */
    private function seedTag(string $key, string $tag): MessageCode
    {
        $mapping = $this->mappings->require($key);
        if (null !== $mapping->record) {
            throw new ValidationError('tag_already_recorded');
        }
        $release = $this->offers->currentState($mapping)->release($tag) ?? throw new ValidationError('tag_not_in_channel');
        // The same comparison as an install (strict version check spec C7), against the installed Version header.
        $version = PackageType::Plugin === $mapping->type ? $this->plugins->version($mapping->key) : $this->themes->version($mapping->key);
        $mismatch = ! SemVer::matchesTag($release->tag, $version);
        $this->mappings->recordInstall($mapping->key, new InstallRecord($release->tag, $release->sha, $this->env->now(), $mismatch), $mapping->frozen);
        if ($mismatch) {
            $this->log->add('version_mismatch', $mapping->repo->full(), $release->tag, 0, VersionRefusal::detail($mapping->type, $version));
        }
        // The offer over the new record needs GitHub's word that the newer tag comes after it (audit N2).
        $this->checker->confirmAncestry($mapping->key);
        UpdateTransient::refresh();

        return MessageCode::TagSeeded;
    }

    /**
     * The strict version check (spec C1). Turning it off forgets every refusal, so refused tags are offered again
     * at once (C5); either way the update notices are rebuilt now.
     */
    private function saveStrictVersion(bool $on): MessageCode
    {
        $this->site->saveStrictVersion($on);
        if (! $on) {
            $this->mappings->clearRefusals();
        }
        UpdateTransient::refresh();

        return $on ? MessageCode::StrictVersionOn : MessageCode::StrictVersionOff;
    }

    /** @throws ValidationError */
    private function unfreeze(string $key): MessageCode
    {
        $mapping = $this->mappings->require($key);
        $this->mappings->setFrozen($mapping->key, false);
        $this->log->add('unfrozen', $mapping->repo->full(), '', 0, self::pluginDetail($mapping));
        $this->checker->confirmAncestry($mapping->key);
        UpdateTransient::refresh();

        return MessageCode::Unfrozen;
    }

    /** @throws ValidationError */
    private function confirmHost(Input $input): MessageCode
    {
        $current = $this->site->settings();
        if ($current->channelFromConstant) {
            $this->site->rebind();

            return MessageCode::HostConfirmed;
        }
        $channel = self::requireChannel($input);
        // A cloned database must not keep using the source site's secrets (spec call 14).
        $this->secrets->deleteStored();
        $this->site->save($channel, $current->stagingBranch, $current->productionBranch);
        UpdateTransient::refresh();

        return MessageCode::HostConfirmed;
    }

    /**
     * Generate secret / Generate new secret / Generate own secret (per-theme secret spec calls 1, 5, 9): everything
     * is checked again at submit; only this item's secret changes.
     *
     * @throws ValidationError
     */
    private function generateItemSecret(string $key): MessageCode
    {
        $mapping = $this->mappings->require($key);
        if ($this->site->hostChanged()) {
            throw new ValidationError('host_changed');
        }
        $this->issueItemSecret($mapping);

        return MessageCode::ItemSecretGenerated;
    }

    /**
     * Deletes the item's own webhook secret (e2e fixes #1): its deliveries then verify with the shared secret, or are
     * refused when there is none. Its own secret is read back as gone.
     *
     * @throws ValidationError
     */
    private function deleteItemSecret(string $key): MessageCode
    {
        $mapping = $this->mappings->require($key);
        $this->secrets->deleteItemSecret($mapping->key);
        $this->log->add('webhook_secret_deleted', $mapping->repo->full(), '', 0, self::pluginDetail($mapping));

        return MessageCode::ItemSecretDeleted;
    }

    /**
     * A new mapping (theme or plugin, added or installed) always gets its own webhook secret (spec call 5), shown once
     * on the next page. Not under the wp-config constant, not on an unconfirmed (cloned) site, and not with weak salts:
     * the Webhook setup panel offers it then, and says why.
     */
    private function offerItemSecret(Mapping $mapping): void
    {
        if ($this->secrets->source(SecretKind::WebhookSecret)->isConstant() || $this->site->hostChanged()) {
            return;
        }
        try {
            $this->issueItemSecret($mapping);
        } catch (ValidationError) {
            // Weak salts: the mapping stays.
        }
    }

    /** @throws ValidationError */
    private function issueItemSecret(Mapping $mapping): void
    {
        $repo = $mapping->repo->full();
        $secret = $this->secrets->generateItemSecret($mapping->key, $repo);
        $this->secrets->holdForDisplay(get_current_user_id(), $mapping->key, $repo, $secret);
        $this->log->add('webhook_secret_generated', $repo, '', 0, self::pluginDetail($mapping));
    }

    /** The log detail that says a row is about a plugin (fable review 3 #9); themes keep 1.7.1's rows (no detail). */
    private static function pluginDetail(Mapping $mapping): string
    {
        return PackageType::Plugin === $mapping->type ? PackageType::Plugin->value : '';
    }

    /**
     * The global (v1.5) secret may be deleted only while no theme relies on it (spec call 5), checked at submit.
     *
     * @throws ValidationError
     */
    private function deleteGlobalWebhookSecret(): MessageCode
    {
        if ($this->secrets->globalSecretInUse($this->mappings->repoNames())) {
            throw new ValidationError('webhook_secret_in_use');
        }

        return $this->deleteSecret(SecretKind::WebhookSecret, MessageCode::WebhookSecretDeleted);
    }

    /** @throws ValidationError */
    private static function requireChannel(Input $input): Channel
    {
        return Channel::fromValue($input->text('channel')) ?? throw new ValidationError('invalid_channel');
    }
}
