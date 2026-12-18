<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Admin;

use ProCoders\ThemeRelease\Core\Support\Environment;
use ProCoders\ThemeRelease\Core\Support\Hooks;
use ProCoders\ThemeRelease\Core\Support\ValidationError;
use ProCoders\ThemeRelease\Domain\Package\Mapping;
use ProCoders\ThemeRelease\Domain\Package\MappingRepository;
use ProCoders\ThemeRelease\Domain\Package\ProgressStore;
use ProCoders\ThemeRelease\Domain\Status\Offers;
use ProCoders\ThemeRelease\Modules\Update\InstallFlow;

/**
 * The Update now dialog's two admin-ajax requests (owner, 2026-12-18), each answered as JSON:
 *
 * - `pctr_update_now` (POST): runs the item's offered update in this request (InstallFlow::updateNow()); the page does
 *   not wait for the answer, it polls. A click while the item already updates attaches to that run.
 * - `pctr_update_progress` (GET): the item's progress record as the dialog shows it, with the row's Status words.
 *
 * Both carry the admin-post actions' guards: the method, the screen's capability rule, a nonce, the item's update
 * capability (plugins: also the network activation on a network). Nothing is cached.
 *
 * @phpstan-type Answer array{status: int, body: array<string, mixed>}
 */
final class UpdateRequests
{
    public const string START = 'pctr_update_now';
    public const string POLL = 'pctr_update_progress';

    public function __construct(
        private readonly MappingRepository $mappings,
        private readonly Offers $offers,
        private readonly InstallFlow $installs,
        private readonly ProgressStore $progress,
        private readonly Environment $env,
    ) {
    }

    /**
     * Runs the offered update of the request's item; the answer is the record as it ended (or the run it attached to).
     * Fires `pc_theme_release_admin_action` with 'update_done' or 'update_failed', or `…_admin_action_failed` with the
     * reason when nothing was started.
     *
     * @return Answer
     */
    public function start(Input $input): array
    {
        $key = $input->item();
        $answer = $this->run($input);
        $reason = $answer['body']['reason'] ?? null;
        if (is_string($reason)) {
            Hooks::action(Hooks::ADMIN_ACTION_FAILED, self::START, $reason, $key);
        } elseif (! ($answer['body']['attached'] ?? false)) {
            Hooks::action(Hooks::ADMIN_ACTION, self::START, ProgressStore::DONE === $answer['body']['state'] ? 'update_done' : 'update_failed', $key);
        }

        return $answer;
    }

    /** @return Answer */
    private function run(Input $input): array
    {
        $key = $input->item();
        $refused = $this->refusal('POST', $input);
        if (null !== $refused) {
            return $refused;
        }
        $mapping = $this->mappings->get($key);
        $run = $input->text('run');
        if (null === $mapping) {
            return self::refuse(404, 'mapping_gone', $key);
        }
        if (1 !== preg_match('/^[0-9a-f]{16,32}$/', $run)) {
            return self::refuse(400, 'invalid_run', $key);
        }
        // A second click, a second admin: the update that runs is the one to watch.
        $current = $this->view($mapping);
        if (ProgressStore::RUNNING === $current['state']) {
            return ['status' => 200, 'body' => ['attached' => true] + $current];
        }
        try {
            $this->installs->updateNow($key, $run);
        } catch (ValidationError $error) {
            $current = $this->view($mapping);
            if ('install_running' === $error->reason && ProgressStore::RUNNING === $current['state']) {
                return ['status' => 200, 'body' => ['attached' => true] + $current];
            }

            return self::refuse(self::statusOf($error->reason), $error->reason, $key);
        }

        return ['status' => 200, 'body' => $this->view($mapping)];
    }

    /** @return Answer */
    public function poll(Input $input): array
    {
        $refused = $this->refusal('GET', $input);
        if (null !== $refused) {
            return $refused;
        }
        $mapping = $this->mappings->get($input->item());

        return null === $mapping ? self::refuse(404, 'mapping_gone', $input->item()) : ['status' => 200, 'body' => $this->view($mapping)];
    }

    /**
     * The record as the dialog shows it: steps with their labels, the state ("stopped" for a run whose request died),
     * the reason, the messages (plain text) and the row's Status lines.
     *
     * @return array<string, mixed>
     */
    public function view(Mapping $mapping): array
    {
        $record = $this->progress->view($mapping->key, $this->env->now(), $this->installs->lockAlive());
        $steps = [];
        foreach (null === $record ? [] : $record['steps'] as $id => $state) {
            $steps[] = ['id' => $id, 'label' => ProgressStore::label($id), 'state' => $state];
        }

        return [
            'run' => null === $record ? '' : $record['run'],
            'state' => null === $record ? 'none' : $record['state'],
            'tag' => null === $record ? '' : $record['tag'],
            'steps' => $steps,
            'error' => null === $record ? '' : $record['error'],
            'details' => null === $record ? [] : $record['messages'],
            'status' => array_map(ProgressStore::plain(...), $this->offers->evaluate($mapping)->lines()),
        ];
    }

    /**
     * The guards both requests share, as an answer, or null when they pass.
     *
     * @return Answer|null
     */
    private function refusal(string $method, Input $input): ?array
    {
        if ($method !== $input->method) {
            return self::refuse(405, 'method', $input->item());
        }
        if (! Module::canManage() || false === wp_verify_nonce($input->nonce(), self::START)) {
            return self::refuse(403, 'not_allowed', $input->item());
        }
        $mapping = $this->mappings->get($input->item());
        if (null !== $mapping && ! UpdateDialog::mayUpdate($mapping->type)) {
            return self::refuse(403, 'not_allowed', $input->item());
        }

        return null;
    }

    private static function statusOf(string $reason): int
    {
        return match ($reason) {
            'mapping_gone' => 404,
            'file_mods_disallowed' => 403,
            default => 409,
        };
    }

    /** @return Answer */
    private static function refuse(int $status, string $reason, string $key): array
    {
        return ['status' => $status, 'body' => ['reason' => $reason, 'message' => self::message($reason), 'key' => $key]];
    }

    /** What the dialog says when nothing was started. */
    private static function message(string $reason): string
    {
        return match ($reason) {
            'install_running' => __('Another update or rollback is running. Try again when it finishes.', 'pc-theme-release'),
            'not_offered' => __('This update is not offered any more. Close this window to see the current state. Nothing was installed.', 'pc-theme-release'),
            'needs_credentials' => __('This site asks for FTP or SSH details to change files. Use Update now without this window (reload the page).', 'pc-theme-release'),
            'file_mods_disallowed' => __('File modifications are disabled on this site (DISALLOW_FILE_MODS).', 'pc-theme-release'),
            'mapping_gone' => __('This item is not managed any more. Nothing was installed.', 'pc-theme-release'),
            'method', 'invalid_run' => __('The request was not valid. Reload the page and try again.', 'pc-theme-release'),
            default => __('Sorry, you are not allowed to do that.', 'pc-theme-release'),
        };
    }
}
