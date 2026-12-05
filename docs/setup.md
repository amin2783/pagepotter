# Setup

pagepotter turns a Debian or Ubuntu server into a site plus an editor for it. It lives in `/opt/pagepotter` and is run with the `pagepotter` command, as root.

```bash
sudo git clone https://github.com/amin2783/pagepotter.git /opt/pagepotter
sudo bash /opt/pagepotter/setup.sh
```

`setup.sh` only makes sure `python3` and `git` are there and then starts `pagepotter setup`. From then on, use the command:

| Command | What it does |
|---|---|
| `sudo pagepotter setup` | asks the questions, then sets everything up. Running it again is safe: press Enter to keep an answer. |
| `sudo pagepotter update` | gets the newest pagepotter with `git pull` and sets everything up again with the same answers, without questions. If there's nothing new, it says so and asks whether to reinstall anyway. |
| `sudo pagepotter status` | shows the answers and checks that the site and the editor answer, and how long the certificates have left |
| `sudo pagepotter password` | gives the editor a new login; every browser has to log in again |
| `sudo pagepotter uninstall` | removes pagepotter; the site's files are never deleted |
| `sudo pagepotter apply` | sets everything up again from the last answers, without questions (after a PHP upgrade, for example) |

The command is one Python file with no packages to install: Python is already on the server, because certbot is written in it.

## Before you start

- **Server**: Ubuntu 24.04 or 26.04, or Debian 12 or 13. Others may work; setup warns and asks before trying. 1 GB of memory is plenty.
- **Two domains**, both pointing at the server's IP address (an `A` record each):
  - one for the website, e.g. `example.com`
  - one for the editor, e.g. `edit.example.com`

  The editor needs its own domain so that JavaScript on the learner's site can never reach the editor (see [security](security.md)). Free subdomains from [DuckDNS](https://www.duckdns.org) are fine for both.
- **Ports 80 and 443** reachable from the internet. With `ufw`, for example: `sudo ufw allow 'Nginx Full'` (after nginx is installed).

## What it asks

| Question | Default | Notes |
|---|---|---|
| Domain for the website | | |
| Domain for the editor | | must be different from the website's |
| Folder for the website's files | `/var/www/<website domain>` | created if it doesn't exist |
| Run PHP on the site? | yes | |
| Install the common PHP extensions? | yes | only asked with PHP: `mbstring`, `gd`, `curl`, `xml`, `zip`, `sqlite3` (php-fpm leaves them out; most tutorials use them). They're installed for every PHP on the server. |
| Should search engines be able to find the site? | no | the editor itself is always hidden from them |
| Take it over? | no | only asked when another nginx file already serves one of the domains; see below |
| Editor username and password | `learner` | asked the first time; later runs offer to keep the login |

The first time a server uses Let's Encrypt, setup also asks you to accept their [Subscriber Agreement](https://letsencrypt.org/repository/) and, optionally, for an email address for expiry warnings.

## What it does

1. **Checks** the system, the answers, and that both domains point at this server. If the server sits behind NAT (some cloud providers), the public address isn't on any network interface, so setup asks `api.ipify.org` for it.
2. **Installs** what's missing: nginx, certbot, php-fpm, php-cli, openssl, and the PHP extensions if you said yes. If the extensions fail to install, setup warns and carries on; the site works without them.
3. **Backs up** `/etc/nginx`, the php-fpm pool folders and `/etc/pagepotter` to `/var/backups/pagepotter/before-<date>.tar.gz` (the newest 20 are kept).
4. **Users and folders**:
   - The editor runs as the owner of the site folder. For a new folder that is a new system user, `pagepotter`, with no login. If an existing folder belongs to root, setup offers to hand it to `pagepotter`, because the editor must never run as root.
   - If PHP is on, the site's PHP runs as `pagepotter-site`, a second user that can read the site but not change it.
   - A new site folder gets one small `index.html` so there's something to see.
   - The site's error logs go to `/var/log/pagepotter/` (four weeks are kept), where the editor's Errors list reads them.
5. **The editor** is served straight from `/opt/pagepotter/editor`. Its settings (`/etc/pagepotter/editor.json`) and login (`/etc/pagepotter/login.json`) belong to root, so the editor can read them but not change them.
6. **PHP**: two php-fpm pools, one for the editor and one for the site (if PHP is on). Each is limited to the folders it needs (`open_basedir`) and has shell functions such as `exec` disabled.
7. **nginx and certificates**: for each domain without a certificate, it first serves plain http so Let's Encrypt can check the domain, then asks certbot for a certificate, then writes the full https site. A renewal hook reloads nginx when certbot renews a certificate.
8. **Checks** that nginx serves the new settings, the editor asks for a login, its libraries load, logging in works, the site answers, PHP runs as the right user, has the extensions and writes its errors where the editor shows them, the search-engine setting took effect, and how long each certificate has left.

