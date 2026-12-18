<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Admin;

use ProCoders\ThemeRelease\Core\Support\PackageType;
use ProCoders\ThemeRelease\Domain\Package\ProgressStore;
use ProCoders\ThemeRelease\Domain\Status\ItemStatus;

/**
 * "Update now" in the Available cell (owner, 2026-12-18): the offered update runs on the server (UpdateRequests) while a
 * modal dialog shows the plugin's own steps of it, read from the item's progress record. No page of core is framed, so
 * nothing in the dialog leads anywhere else. While the update runs the dialog cannot be dismissed; once it finished,
 * Close reloads the list so every cell shows the new state.
 *
 * The button is a link to core's single-item update page, so it works without JavaScript or `<dialog>`, and stays that
 * link on hosts whose filesystem needs FTP or SSH details (a quiet run cannot ask for them). A row whose item updates now,
 * whoever started it, shows «Updating…» with the current step instead, and its Show progress button opens the dialog on
 * that run. The dialog's small inline script is DESIGN.md's second JavaScript exception.
 */
final class UpdateDialog
{
    public const string ID = 'pctr-update';

    /** @var (\Closure(string): ?array{run: string, steps: array<string, string>, state: string})|null */
    private static ?\Closure $records = null;

    /**
     * How the rows read an item's progress record as the screen shows it (ProgressStore::view(), set by the Admin
     * module); without it no row shows a running update.
     *
     * @param (\Closure(string): ?array{run: string, steps: array<string, string>, state: string})|null $records
     */
    public static function watch(?\Closure $records): void
    {
        self::$records = $records;
    }

    /** Whether this row gets the button: an offer (not a channel switch), file changes allowed, core's update capability. */
    public static function allowed(ItemStatus $status): bool
    {
        if (null === $status->offer || null !== $status->switchTarget || null === $status->channel) {
            return false;
        }
        if (! wp_is_file_mod_allowed('pc_theme_release_install')) {
            return false;
        }

        return self::mayUpdate($status->isPlugin() ? PackageType::Plugin : PackageType::Theme);
    }

    /**
     * Core's update capability for the type: `update_plugins` / `update_themes`; on a network a super admin, and for a
     * plugin also ProCoders Release network-activated (Module::guardScreenPost()).
     */
    public static function mayUpdate(PackageType $type): bool
    {
        if (is_multisite() && (! is_super_admin() || (PackageType::Plugin === $type && ! Module::networkActive()))) {
            return false;
        }

        return current_user_can(PackageType::Plugin === $type ? 'update_plugins' : 'update_themes');
    }

    /** Whether the dialog runs the update (a direct filesystem); elsewhere the button stays core's page. */
    private static function quiet(): bool
    {
        return 'direct' === get_filesystem_method();
    }

    /**
     * The running update of a row, as the view shows it, or null.
     *
     * @return array{run: string, step: string}|null
     */
    private static function running(ItemStatus $status): ?array
    {
        $record = null === self::$records ? null : (self::$records)($status->mapping->key);
        if (null === $record || ProgressStore::RUNNING !== $record['state']) {
            return null;
        }
        $step = (string) array_search(ProgressStore::RUNNING, $record['steps'], true);

        return ['run' => $record['run'], 'step' => '' === $step ? '' : ProgressStore::label($step)];
    }

