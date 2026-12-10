# Setup

pagepotter turns a Debian or Ubuntu server into a site plus an editor for it: one site per server. It lives in `/opt/pagepotter` and is run with the `pagepotter` command, as root.

```bash
sudo git clone https://github.com/amin2783/pagepotter.git /opt/pagepotter
sudo bash /opt/pagepotter/setup.sh
```

`setup.sh` only makes sure `python3` and `git` are there and then starts `pagepotter setup`. From then on, use the command:

| Command | What it does |
|---|---|
| `sudo pagepotter setup` | asks for the domain, shows the settings, then sets everything up. Running it again is safe: press Enter to keep an answer, or change the settings. |
| `sudo pagepotter update` | gets the newest release of pagepotter, checks that it's signed by its maker (see [security](security.md#signed-releases)), and sets everything up again with the same answers, without questions. If there's nothing new, it says so and asks whether to reinstall anyway. |
| `sudo pagepotter status` | shows the answers and the nightly backups, and checks that the site and the editor answer, and how long the certificates have left |
| `sudo pagepotter password` | gives the editor a new login; every browser has to log in again |
| `sudo pagepotter uninstall` | removes pagepotter and the editor, and, if you like, stops serving the site; the site's files are never deleted |
| `sudo pagepotter apply` | sets everything up again from the last answers, without questions (after a PHP upgrade, for example) |
| `sudo pagepotter nightly` | the nightly copy and check, right away |

The command is one Python file that only uses what comes with Python.

## Before you start

- **Server**: Ubuntu 24.04 or 26.04, or Debian 12 or 13. Others may work; setup warns and asks before trying. 1 GB of memory is plenty (MariaDB takes about 100 MB more). No server yet? [A free server](free-server.md) shows how to get one from Oracle Cloud or Google Cloud, or how to use a computer you already have.
- **A domain** pointing at the server's IP address, e.g. `example.com`. The editor goes on `edit.example.com`, which has to point at the server too: with your own domain, add an `A` record for `edit` (or `*`). A free name from [DuckDNS](https://www.duckdns.org) needs nothing more: `myname.duckdns.org` also answers for `edit.myname.duckdns.org`.

  The editor needs a name of its own so that JavaScript on the learner's site can never reach the editor (see [security](security.md)). To put it somewhere else, answer `y` at *Change any of these?*.
- **Ports 80 and 443** reachable from the internet. With `ufw`, for example: `sudo ufw allow 'Nginx Full'` (after nginx is installed).

