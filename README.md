# hcpp-gitea
A plugin for Hestia Control Panel (via hestiacp-pluginable) that enables hosting a [Gitea](https://about.gitea.com) instance (self-hosted Git service) per web domain.
With this plugin installed, a new **Gitea** Quick Installer option will appear. User accounts can host their own Gitea instance at the root of a web domain (i.e. https://git.example.com). Each instance uses SQLite, runs as the domain's user, and is managed by PM2 through [HCPP-NodeApp](https://github.com/virtuosoft-dev/hcpp-nodeapp), so it appears on the **NodeApps** page with the other apps and can be restarted, stopped and inspected (logs) from there.

## Requirements
- Hestia Control Panel 1.10.x or newer with [HestiaCP-Pluginable](https://github.com/virtuosoft-dev/hestiacp-pluginable) (pluginable 2.x) and [HCPP-NodeApp](https://github.com/virtuosoft-dev/hcpp-nodeapp) installed.
- The Hestia user must have **bash** shell access (same as NodeApp).
- `git` (installed automatically by the plugin's install script if missing).
- linux-amd64 or linux-arm64.

## Installation
Clone the latest release version (i.e. replace **v1.0.0** below with the latest release version) to the gitea folder:

```
cd /usr/local/hestia/plugins
sudo git clone --branch v1.0.0 https://github.com/virtuosoft-dev/hcpp-gitea gitea
```

Note: It is important that the destination plugin folder name is `gitea`.

Be sure to logout and login again to your Hestia Control Panel as the admin user or, as admin, visit Server (gear icon) -> Configure -> Plugins -> Save; the plugin will immediately start installing in the background: it installs `git` if needed, downloads the Gitea binary (SHA256 verified) to `/opt/hcpp-gitea/gitea` and copies the Quick Install app into Hestia.

A notification will appear under the admin user account indicating *"Gitea plugin has finished installing"* when complete. You can force manual installation via:

```
cd /usr/local/hestia/plugins/gitea
sudo ./install
sudo touch "/usr/local/hestia/data/hcpp/installed/gitea"
```

## Usage
1. Make sure the user has bash shell access (Users -> edit user -> Advanced Options -> SSH Access: bash).
2. Open **Web** -> the domain -> **Quick Install App** -> **Gitea**.
3. Enter the administrator username (default `giteaadmin`), email and password (8 characters or more) and click **Install**.

The installer creates the instance, creates the administrator, switches the domain's proxy template to **NodeApp** (keeping its proxy extensions), starts Gitea and verifies it answers through nginx with the domain's Host header. Public registration is disabled; the administrator can enable it under Site Administration (or `[service] DISABLE_REGISTRATION` in app.ini).

The same setup can be run from the command line:

```
sudo /usr/local/hestia/bin/v-invoke-plugin gitea_setup '{"user":"bob","domain":"git.example.com","gitea_username":"giteaadmin","gitea_email":"bob@example.com","gitea_password":"a-long-password"}'
```

It prints `OK: ...` or `ERROR: ...`.

### Git access
Repositories are cloned and pushed over HTTP(S) only, e.g. `git clone https://git.example.com/owner/repo.git`. Use your Gitea password, or better an access token (User Settings -> Applications) with the minimal scopes, e.g. `read:repository` for a read-only deploy token. SSH is disabled in v1 (see Roadmap).

### Files
Everything lives in the domain's `nodeapp` folder (next to `public_html`), owned by the user:

| Path | Contents |
| --- | --- |
| `~/web/<domain>/nodeapp/gitea.config.js` | PM2 app definition (`gitea \| <domain>`); do not rename |
| `~/web/<domain>/nodeapp/custom/conf/app.ini` | Gitea configuration (mode 0600) |
| `~/web/<domain>/nodeapp/data/` | `gitea.db` (SQLite), `repositories/`, `lfs/`, `sessions/` |
| `~/web/<domain>/nodeapp/log/` | Gitea file logs, if you switch `[log] MODE` to `file` (default output goes to PM2 / NodeApps log viewer) |
| `/opt/hcpp-gitea/gitea` | the shared Gitea binary used by every instance; `/opt/hcpp-gitea/version` holds its version |

Gitea listens on `127.0.0.1` on a port allocated by NodeApp (`gitea_port` in `/usr/local/hestia/data/hcpp/ports/<user>/<domain>.ports`). Every time PM2 starts the app (or restarts it by its config file, as the NodeApps page does), `gitea.config.js` updates `[server] ROOT_URL` (http or https depending on whether the domain has a certificate), `HTTP_PORT` and `LOCAL_ROOT_URL` in app.ini. Adding or removing a domain's SSL certificate restarts the instance so its ROOT_URL follows.

You can edit app.ini (e.g. `[service]`, `[repository]`, `[ui]` settings) and restart the app from the NodeApps page, or `touch ~/web/<domain>/nodeapp/.restart/restart`.

To reinstall, delete the domain's `nodeapp` folder first; the installer refuses to overwrite an existing Gitea database.

### Mail
Mail is enabled with Gitea's sendmail mailer (`/usr/sbin/sendmail`, `FROM = Gitea <gitea@<domain>>`), run as the site user. With [HCPP-MailCatcher](https://github.com/virtuosoft-dev/hcpp-mailcatcher) installed, messages land in that user's MailCatcher mailbox; otherwise the system MTA delivers them.

### nginx
NodeApp's proxy template denies any URL containing `/.` (dotfiles). For Gitea domains the plugin changes the generated root location to `location ^~ / {}` so Gitea pages such as `/owner/repo/src/branch/main/.gitignore` work, and adds a plain `/.well-known/acme-challenge/` location so Hestia's Let's Encrypt challenge location keeps working.

## Updates
- **Gitea binary**: once a day (only when Hestia's automatic updates are enabled), NodeApp's daily maintenance fires `nodeapp_autoupdate`; the plugin checks https://dl.gitea.com/gitea/version.json (falling back to the git tags) for a newer stable release. If there is one, it downloads it, verifies its SHA256, swaps `/opt/hcpp-gitea/gitea` atomically and restarts every `gitea | <domain>` PM2 app. Nothing is restarted when there is no new version. Gitea's own update checker is disabled. Run it manually with `sudo /usr/local/hestia/bin/v-invoke-plugin gitea_update`.
- **Plugin**: pluginable updates the plugin from its git tags; the `update` script refreshes the Quick Install app in Hestia and makes sure the binary is at least the release tested with that plugin version (`sudo /usr/local/hestia/bin/v-invoke-plugin gitea_install`).

## Removing
- **An instance**: delete the web domain; the plugin stops and removes its `gitea | <domain>` PM2 app (NodeApp only cleans up its own app naming). Suspending a domain stops the instance; unsuspending starts it again.
- **The plugin**: uninstalling (Server -> Configure -> Plugins) stops and removes all `gitea | <domain>` PM2 apps, deletes `/opt/hcpp-gitea` and the Quick Install app. Instance data in each domain's `nodeapp` folder is **kept**; delete those folders (or the domains) yourself if it is no longer needed. Domains keep the NodeApp proxy template; with the binary gone their Gitea app cannot start until the plugin is reinstalled.

## Tests
```
php tests/test-gitea.php                     # unit tests, no root needed
sudo php tests/test-gitea.php --integration  # end-to-end on a Hestia server with the plugin installed
```
The integration run creates a throwaway Hestia user and domains, exercises setup (CLI and the real Quick Install form through the panel), HTTP(S) through nginx, git push/clone with a read-only token, mail capture, PM2 controls, binary updates, SSL changes, suspend and domain deletion, then deletes everything it created.

## Roadmap / Future
- **SSH access**: support Gitea's built-in SSH server (`START_SSH_SERVER = true`) on a per-instance port allocated through the pluginable/NodeApp port API (e.g. a `gitea_ssh_port` entry next to `gitea_port`), with the port and the resulting clone URL (`ssh://git@<domain>:<port>/owner/repo.git`) shown to the user after installation and in Gitea (`SSH_PORT`/`SSH_DOMAIN`). Gitea's alternative, external OpenSSH mode (keys written to the user's `~/.ssh/authorized_keys` with forced commands) is deliberately not used: it conflicts with Hestia's own management of `~/.ssh/authorized_keys` (Hestia SSH keys, and Hestia rewriting the file). v1 sets `SSH_CREATE_AUTHORIZED_KEYS_FILE = false` so Gitea never touches `~/.ssh`.
- Subfolder installs (e.g. `https://example.com/git/`).
- Optional MySQL/PostgreSQL databases via the Quick Install database fields.

## Support the creator
You can help this author's open source development endeavors by donating any amount to Stephen J. Carnam @ Virtuosoft. Your donation, no matter how large or small helps pay for essential time and resources to create MIT and GPL licensed projects that you and the world can benefit from. Click the link below to donate today :)
<div>


[<kbd> <br> Donate to this Project <br> </kbd>][KBD]


</div>


<!---------------------------------------------------------------------------->

[KBD]: https://virtuosoft.com/donate

https://virtuosoft.com/donate