    /** @param array<array-key, ItemStatus> $statuses Whether a row has the button or a running update (the dialog is printed then). */
    public static function anyAllowed(array $statuses): bool
    {
        foreach ($statuses as $status) {
            if ((self::allowed($status) && self::quiet()) || null !== self::running($status)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The Available cell of a row whose item updates now: «Updating…», the current step and (with the update
     * capability) Show progress; '' when nothing runs.
     */
    public static function updating(ItemStatus $status, string $name): string
    {
        $running = self::running($status);
        if (null === $running) {
            return '';
        }
        $text = '' === $running['step']
            ? __('Updating…', 'pc-theme-release')
            /* translators: %s: the step that runs now, e.g. "Installing". */
            : sprintf(__('Updating… %s', 'pc-theme-release'), $running['step']);
        $html = esc_html($text);
        if (! self::mayUpdate($status->isPlugin() ? PackageType::Plugin : PackageType::Theme)) {
            return $html;
        }
        /* translators: %s: theme or plugin name. */
        $title = sprintf(__('Updating %s', 'pc-theme-release'), $name);

        return $html . '<br><a class="button button-small" href="' . esc_url(Tab::page()) . '"'
            . ' data-pctr-attach="' . esc_attr($status->mapping->key) . '"'
            . ' data-pctr-title="' . esc_attr($title) . '"'
            /* translators: %s: theme or plugin name. */
            . ' aria-label="' . esc_attr(sprintf(__('Show the update progress of %s', 'pc-theme-release'), $name)) . '">'
            . esc_html__('Show progress', 'pc-theme-release') . '</a>';
    }

    /** The "Update now" button of a row ('' when the row has none). */
    public static function button(ItemStatus $status, string $name): string
    {
        if (! self::allowed($status) || null === $status->offer) {
            return '';
        }
        $key = $status->mapping->key;
        /* translators: 1: theme or plugin name, 2: tag. */
        $title = sprintf(__('Updating %1$s to %2$s', 'pc-theme-release'), $name, $status->offer->tag);
        $dialog = self::quiet()
            ? ' data-pctr-update="' . esc_attr($key) . '" data-pctr-title="' . esc_attr($title) . '"'
            : '';

        return '<a class="button button-small" href="' . esc_url(self::singleUrl($status->isPlugin(), $key)) . '"' . $dialog
            /* translators: %s: theme or plugin name (the row actions' "<action> <name>" labels). */
            . ' aria-label="' . esc_attr(sprintf(__('Update %s', 'pc-theme-release'), $name)) . '">'
            . esc_html__('Update now', 'pc-theme-release') . '</a>';
    }

    /** Core's single-item update page, for a browser without JavaScript or `<dialog>`, and for FTP/SSH hosts. */
    public static function singleUrl(bool $plugin, string $key): string
    {
        $args = $plugin
            ? ['action' => 'upgrade-plugin', 'plugin' => rawurlencode($key), '_wpnonce' => wp_create_nonce('upgrade-plugin_' . $key)]
            : ['action' => 'upgrade-theme', 'theme' => rawurlencode($key), '_wpnonce' => wp_create_nonce('upgrade-theme_' . $key)];

        return add_query_arg($args, is_multisite() ? network_admin_url('update.php') : admin_url('update.php'));
    }

    /**
     * The dialog and its script, once, after the two tables: a title, the steps (an ordered list), one status line
     * (`role="status"`, announced), the messages under a collapsed Details, and Close. While the update runs Escape and
     * Close do nothing (`closedby="none"`, the Escape key blocked, and a close that happens anyway undone at once); the
     * page polls the progress about every 1.5 s, also across 503 answers (maintenance mode while a theme is copied) and
     * network errors; a permanent refusal of the poll (signed out, an expired nonce: 400, 403, 404) ends the waiting
     * with a message and an enabled Close instead of a dialog that cannot be left.
     * Once the record is final, Close reloads the list at $returnUrl.
     */
    public static function render(string $returnUrl): void
    {
        echo '<dialog id="' . esc_attr(self::ID) . '" class="pctr-update" aria-labelledby="pctr-update-title" closedby="none"'
            . ' data-pctr-ajax="' . esc_url(admin_url('admin-ajax.php')) . '" data-pctr-nonce="' . esc_attr(wp_create_nonce(UpdateRequests::START)) . '"'
            . ' data-pctr-return="' . esc_url($returnUrl) . '">'
            . '<h2 id="pctr-update-title"></h2>'
            . '<ol id="pctr-update-steps" class="pctr-update-steps"></ol>'
            . '<p id="pctr-update-status" role="status"></p>'
            . '<details id="pctr-update-details" hidden><summary>' . esc_html__('Details', 'pc-theme-release') . '</summary><pre></pre></details>'
            . '<p><button type="button" class="button" id="pctr-update-close">' . esc_html__('Close', 'pc-theme-release') . '</button></p></dialog>';
        $words = (string) wp_json_encode([
            'first' => ProgressStore::label('download'),
            'running' => __('Updating… Keep this window open until it finishes.', 'pc-theme-release'),
            'done' => __('Finished. Close this window to see the result in the table.', 'pc-theme-release'),
            'failed' => __('Failed:', 'pc-theme-release'),
            'stopped' => __('The update stopped before it finished.', 'pc-theme-release'),
            'error' => __('The update could not be started.', 'pc-theme-release'),
            'lost' => __('The progress can no longer be read (signed out, or this page expired). The update may still be running on the server: close this window to reload the page and see the result.', 'pc-theme-release'),
            's_done' => __('done', 'pc-theme-release'),
            's_running' => __('running', 'pc-theme-release'),
            's_failed' => __('failed', 'pc-theme-release'),
            's_pending' => __('waiting', 'pc-theme-release'),
        ]);
        $script = '(function(){var d=document.getElementById("pctr-update");if(!d||typeof d.showModal!=="function"||!window.fetch){return;}'
            . 'var W=' . $words . ',I={done:"yes",running:"update",failed:"warning",pending:"minus"},q=function(i){return document.getElementById(i);},'
            . 'h=q("pctr-update-title"),ol=q("pctr-update-steps"),st=q("pctr-update-status"),det=q("pctr-update-details"),pre=det.querySelector("pre"),c=q("pctr-update-close"),'
            . 'ajax=d.getAttribute("data-pctr-ajax"),nonce=d.getAttribute("data-pctr-nonce"),busy=false,settled=false,key="",run="",timer=0;'
            . 'function steps(a){ol.textContent="";a.forEach(function(s){var li=document.createElement("li"),m=document.createElement("span"),r=document.createElement("span");'
            . 'li.className="pctr-step-"+s.state;m.className="dashicons dashicons-"+(I[s.state]||"minus");m.setAttribute("aria-hidden","true");r.className="screen-reader-text";'
            . 'r.textContent=" ("+(W["s_"+s.state]||s.state)+")";li.appendChild(m);li.appendChild(document.createTextNode(" "+s.label));li.appendChild(r);ol.appendChild(li);});}'
            . 'function end(text){busy=false;clearTimeout(timer);c.disabled=false;st.textContent=text;c.focus();}'
            . 'function show(v){if(!v||!v.steps){return false;}if(!run&&v.run){run=v.run;}'
            . 'if(v.run!==run){if(settled){end(W.error);return true;}return false;}steps(v.steps);pre.textContent=(v.details||[]).join("\n");det.hidden=!(v.details||[]).length;'
            . 'if(v.state==="running"){return false;}end(v.state==="done"?W.done:(W[v.state]||W.stopped)+" "+(v.error||(v.status||[]).join(" ")));return true;}'
            . 'function poll(){clearTimeout(timer);timer=setTimeout(function(){fetch(ajax+"?action=' . UpdateRequests::POLL . '&item="+encodeURIComponent(key)+"&_wpnonce="+encodeURIComponent(nonce),{credentials:"same-origin",cache:"no-store"})'
            . '.then(function(r){if(r.status>=400&&r.status<500&&r.status!==408&&r.status!==429){end(W.lost);return null;}return r.ok?r.json():null;}).then(function(v){if(busy&&!show(v)){poll();}},function(){if(busy){poll();}});},1500);}'
            . 'function open(title,k,r,start){busy=true;settled=!start;key=k;run=r;h.textContent=title;c.disabled=true;st.textContent=W.running;det.hidden=true;steps([{label:W.first,state:"running"}]);d.showModal();poll();'
            . 'if(!start){return;}var b=new FormData();b.append("action","' . UpdateRequests::START . '");b.append("item",k);b.append("run",r);b.append("_wpnonce",nonce);'
            . 'fetch(ajax,{method:"POST",body:b,credentials:"same-origin"}).then(function(x){return x.json().then(function(v){return [x.status,v];});})'
            . '.then(function(a){settled=true;if(!busy){return;}if(a[0]!==200){steps([{label:W.first,state:"failed"}]);end(W.error+" "+(a[1].message||""));return;}run=a[1].run||run;show(a[1]);},function(){settled=true;});}'
            . 'function id(){var a=new Uint8Array(8);window.crypto.getRandomValues(a);return Array.prototype.map.call(a,function(n){return("0"+n.toString(16)).slice(-2);}).join("");}'
            . 'document.querySelectorAll("[data-pctr-update]").forEach(function(a){a.addEventListener("click",function(e){e.preventDefault();if(!busy){open(a.getAttribute("data-pctr-title"),a.getAttribute("data-pctr-update"),id(),true);}});});'
            . 'document.querySelectorAll("[data-pctr-attach]").forEach(function(a){a.addEventListener("click",function(e){e.preventDefault();if(!busy){open(a.getAttribute("data-pctr-title"),a.getAttribute("data-pctr-attach"),"",false);}});});'
            . 'd.addEventListener("keydown",function(e){if(busy&&e.key==="Escape"){e.preventDefault();}});'
            . 'd.addEventListener("cancel",function(e){if(busy){e.preventDefault();}});'
            . 'd.addEventListener("close",function(){if(busy){d.showModal();}else{window.location.href=d.getAttribute("data-pctr-return");}});'
            . 'c.addEventListener("click",function(){if(!busy){d.close();}});})();';
        echo '<script>' . $script . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed code and JSON-encoded fixed strings.
    }
}