If php-fpm, nginx or certbot fails at any point, setup restores the backup from step 3 and reloads, so other sites on the server keep working. During `pagepotter update` it also goes back to the previous version of pagepotter.

`pagepotter` exits with 0 when everything worked, 1 when it stopped (and put the old settings back), and 2 when it finished but some checks failed.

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
| `/opt/pagepotter/` | pagepotter itself (a git clone): the `pagepotter` command, `setup.sh` and the editor |
| `/usr/local/sbin/pagepotter` | a link to `/opt/pagepotter/pagepotter`, so `sudo pagepotter` works anywhere |
| `/etc/pagepotter/pagepotter.conf` | the answers from the last setup |
| `/etc/pagepotter/editor.json` | the site folder, the site's address and the version, for the editor |
| `/etc/pagepotter/login.json` | the editor username, a bcrypt hash of the password, and the secret that signs the login cookie |
| `/etc/pagepotter/disabled/` | nginx files pagepotter took over, and a list of where they came from |
| `/var/lib/pagepotter/` | what the editor keeps: recent wrong passwords per IP address (`fails.json`, for the lockout), the typing-help setting (`settings.json`) and file history (`history/`) |
| `/var/log/pagepotter/` | the site's error logs from PHP (`site-php.log`) and nginx (`site-nginx.log`), shown in the editor |
| `/etc/logrotate.d/pagepotter` | keeps four weeks of those logs |
| `/etc/nginx/sites-available/pagepotter-site` | the website (linked from `sites-enabled`) |
| `/etc/nginx/sites-available/pagepotter-editor` | the editor (linked from `sites-enabled`) |
| `/etc/nginx/snippets/pagepotter-ssl.conf` | TLS settings for both |
| `/etc/php/<version>/fpm/pool.d/pagepotter-*.conf` | the two php-fpm pools |
| `/var/lib/php/pagepotter-*-tmp/` | upload folders for the two pools |
| `/etc/letsencrypt/renewal-hooks/deploy/pagepotter-reload-nginx.sh` | reloads nginx after a renewal |
| `/var/www/pagepotter-acme/` | where certbot puts its domain checks |
| `/var/backups/pagepotter/` | backups from each run (the newest 20) |

## Uploading files another way

The site's files belong to the user the editor runs as (`pagepotter` for a new folder). If you also copy files in over SFTP or a file manager as a different user, make sure the editor can still write them, for example by running `sudo chown -R pagepotter: /var/www/example.com` afterwards. Or point setup at a folder that your SFTP user already owns: the editor then runs as that user.

## Moving from pagepotter 0.1

pagepotter 0.1 ran from wherever it was cloned and kept a copy of the editor in `/opt/pagepotter/editor`. To move, go to your old clone and run:

```bash
git pull
sudo bash setup.sh
```

(If you have the `pagepotter-update` command from a pre-release, `sudo pagepotter-update` does the same.) This puts pagepotter in `/opt/pagepotter`, moves the login to `/etc/pagepotter` (the password stays the same), and removes the files 0.1 used.

If 0.1 only added the editor because another nginx file served the site, it then stops and asks you to run `sudo bash /opt/pagepotter/setup.sh` once, because taking the site over needs your OK. Your old clone isn't needed after that.

## Troubleshooting

- **"points to …, not this server"**: the domain's DNS record isn't set or hasn't spread yet. Check with `dig +short example.com`, wait a few minutes, run setup again.
- **certbot fails**: almost always DNS or a closed port 80. Let's Encrypt has to reach `http://<domain>/.well-known/acme-challenge/` from the internet. Setup shows the end of certbot's log.
- **502 Bad Gateway** on the editor or site: php-fpm isn't running or the pool didn't start. `systemctl status php*-fpm` and `journalctl -u php*-fpm` show why.
- **The editor can't save** ("no permission to write"): the file belongs to a different user than the editor; see *Uploading files another way* above.
- **Too many wrong passwords**: after 10 wrong tries from one address in 15 minutes, logins from it are refused for 15 minutes. Deleting `/var/lib/pagepotter/fails.json` clears it.
- **Something else**: `sudo pagepotter status` shows what works and what doesn't.
