<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Admin;

use ProCoders\ThemeRelease\Core\Config\SiteContext;
use ProCoders\ThemeRelease\Core\Support\Environment;
use ProCoders\ThemeRelease\Core\Support\PackageType;
use ProCoders\ThemeRelease\Core\Support\ValidationError;
use ProCoders\ThemeRelease\Domain\Package\MappingRepository;
use ProCoders\ThemeRelease\Domain\Package\Plugins;
use ProCoders\ThemeRelease\Domain\Package\Themes;
use ProCoders\ThemeRelease\Domain\Release\ChannelRelease;
use ProCoders\ThemeRelease\Domain\Status\ItemStatus;
use ProCoders\ThemeRelease\Domain\Status\Offers;
use ProCoders\ThemeRelease\Modules\Update\InstallFlow;

/**
 * The rollback / switch confirmation and commit views a theme row or a plugin row leads to (review 2, C1: its own
 * class, not the Themes tab). The confirmation is the item's own: its type (from the mapping) names it, and its Back
 * and Cancel return to the item's tab.
 */
final class ConfirmationView
{
    public function __construct(
        private readonly SiteContext $site,
        private readonly Offers $offers,
        private readonly Themes $themes,
        private readonly Plugins $plugins,
        private readonly InstallFlow $installs,
        private readonly MappingRepository $mappings,
    ) {
    }

    public function renderRollbackConfirmation(string $key, string $tag, ?MessageCode $error): void
    {
        $type = $this->typeOf($key);
        $target = $this->confirmable($type, $error, fn (): ChannelRelease => $this->installs->target($key, $tag));
        if (null === $target) {
            return;
        }
        $status = $this->statusOf($key);
        $plugin = PackageType::Plugin === $type;
        // A newer tag of the channel is a version change, not a rollback (e2e fixes #4); either way the item is frozen.
        if (null !== $status && $status->isNewer($target)) {
            $this->renderConfirmation(
                __('Confirm version change', 'pc-theme-release'),
                $key,
                $type,
                $target,
                $plugin
                    ? __('After the install the plugin is frozen: no update notices until you unfreeze it.', 'pc-theme-release')
                    : __('After the install the theme is frozen: no update notices until you unfreeze it.', 'pc-theme-release'),
                Action::Rollback,
                __('Install and freeze', 'pc-theme-release'),
            );
            return;
        }
        $this->renderConfirmation(
            __('Confirm rollback', 'pc-theme-release'),
            $key,
            $type,
            $target,
            $plugin
                ? __('After the rollback the plugin is frozen: no update notices until you unfreeze it.', 'pc-theme-release')
                : __('After the rollback the theme is frozen: no update notices until you unfreeze it.', 'pc-theme-release'),
            Action::Rollback,
            __('Roll back and freeze', 'pc-theme-release'),
        );
    }

    /** "Switch to <channel>": same confirmation as the rollback, installs the newest channel tag, never freezes. */
    public function renderSwitchConfirmation(string $key, ?MessageCode $error): void
    {
        $type = $this->typeOf($key);
        $target = $this->confirmable($type, $error, fn (): ChannelRelease => $this->installs->switchTarget($key));
        if (null === $target) {
            return;
        }
        $channel = $this->site->channel();
        $name = null === $channel ? '' : $channel->lowerLabel();
        $this->renderConfirmation(
            /* translators: %s: channel name (staging or production). */
            sprintf(__('Confirm switch to %s', 'pc-theme-release'), $name),
            $key,
            $type,
            $target,
            PackageType::Plugin === $type
                /* translators: %s: channel name. */
                ? sprintf(__('The installed tag does not belong to the %1$s channel. This installs the newest %1$s tag. The plugin is not frozen: newer %1$s tags are offered as usual.', 'pc-theme-release'), $name)
                /* translators: %s: channel name. */
                : sprintf(__('The installed tag does not belong to the %1$s channel. This installs the newest %1$s tag. The theme is not frozen: newer %1$s tags are offered as usual.', 'pc-theme-release'), $name),
            Action::SwitchChannel,
            /* translators: %s: channel name. */
            sprintf(__('Switch to %s', 'pc-theme-release'), $name),
        );
    }

