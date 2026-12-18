# ProCoders Theme Release

Themes and plugins from private or public GitHub repos as normal WordPress updates. WordPress 6.4+, PHP 8.3+.

## Setup

*ProCoders Release* (top-level admin menu; in Network Admin on a multisite network, for super admins). The old *Appearance -> Theme Release* address redirects there:

1. **Channel & GitHub** -> Channel: *Staging* or *Production*.
2. **Channel & GitHub** -> GitHub token (for private repositories; public ones work without it, see below). GitHub: *Settings -> Developer settings -> Personal access tokens -> Fine-grained tokens ->
   Generate new token*. Only fine-grained tokens (`github_pat_…`) are accepted. One token per site.
   - **Resource owner**: the organisation (or user) that owns the theme repositories. An organisation must allow
     fine-grained tokens; if it requires approval, an organisation owner approves the token (*Organisation settings ->
     Personal access tokens -> Pending requests*). Until then GitHub answers 403 / 404 for the private repositories.
   - **Repository access**: *Only select repositories*, including every theme repository of this site.
   - **Repository permissions**: **Contents: Read-only**, **Metadata: Read-only**, and **Webhooks: Read-only** for
     delivery alerts (optional).
   - **Account permissions**: none.
   - The **token owner** must be an admin of the repository for **Webhooks: Read-only** to read its webhooks.
3. **Themes & Plugins** -> **Add theme** (`owner/repo` or the GitHub URL), then **Record installed tag**.
   Private and public repositories are accepted. Each theme gets its **own webhook secret**; the page after **Add theme** shows it
   once in the theme's **Webhook setup** panel.
4. The webhook of each theme repository: **Webhook setup…** (link under the repository on **Themes & Plugins**, shown while no
   webhook of this site is known or the theme has no secret of its own). The panel is four numbered steps:
   1. **Secret**: generate it here and copy it (**Copy**); it is shown only once.
   2. **Open GitHub: Add webhook ↗** (a link to the repository's *Settings -> Webhooks -> Add webhook* page, in a new
      tab; only a repository owner or admin can add it). Without a secret it waits for step 1.
   3. On GitHub fill in **Payload URL** (**Copy**), *Content type* **application/json**, the **Secret** from step 1,
      and *Let me select individual events* -> **Branch or tag creation** and **Pushes**.
   4. Keep **Active**, click **Add webhook** on GitHub. GitHub sends a ping; **Health & log** shows whether deliveries
      arrive. **Close** closes the panel.

   Secret lost before pasting it, or wanted new: **Webhook setup…** -> **Generate new secret…** -> confirm. Only this
   theme's secret changes; edit the webhook on GitHub and paste the new one (deliveries are refused until then). No
   GitHub token with write access is ever needed.

Optional, in `wp-config.php`:

```php
define( 'PC_THEME_RELEASE_GITHUB_TOKEN', 'github_pat_…' );
define( 'PC_THEME_RELEASE_WEBHOOK_SECRET', '…' ); // openssl rand -hex 32; one secret for every theme
define( 'PC_THEME_RELEASE_CHANNEL', 'production' ); // or 'staging'
```

With `PC_THEME_RELEASE_WEBHOOK_SECRET` that one secret verifies every theme (paste it into each webhook); the per-theme
secrets and their buttons are not used then.

**Sites set up with 1.5.x or earlier (one shared secret):** nothing breaks on update. A theme without its own secret is still
verified with the shared secret (its panel says *Shared secret*). **Generate own secret…** gives it its own; edit the
webhook on GitHub and paste it, after which the shared secret no longer works for that theme. The shared secret stays
on the **Channel & GitHub** tab (replace or generate a new one) and can be deleted once no theme uses it.

## Public repositories

