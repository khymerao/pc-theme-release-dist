<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease;

use ProCoders\ThemeRelease\Core\GitHub\TlsPolicy;
use ProCoders\ThemeRelease\Core\Support\Hooks;
use ProCoders\ThemeRelease\Modules\Admin\Module as AdminModule;
use ProCoders\ThemeRelease\Modules\Health\Module as HealthModule;
use ProCoders\ThemeRelease\Modules\Lifecycle\Module as LifecycleModule;
use ProCoders\ThemeRelease\Modules\SelfUpdate\Module as SelfUpdateModule;
use ProCoders\ThemeRelease\Modules\Update\Module as UpdateModule;
use ProCoders\ThemeRelease\Modules\Webhook\Module as WebhookModule;

/**
 * Composition root (`plugins_loaded`): each module registers its hooks with named static callbacks and
 * is built, with the shared services it needs, only when one of them fires. A frontend request builds
 * nothing and reads no option (footprint 1). Modules talk only through the shared services.
 */
final class Plugin
{
    public static function boot(): void
    {
        $s = new Services();
        // The plugin's own updates, before the inert gate: core's plugin update list is network-wide (spec C10).
        SelfUpdateModule::hook(static fn (): SelfUpdateModule => new SelfUpdateModule($s->selfUpdate()));
        // Its lookup runs on every site of a network, so TLS forcing (two filters, nothing built) comes first too.
        TlsPolicy::register();
        if (LifecycleModule::inert()) {
            LifecycleModule::registerInert();
            return;
        }
        LifecycleModule::hook(static fn (): LifecycleModule => new LifecycleModule($s->checker()));
        UpdateModule::hook(static fn (): UpdateModule => $s->update());
        WebhookModule::hook(static fn (): WebhookModule => new WebhookModule($s->site(), $s->secrets(), $s->checker(), $s->state(), $s->log(), $s->storage(), $s->env(), $s->mappings()));
        HealthModule::hook(static fn (): HealthModule => new HealthModule($s->health()));
        if (is_admin()) {
            AdminModule::hook(static fn (): AdminModule => new AdminModule($s->site(), $s->secrets(), $s->offers(), $s->themes(), $s->update()->installs(), $s->health(), $s->log(), $s->mappings(), $s->state(), $s->checker(), $s->env(), $s->tokens(), $s->pending(), $s->plugins(), $s->items(), $s->progress()));
        }
        // Other code may hook in from here (HOOKS.md); nothing is built for it.
        Hooks::action(Hooks::LOADED);
    }
}