A computer without a public address or a domain (a PC at home, say) can use [Tailscale Funnel](#tailscale-funnel) instead of the last two.

## What it asks

Setup asks for the domain, then shows the settings it will use and asks **Change any of these?** (Enter means no). The first time, those are the defaults below; later, the last answers. Only a `y` brings the other questions.

| Question | Default | Notes |
|---|---|---|
| Domain for the website | | or this computer's Tailscale name, for [Tailscale Funnel](#tailscale-funnel) |
| *Change any of these?* | no | with `y`, the questions below |
| Domain for the editor | `edit.<website domain>` | must be different from the website's, and point at this server too (not asked with Tailscale Funnel) |
| Folder for the website's files | `/var/www/<website domain>` | created if it doesn't exist |
| Run PHP on the site? | yes | |
| Install the common PHP extensions? | yes | only asked with PHP: `mbstring`, `gd`, `curl`, `xml`, `zip`, `sqlite3` (php-fpm leaves them out; most tutorials use them). They're installed for every PHP on the server. |
| Install MariaDB for the site? | no | only with PHP; see [Databases](#databases) |
| Should search engines be able to find the site? | no | the editor itself is always hidden from them |

A few questions come only when they're needed, whatever the answer to *Change any of these?*:

| Question | Default | When |
|---|---|---|
| Keep private/ from visitors from now on? | yes | the site folder already has a `private/` folder with files in it; see [The private folder](#the-private-folder) |
| Take it over? | no | another nginx file already serves one of the domains; see below |
| Hand the folder to a new user? | yes | the site folder belongs to root |
| Editor username and password | `learner` | the first time; later runs offer to keep the login |

The first time a server uses Let's Encrypt, setup also asks you to accept their [Subscriber Agreement](https://letsencrypt.org/repository/). It doesn't ask for an email address: Let's Encrypt stopped sending expiry warnings in 2025, renewals are automatic, and the editor shows a note if a certificate runs low.

## What it does

1. **Checks** the system, the answers, and that both domains point at this server. If the server sits behind NAT (some cloud providers), the public address isn't on any network interface, so setup asks `api.ipify.org` for it.
2. **Installs** what's missing: nginx, certbot, php-fpm, php-cli, openssl, and what the answers need (the PHP extensions, `acl`, MariaDB). Only what's needed: apt's "recommended" extras are left out. If the PHP extensions fail to install, setup warns and carries on; the site works without them.
3. **Backs up** `/etc/nginx`, the php-fpm pool folders, `/etc/pagepotter` and pagepotter's systemd units to `/var/backups/pagepotter/before-<date>.tar.gz` (the newest 20 are kept).
4. **Users and folders**:
   - The editor runs as the owner of the site folder. For a new folder that is a new system user, `pagepotter`, with no login. If an existing folder belongs to root, setup offers to hand it to `pagepotter`, because the editor must never run as root.
   - The site's PHP runs as `pagepotter-site`, a second user that can read the site, and write only in its `private/` folder.
   - A new site folder gets one small `index.html` so there's something to see.
   - The site's logs go to `/var/log/pagepotter/` (four weeks are kept), where the editor's Errors list reads them.
5. **The editor** is served straight from `/opt/pagepotter/editor`. Its settings (`/etc/pagepotter/editor.json`) and login (`/etc/pagepotter/login.json`) belong to root, so the editor can read them but not change them.
6. **PHP**: the editor gets a pool in the system's php-fpm. The site's PHP gets a php-fpm of its own, `pagepotter-php.service`, which systemd holds in as well: it may write only in `private/`, its temp folder and its log, and it gets at most 320 MB of memory, 80% of a CPU and 32 processes. Both are limited to the folders they need (`open_basedir`) and have shell functions such as `exec` disabled. When the server has no mail server, the site's `mail()` calls are logged, so the editor's Errors list can say why no email went out.
7. **The nightly job**: a timer copies the site's files and checks the server every night (see [Backups and the nightly check](#backups-and-the-nightly-check)).
8. **nginx and certificates**: for each domain without a certificate, it first serves plain http so Let's Encrypt can check the domain, then asks certbot for a certificate, then writes the full https site. A renewal hook reloads nginx when certbot renews a certificate. With Tailscale Funnel, nginx listens on the server itself only, and Tailscale brings the visitors in (see below).
9. **MariaDB**, if asked for: a database and a user for the site.
10. **Checks** that nginx serves the new settings, the editor asks for a login, its libraries load, logging in works, the site answers, PHP runs as the right user, has the extensions, can write in `private/` and writes its errors where the editor shows them, visitors can't open `private/`, the MariaDB login works, the search-engine setting took effect, and how long each certificate has left.

If php-fpm, nginx, systemd or certbot fails at any point, setup restores the backup from step 3 and reloads, so other sites on the server keep working. During `pagepotter update` it also goes back to the previous version of pagepotter.

`pagepotter` exits with 0 when everything worked, 1 when it stopped (and put the old settings back), and 2 when it finished but some checks failed.

## The preview's script

Pages shown in the editor's preview get one extra line from nginx, right after `<head>`: a small script (`editor/preview.js`) that tells the editor about JavaScript errors and files that don't load, so they show under Errors. Browsers say when a page loads in a frame, and only then does nginx add it; visitors, and the page opened in a tab of its own, get the site exactly as it is. A page without a `<head>` gets no script.

## Tailscale Funnel

For a computer without a public address or a domain of its own: a PC or a Raspberry Pi at home, or a cloud VM behind NAT. [Tailscale Funnel](https://tailscale.com/kb/1223/funnel) gives it a name in your tailnet, like `machine.tailnet.ts.net`, with a certificate, and passes visitors from the internet to it.

1. Install Tailscale and log the computer in (`sudo tailscale up`). [A free server](free-server.md#a-computer-at-home-with-tailscale-funnel) has the lines.
2. In Tailscale's admin console, under **DNS**, turn on MagicDNS and HTTPS Certificates.
3. Run setup and answer the domain question with the computer's Tailscale name. Setup shows it.

Then:

- The site is at `https://machine.tailnet.ts.net` and the editor at `https://machine.tailnet.ts.net:8443` (Funnel only offers ports 443, 8443 and 10000, so the editor gets a port instead of a name of its own). The site's PHP never sees the editor's login cookie.
- nginx listens on `127.0.0.1` only, on ports 41080 (the site) and 41081 (the editor), and setup runs `tailscale funnel --bg` for both. If Funnel isn't allowed for the computer yet, Tailscale shows a link that turns it on, and waits.
- No certbot, no DNS check, no ports to open. Tailscale renews the certificate.
- `pagepotter uninstall` switches Funnel off, and setup with a domain later does too.

This way hasn't been tried on a real Funnel yet; please [say](https://github.com/amin2783/pagepotter/issues) how it goes.

## The private folder

With PHP on, the site gets a `private/` folder. Visitors can't open it (nginx answers 403), and it's the one place the site's code may write: a SQLite database, a file a form appends to, uploads. Everything else in the site folder is read-only for the site's code, so a mistake in a form can't overwrite the pages.

The site's user gets its write access through ACLs (`setfacl`), so the files still belong to the editor's user and stay editable in the editor. If the site folder already has a `private/` folder with files in it, setup asks before keeping it from visitors.

## Databases

**SQLite** needs nothing extra: the site's code makes a database file in `private/` (for example `new PDO('sqlite:' . __DIR__ . '/private/site.db')`), and the editor opens it to show the tables and run `SELECT`s.

**MariaDB** (MySQL) is there for tutorials that use it. Setup installs it once for the server, then makes a database and a user for the site with a random password, and writes the login to `private/database.txt`, where the learner can read it in the editor. The root copy is `/etc/pagepotter/mariadb.json`. MariaDB only listens on the server itself.

## Backups and the nightly check

Every night, between 3:30 and 4:30, a systemd timer runs `pagepotter nightly`. If the server was off at that time, it runs after the server starts.

- **A copy of the site** goes to `/var/backups/pagepotter-sites/pagepotter/<date>.tar.gz`, and the last 7 are kept. `private/` is in it (the site's database, say). SQLite databases are copied through SQLite itself, so a copy never catches one halfway through a write. When the copy would leave less than 512 MB of disk free, that night's copy is skipped, and the older ones stay.
- **A check of the server**: free disk space, how long the certificates have left, and whether a newer pagepotter is out (it asks GitHub). The result goes to `health.json` next to the copies.

The learner gets files back in the editor: **Backups** lists the copies, opens one to put single files back, or downloads it as a `.zip`. When the check finds something that needs you (a copy that didn't work, a disk nearly full, a certificate that isn't renewing, a new version), the editor shows **⚠ Server** with what to run here. The copies and the check can be read by the editor and by root, nobody else. On the server, the copies are ordinary `.tar.gz` files:

```bash
sudo ls /var/backups/pagepotter-sites/pagepotter/
mkdir -p /tmp/restore
sudo tar -xzf /var/backups/pagepotter-sites/pagepotter/2026-12-08.tar.gz -C /tmp/restore
```

The copies live on the same disk as the site, so they protect against mistakes, not against losing the server: for that, keep a `.zip` somewhere else too. A copy takes about as much disk as the site (compressed), seven times. `sudo pagepotter nightly` runs it all right away; `sudo pagepotter status` shows when it last ran.

## If nginx already serves one of the domains

Say your site has been running for a while with its own nginx file. pagepotter can take the domain over: it switches that file off and serves the domain itself, with everything pagepotter does for its own site (PHP as `pagepotter-site`, fresh CSS and JS in the preview, the search-engine setting).

- Setup shows which file it is and asks first. The answer defaults to no, and saying no stops setup without changing anything.
- The file isn't deleted. It moves to `/etc/pagepotter/disabled/`, and `pagepotter uninstall` puts it back.
- Anything special in that file stops working (extra locations, a proxy, redirects). Make sure the site's folder is the one you tell pagepotter.
- The existing certificate is reused. If certbot got it some other way (its nginx plugin, say), pagepotter gets it again once through its own folder, so that later renewals work without anyone watching.
- pagepotter only takes over a file whose every domain is one of its two, and never nginx's default site. If the file also serves something else, setup stops and says which line to change.

## Files and folders

| Path | What |
|---|---|
| `/opt/pagepotter/` | pagepotter itself (a git clone): the `pagepotter` command, `setup.sh`, the editor, and `allowed_signers`, the keys releases are signed with |
| `/usr/local/sbin/pagepotter` | a link to `/opt/pagepotter/pagepotter`, so `sudo pagepotter` works anywhere |
| `/etc/pagepotter/pagepotter.conf` | the answers from the last setup |
| `/etc/pagepotter/editor.json` | the site folder, the site's and the editor's addresses, the version and what the site uses, for the editor |
| `/etc/pagepotter/login.json` | the editor username, a bcrypt hash of the password, and the secret that signs the login cookie |
| `/etc/pagepotter/php-fpm.conf` | the site's php-fpm |
| `/etc/pagepotter/mariadb.json` | the site's MariaDB login, if it has one (root only) |
| `/etc/pagepotter/disabled/` | nginx files pagepotter took over, and a list of where they came from |
| `/var/lib/pagepotter/` | what the editor keeps: recent wrong passwords per IP address (`fails.json`, for the lockout), the typing-help setting (`settings.json`) and file history (`history/`) |
| `/var/log/pagepotter/` | the site's logs from PHP and nginx, shown in the editor |
| `/etc/logrotate.d/pagepotter` | keeps four weeks of those logs |
| `/etc/nginx/sites-available/pagepotter-site` | the website (linked from `sites-enabled`) |
| `/etc/nginx/sites-available/pagepotter-editor` | the editor (linked from `sites-enabled`) |
| `/etc/nginx/snippets/pagepotter-ssl.conf` | TLS settings for both |
| `/etc/php/<version>/fpm/pool.d/pagepotter-editor.conf` | the editor's php-fpm pool |
| `/var/lib/php/pagepotter-*-tmp/` | upload folders for the editor and the site |
| `/etc/systemd/system/pagepotter-php.service` | the site's PHP |
| `/etc/systemd/system/pagepotter-backup.timer`, `.service` | the nightly job: the copy and the check |
| `/etc/letsencrypt/renewal-hooks/deploy/pagepotter-reload-nginx.sh` | reloads nginx after a renewal |
| `/var/www/pagepotter-acme/` | where certbot puts its domain checks |
| `/var/backups/pagepotter/` | backups of the settings from each run (the newest 20) |
| `/var/backups/pagepotter-sites/pagepotter/` | the nightly copies of the site's files (the last 7), and `health.json` from the nightly check |

## Uploading files another way

The site's files belong to the user the editor runs as (`pagepotter` for a new folder). If you also copy files in over SFTP or a file manager as a different user, make sure the editor can still write them, for example by running `sudo chown -R pagepotter: /var/www/example.com` afterwards. Or point setup at a folder that your SFTP user already owns: the editor then runs as that user.

## Troubleshooting

- **"points to …, not this server"**: the domain's DNS record isn't set or hasn't spread yet. Check with `dig +short example.com`, wait a few minutes, run setup again.
- **certbot fails**: almost always DNS or a closed port 80. Let's Encrypt has to reach `http://<domain>/.well-known/acme-challenge/` from the internet. Setup shows the end of certbot's log.
- **502 Bad Gateway** on the editor: the system's php-fpm isn't running (`systemctl status php*-fpm`). On the site: its own PHP isn't (`systemctl status pagepotter-php`, `journalctl -u pagepotter-php`).
- **The editor can't save** ("no permission to write"): the file belongs to a different user than the editor; see *Uploading files another way* above.
- **The site's code can't write a file**: only `private/` is writable for it; see [The private folder](#the-private-folder).
- **Too many wrong passwords**: after 10 wrong tries from one address in 15 minutes, logins from it are refused for 15 minutes. Deleting `/var/lib/pagepotter/fails.json` clears it.
- **`update` says a release isn't signed**: see [Signed releases](security.md#signed-releases).
- **Something else**: `sudo pagepotter status` shows what works and what doesn't.