Public repositories work with or without a token. **Without any token** (no shared token, no own token for the item)
the plugin calls GitHub anonymously: GitHub then shows public repositories only, and allows 60 requests an hour per
server address (a check of one repository takes a few; set a token if the site has many items or checks often).
A private repository checked without a token shows "GitHub does not show repository …". Webhooks still work (the
secret is the plugin's own), but without a token the plugin cannot read the repository's webhook list, so the
Webhook delivery area counts only the deliveries the site received. A set token that cannot be used (invalid
wp-config constant, cannot be decrypted, an item's own token missing) is still an error, never replaced by anonymous
calls. The repository's GitHub id is still pinned when it is added: a repository deleted and created again under the
same name is refused.

## Tags

- Staging: tag with a suffix (`v1.2.0-rc.1`) on `develop`. The newest one in the branch is offered by its version
  alone, even when the branch was rebased or force-pushed since the installed tag.
- Production: tag without a suffix (`v1.2.0`) on `main`. A newer tag is offered only when GitHub confirms its commit
  comes after the installed one ("The newest tag is not newer than the installed commit" otherwise).
- Three or more numbers work: `v1.0.40.39`, `v1.0.40.39-rc.1`. `v1.0.40` < `v1.0.40.0` < `v1.0.40.1`.
- The prefix is optional and either case: `v1.4.10`, `V1.4.10` and `1.4.10` are the same version.
- The suffix comes after a dash, its number after a dot: `v1.1.2-rc.1`, not `v1.1.1rc-1` or `v1.1.2.rc-1`. A tag that
  starts like a version but is not one is ignored; while nothing is offered, the row's **Status** names it with the
  tag it most likely meant. Prefer `rc.10` to `rc-10`: after a dot the number compares as a number (`rc.10` > `rc.2`),
  inside `rc-10` as text (`rc-10` < `rc-2`).

**Branches per theme and per plugin.** `develop` and `main` are the site's branches (**Channel & GitHub** tab). A theme or plugin
that releases from other branches gets its own: **Staging branch** and **Production branch** on **Add theme** /
**Add plugin**, or later **Branches…** on the branch line of its **Repository** cell. Both are optional; an empty field
means the site's branch for that channel. The cell shows only the branch of this site's channel, marked *(override)* or
*(site default)*. Saving checks the item again at once; an offer found
on the old branch is withdrawn. Sites from 1.7.x or earlier: a theme's single *branch override* now fills both fields,
nothing to do. The old setting is still written (with the production branch), so going back to an older version keeps
working; that version uses the production branch for both channels.

The zip is the tagged commit, so the repo root must be the theme; drop dev files with `export-ignore` in the theme's `.gitattributes`.

`style.css` `Version` should be the tag's number (`v1.5.1` → `1.5.1`; a pre-release tag `v1.6.0-rc.1` may also say
`1.6.0`). When it differs, Health & log gets a `version_mismatch` line ("style.css 1.5.6") and the theme's row on Themes & Plugins a note.
With **GitHub → Strict version check** on, such an update (or channel switch) is refused instead, logged once as
`version_mismatch_refused`, and the tag is not offered again until it points to another commit, a newer tag appears, or
the check is turned off. Rollbacks are never refused. Themes that write the version at build time (a placeholder in the
repository) can never update with the check on.

## Use

- Rows of the **Themes** and **Plugins** tables: **Available** shows an update and where to install it; **Status** shows only what
  needs attention. "No tag of the staging channel in the develop branch yet" means the check worked but the branch has
  no tag of this site's channel (staging takes `v1.2.3-rc.1`, production `v1.2.3`), so there is nothing to install or
  change to.

- **Update**: the usual WordPress update notice, or **Update now** under the offered tag in the **Available** column:
  the update runs on the server while a window shows its steps (download from GitHub, the package check, the backup
  and the site checks where the item has them, installing, done) with the same backup, checks and automatic
  rollback as Dashboard -> Updates. The window cannot be closed while the update runs; leaving the page does not stop
  it. When it ends, **Close** reloads the list; a failed step is marked and its reason shown, with WordPress's own
  messages under **Details**. While an item updates (from this window, Dashboard -> Updates or WP-CLI) its row shows
  **Updating…** and the current step, **Show progress** opens the window again, and **Remove** is refused until it
  finishes. Shown to users who may update themes (or plugins) when file changes are allowed; without JavaScript, or
  where WordPress asks for FTP/SSH details, the button opens WordPress's update page instead.
- **Change version** (theme or plugin row) -> tag -> **Review…** -> **Roll back and freeze** (an older tag) or
  **Install and freeze** (a newer one). The item is frozen until **Unfreeze**.
- Theme on a tag from the other channel: **Update all** installs this channel's newest tag, even a lower one;
  roll the theme back to freeze it instead.

## Plugins

Custom plugins from private GitHub repositories are managed the same way as themes, in the Plugins table of the **Themes & Plugins** tab.

**Setup.** Add plugin → either pick an installed custom plugin (it must live in its own folder; single-file,
must-use and drop-in plugins, and ProCoders Release itself, cannot be added) and enter its repository, or install
one from its repository: the newest tag of this site's channel is installed into a folder named after the
repository and left inactive. One repository maps to one theme or one plugin, never both. Adding or installing
needs `update_plugins` (installing also `install_plugins`); on a network, a super admin in Network Admin, and
ProCoders Release must be network-activated.

**Tags.** The same rules as themes: `vX.Y.Z` tags, staging also takes pre-release tags, the staging and production branches per plugin and the
strict version check work the same; the strict check compares the tag with the `Version` header of the plugin's
main file.

**Update URI.** Add `Update URI: https://github.com/owner/repo` to the plugin's header. Without it the row warns,
and WordPress may ask wordpress.org about a plugin with the same slug. Mapped plugins are never sent to
wordpress.org's update check, their updates from any other source are refused, and automatic updates are off
("Managed by ProCoders Release (manual updates only)"). A plugin with a `GitHub Plugin URI` header (Git Updater)
or an `Update URI` naming another host or repository is left to that updater.

**Git Updater (changed in this release).** One rule for themes and plugins: an item with Git Updater's header
(`GitHub Theme URI` / `GitHub Plugin URI`) is left to Git Updater while Git Updater is active, on this site or
network-wide. New: on a network where Git Updater is network-activated, a theme with its header is now left to it too
(before, only a site-active Git Updater counted). New: a plugin's Git Updater header is ignored while Git Updater is
inactive, so ProCoders Release offers its updates. A foreign `Update URI` is always left to its updater.

**Own token.** Each theme or plugin can have its own fine-grained token (`github_pat_…`): **Token…** in its row
(the Repository cell, on Themes and on Plugins) opens a view with the field, **Save token**, **Remove
token** and **Cancel**; the row itself shows only "Shared token" or "Own token ••••abcd". It is stored encrypted,
bound to that item, its repository and this site address. Themes and plugins pick their token in the same order:

1. the item's own token, when one is saved for it;
2. otherwise the shared token: `PC_THEME_RELEASE_GITHUB_TOKEN` in `wp-config.php`, else the one saved on the Channel & GitHub tab.

An item with its own token never falls back to the shared token: if the own token fails, or the site address
changed, its row says so until the token is entered again. **Remove token** returns it to the shared token.

**Webhook.** Each plugin gets its own webhook secret, as themes do; a delivery checks that plugin's repository only.
The plugin's **Webhook setup…** link is under its repository in the **Plugins** table, as a theme's (shown while no webhook of this site is known or the plugin has no secret of its own), and opens the same panel as a theme's;
**Delete secret** there returns the item to the shared secret. **Add theme**, **Add plugin** and **Check now** sit beside the page heading on **Themes & Plugins**. Above the two tables, the ProCoders Release summary shows four areas: the site channel, the GitHub token, Health and webhook delivery, each with its fix link. It is the only part of the screen with its own look: one small bundled stylesheet (`assets/summary.css`) and the ProCoders logo, loaded on that view only, with nothing fetched from outside the site.

**Automatic rollback.** Before a mapped plugin (or the active theme) is updated, rolled back or switched,
ProCoders Release copies the installed folder into `wp-content/pc-release-backups/pc-release-backup-…` (its own folder:
core empties `wp-content/upgrade` whenever it unpacks a package) and loads the front
page (and, in an admin request, wp-admin) through WordPress's own error check. If the new version causes a fatal
error, the files are restored automatically, the previous activation, recorded tag and frozen flag stay, and the
failed tag is not offered again until it moves or a newer tag appears ("Offer again" in the row, theme or plugin, clears this; "Check again" appears on a row whose post-update check did not pass). The
rollback restores **files only**: database changes made by the new version remain. If the check cannot tell (no
answer, a redirect, another host, more than 60 seconds), the new version stays and the row says "Not verified".
With an FTP or SSH filesystem (WordPress asks for FTP/SSH credentials, or `FS_METHOD` is not `direct`) no backup is
taken, so there is no automatic rollback: the check after the update still runs, a fatal error is shown in the row with
"Check again" and the manual **Change version** link, and Health & log (and Site Health) say that automatic rollback is off.
An update the server stopped while it copied files (a killed PHP worker) is put back from the backup once its lock
expires (10 minutes), on the next request of any visitor, before the theme loads; a restore that cannot write the files
keeps the backup, says where it is, and waits: updating again uses that backup.

**Downgrade.** Going back to a release of ProCoders Release older than this one is not supported once a plugin is
mapped: older releases ignore the plugin settings but keep them.

## Webhook delivery alerts

For each theme with a webhook secret (its own, the shared one or the wp-config one), the 12-hour check and **Check
now** also read GitHub's *Recent Deliveries* of the webhook that points at this site (two API calls per repository).

- **Red notice** on other admin screens (the *Webhook delivery* area of the summary on the plugin's own screen) and Site Health *critical*: the newest delivery failed (GitHub's reason, the last
  successful delivery), the webhook is disabled, or it sends no tag events / not `application/json`. The links open
  the webhook on GitHub and **Health & log**.
- It clears at the next check that sees a successful delivery, or at once when this site receives a valid signed
  delivery for that repository.
- Site Health *recommended*: no webhook points at this site (organisation webhooks are not visible), the token lacks
  **Webhooks: Read-only**, or the last reading is more than 48 hours old.
- Not wanted: remove the webhook on GitHub (updates then come only from the 12-hour check and Check now).

## Plugin updates

The plugin updates itself like any WordPress plugin (**Plugins**, **Dashboard -> Updates**, optional
**Enable auto-updates**; auto-updates are off until you switch them on). Its header says
`Update URI: https://github.com/khymerao/pc-theme-release-dist`, so WordPress asks the plugin, not wordpress.org:

- The latest version is the `Version:` of `pc-theme-release.php` on the `main` branch of the **public** dist repository,
  read from `raw.githubusercontent.com` (no token, no GitHub API quota). It is checked at most once an hour (**Check
  again** on Dashboard -> Updates checks at once, at most once a minute), and after a failure again in 15 min, 1 h,
  then every 6 h. A pre-release version is never offered.
- The package is the tag archive `https://github.com/khymerao/pc-theme-release-dist/archive/refs/tags/v<version>.zip`.
  Before WordPress replaces anything, the plugin checks that the unpacked `pc-theme-release.php` has exactly the offered
  version and renames the folder to the installed one; anything else is refused and nothing is replaced.
- No token or site data is sent. The theme token is never used for the plugin's own updates.
- **Health & log** shows the row **Plugin update check**: the latest version and when it was checked, or why the last
  check failed (for example HTTP 404 when the dist repository is private or missing).
- **Sites on 1.6.1 or older** have `Update URI: false` and get no update notice: install the first self-updating
  version once by hand (**Plugins -> Add New -> Upload Plugin**, the release zip, **Replace current with uploaded**).
  Later versions arrive as normal updates.
- Multisite: the update is offered network-wide (Network Admin -> Plugins) when the plugin is network-active or active
  on the main site. Activated on another site only, no update is offered: Network Admin would install it without the
  plugin's own package check.

Developers can point a site at a fork or another branch in `wp-config.php` (never an admin setting, so nobody can
redirect updates from the dashboard):

```php
define( 'PCTR_SELF_UPDATE_REPO', 'owner/pc-theme-release-dist' ); // default khymerao/pc-theme-release-dist
define( 'PCTR_SELF_UPDATE_BRANCH', 'next' );                     // default main
```

The branch name may use letters, digits, `.`, `_`, `-` and `/` (at most 100 characters; no part may be empty or start
with `.` or `-`, no `..`, not ending in `.lock`). The branch is where the version is read; the package is still the tag archive `v<version>` of that repository. An
invalid value is ignored (the default is used) and **Health & log** says so.

## Hooks for developers

Actions and filters let other code react to the plugin (a Slack message on every update or automatic rollback, an
audit trail of admin actions), hold releases back (a change freeze, an install window), check more pages after an
update and roll back on a custom smoke test, add lines to Site Health, or tune timeouts and limits. They can only narrow
what the plugin allows: no hook changes a token, a secret, the update source or the package. Every hook, its arguments
and examples: [`HOOKS.md`](HOOKS.md).

## Notes

- Access: `manage_options` and `update_themes`. With `DISALLOW_FILE_MODS`: `manage_options` only, updates off,
  settings still work.
- Multisite: main site only.
- Cloned database: confirm the site again; the copied token and every webhook secret are deleted: enter a new token
  and use **Webhook setup…** -> **Generate secret** per theme. With `PC_THEME_RELEASE_CHANNEL` they stay: replace them.
- Removing a theme from ProCoders Release deletes its webhook secret; its webhook's deliveries are then refused (401).
- Tunnels that rewrite the host in saved options (Local Live Link / ngrok): handled; the plugin checks every option it
  saves and writes it again when a filter changed it. Opened under another host (the tunnel, then `client.local`), the
  site asks you to confirm its address again.
- Basic Auth staging: exempt `/wp-json/pc-theme-release/v1/webhook` in `.htaccess` or nginx; IP lists from
  `api.github.com/meta` (`hooks`).
- Webhook secrets are stored encrypted (bound to the theme and its repository), shown once only to the admin who
  generated them, never put in a URL or the log; the log keeps the repository only.
- Uninstall removes plugin data, never theme files. Revoke the token and delete the webhooks in GitHub.
