<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease;

use ProCoders\ThemeRelease\Core\Config\SiteContext;
use ProCoders\ThemeRelease\Core\GitHub\GitHubClient;
use ProCoders\ThemeRelease\Core\GitHub\WpHttpClient;
use ProCoders\ThemeRelease\Core\Security\ItemTokens;
use ProCoders\ThemeRelease\Core\Security\Secrets;
use ProCoders\ThemeRelease\Core\Security\SecretVault;
use ProCoders\ThemeRelease\Core\Support\Environment;
use ProCoders\ThemeRelease\Core\Support\Storage;
use ProCoders\ThemeRelease\Domain\Release\Checker;
use ProCoders\ThemeRelease\Domain\Release\StateStore;
use ProCoders\ThemeRelease\Domain\Release\StatusLog;
use ProCoders\ThemeRelease\Domain\Release\Tokens;
use ProCoders\ThemeRelease\Domain\Package\ItemStore;
use ProCoders\ThemeRelease\Domain\Package\PendingStore;
use ProCoders\ThemeRelease\Domain\Package\Plugins;
use ProCoders\ThemeRelease\Domain\SelfUpdate\Lookup;
use ProCoders\ThemeRelease\Domain\SelfUpdate\Source;
use ProCoders\ThemeRelease\Domain\Status\Health;
use ProCoders\ThemeRelease\Domain\Status\Offers;
use ProCoders\ThemeRelease\Domain\Package\MappingRepository;
use ProCoders\ThemeRelease\Domain\Package\Themes;
use ProCoders\ThemeRelease\Modules\Update\Module as UpdateModule;

/**
 * The shared services of one request, each built on first use and then shared by every module, so a
 * request that needs none of them (a frontend page view) builds none (footprint 1).
 */
final class Services
{
    private ?Storage $storage = null;
    private ?\ProCoders\ThemeRelease\Domain\Package\ProgressStore $progress = null;
    private ?Environment $env = null;
    private ?SecretVault $vault = null;
    private ?Secrets $secrets = null;
    private ?SiteContext $site = null;
    private ?Themes $themes = null;
    private ?MappingRepository $mappings = null;
    private ?StateStore $state = null;
    private ?StatusLog $log = null;
    private ?GitHubClient $github = null;
    private ?Offers $offers = null;
    private ?Checker $checker = null;
    private ?Health $health = null;
    private ?UpdateModule $update = null;
    private ?Lookup $selfUpdate = null;
    private ?Plugins $plugins = null;
    private ?ItemStore $items = null;
    private ?Tokens $tokens = null;
    private ?PendingStore $pending = null;

    public function storage(): Storage
    {
        return $this->storage ??= new Storage($this->recordRewrite(...));
    }

    /** An option a filter rewrote even after the repair write: logged by key only (option values hold secrets). */
    private function recordRewrite(string $key): void
    {
        $this->log()->add('option_rewritten', $key);
    }

    public function env(): Environment
    {
        return $this->env ??= new Environment();
    }

    public function vault(): SecretVault
    {
        return $this->vault ??= new SecretVault($this->env());
    }

    public function secrets(): Secrets
    {
        return $this->secrets ??= new Secrets($this->storage(), $this->env(), $this->vault());
    }

    public function site(): SiteContext
    {
        return $this->site ??= new SiteContext($this->storage(), $this->env(), $this->secrets());
    }

    public function themes(): Themes
    {
        return $this->themes ??= new Themes();
    }

    public function mappings(): MappingRepository
    {
        return $this->mappings ??= new MappingRepository($this->storage(), $this->themes(), $this->plugins());
    }

    /** The installed plugins; this plugin's own basename is never manageable (spec C11). */
    public function plugins(): Plugins
    {
        return $this->plugins ??= new Plugins(plugin_basename(dirname(__DIR__) . '/' . Source::MAIN_FILE));
    }

    public function items(): ItemStore
    {
        return $this->items ??= new ItemStore($this->storage());
    }

    public function pending(): PendingStore
    {
        return $this->pending ??= new PendingStore($this->storage());
    }

    public function tokens(): Tokens
    {
        return $this->tokens ??= new Tokens($this->items(), new ItemTokens($this->storage(), $this->vault()), $this->secrets(), $this->site());
    }

    public function state(): StateStore
    {
        return $this->state ??= new StateStore($this->storage());
    }

    public function log(): StatusLog
    {
        return $this->log ??= new StatusLog($this->storage(), $this->env());
    }

    public function github(): GitHubClient
    {
        return $this->github ??= new GitHubClient(new WpHttpClient(), $this->secrets(), $this->storage(), $this->env());
    }

    public function offers(): Offers
    {
        return $this->offers ??= new Offers($this->mappings(), $this->state(), $this->themes(), $this->site(), $this->plugins(), $this->items(), $this->tokens());
    }

    public function checker(): Checker
    {
        return $this->checker ??= new Checker($this->site(), $this->mappings(), $this->github(), $this->state(), $this->log(), $this->storage(), $this->env(), $this->tokens());
    }

    public function health(): Health
    {
        return $this->health ??= new Health($this->site(), $this->secrets(), $this->vault(), $this->state(), $this->env(), $this->offers(), $this->selfUpdate(), $this->tokens());
    }

    /** The Update module is a service too: the plugin screen's rollback and switch go through its installs(). */
    public function update(): UpdateModule
    {
        return $this->update ??= new UpdateModule($this->site(), $this->mappings(), $this->offers(), $this->github(), $this->themes(), $this->log(), $this->env(), $this->checker(), new \ProCoders\ThemeRelease\Modules\Update\WpCoreUpgrader(), $this->plugins(), new \ProCoders\ThemeRelease\Modules\Update\Verifier($this->mappings(), $this->items(), $this->pending(), $this->log(), $this->env(), $this->plugins(), new \ProCoders\ThemeRelease\Modules\Update\SiteProbe(new \ProCoders\ThemeRelease\Modules\Update\WpLoopbackClient(), $this->env(), $this->plugins())), $this->progress());
    }

    /** The plugin's own update lookup: no token, no theme setting (spec C10); the source comes from code or wp-config. */
    public function progress(): \ProCoders\ThemeRelease\Domain\Package\ProgressStore
    {
        return $this->progress ??= new \ProCoders\ThemeRelease\Domain\Package\ProgressStore($this->storage());
    }

    public function selfUpdate(): Lookup
    {
        return $this->selfUpdate ??= new Lookup(new WpHttpClient(), $this->storage(), $this->env(), Source::fromEnvironment($this->env()));
    }
}