    /** POST of the rollback confirmation (guarded by Module::guardScreenPost()). */
    public function commitRollback(Input $input): void
    {
        $key = $input->item();
        $tag = $input->text('tag');
        try {
            $result = $this->installs->commit($key, $tag, $input->text('sha'));
        } catch (ValidationError $error) {
            $this->renderRollbackConfirmation($key, $tag, MessageCode::fromReason($error->reason));
            return;
        }
        self::renderInstallResult($result, $this->typeOf($key));
    }

    /** POST of the switch confirmation (guarded by Module::guardScreenPost()). */
    public function commitSwitch(Input $input): void
    {
        $key = $input->item();
        try {
            $result = $this->installs->commitSwitch($key, $input->text('tag'), $input->text('sha'));
        } catch (ValidationError $error) {
            // Shows the difference (a fresh preview) or why nothing can be installed any more.
            $this->renderSwitchConfirmation($key, MessageCode::fromReason($error->reason));
            return;
        }
        self::renderInstallResult($result, $this->typeOf($key));
    }

    /** The type of the item a confirmation is about: its mapping's (a key no mapping holds: its form's). */
    private function typeOf(string $key): PackageType
    {
        return $this->mappings->typeOf($key);
    }

    /**
     * The target to confirm, or null after showing why there is none: installs are disabled here, or
     * the target is gone (the refusal's message once, under the commit's own error when it differs).
     *
     * @param \Closure(): ChannelRelease $target
     */
    private function confirmable(PackageType $type, ?MessageCode $error, \Closure $target): ?ChannelRelease
    {
        if (null !== $error) {
            View::notice('error', $error->textFor($type));
        }
        if (! View::installsAllowed($type)) {
            View::notice('error', View::installsDisabledText($type), false);
            View::backLink(Tab::of($type), View::backText());
            return null;
        }
        try {
            return $target();
        } catch (ValidationError $failure) {
            $code = MessageCode::fromReason($failure->reason);
            if ($code !== $error) {
                View::notice('error', $code->textFor($type));
            }
            View::backLink(Tab::of($type), View::backText());
            return null;
        }
    }

    /**
     * The shared confirmation screen of a theme or plugin: what is installed now, what will be installed, one primary
     * button; it posts to and cancels back to the item's tab.
     */
    private function renderConfirmation(string $heading, string $key, PackageType $type, ChannelRelease $target, string $note, Action $action, string $button): void
    {
        $status = $this->statusOf($key);
        $plugin = PackageType::Plugin === $type;
        $tab = Tab::of($type);
        echo '<h2>' . esc_html($heading) . '</h2>';
        echo '<table class="form-table" role="presentation"><tbody>';
        View::valueRow($plugin ? __('Plugin', 'pc-theme-release') : __('Theme', 'pc-theme-release'), ($plugin ? $this->plugins->name($key) : $this->themes->name($key)) . ' (' . $key . ')');
        View::valueRow(__('Installed now', 'pc-theme-release'), null === $status ? '—' : $status->installedLabel);
        View::valueRow(__('Will install', 'pc-theme-release'), $target->tag . ' · ' . substr($target->sha, 0, 7) . (null === $target->date ? '' : ' · ' . Environment::date('Y-m-d H:i', $target->date)));
        echo '</tbody></table><p>' . esc_html($note) . '</p>';
        View::screenFormStart($action, $tab);
        echo '<input type="hidden" name="item" value="' . esc_attr($key) . '">'
            . '<input type="hidden" name="tag" value="' . esc_attr($target->tag) . '"><input type="hidden" name="sha" value="' . esc_attr($target->sha) . '">';
        View::submit($button, 'primary', false);
        echo ' <a class="button" href="' . esc_url($tab->url()) . '">' . esc_html__('Cancel', 'pc-theme-release') . '</a></form>';
    }

    private static function renderInstallResult(bool|\WP_Error $result, PackageType $type): void
    {
        if (true !== $result) {
            View::notice('error', MessageCode::Failed->message());
        }
        View::backLink(Tab::of($type), View::backText(), true);
    }

    /** The one item's status (review 3 #10: not every item's). */
    private function statusOf(string $key): ?ItemStatus
    {
        $mapping = $this->mappings->get($key);

        return null === $mapping ? null : $this->offers->evaluate($mapping);
    }
}
