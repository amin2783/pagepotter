# Setup

pagepotter turns a Debian or Ubuntu server into a site plus an editor for it, or a few of them, one per learner. It lives in `/opt/pagepotter` and is run with the `pagepotter` command, as root.

```bash
sudo git clone https://github.com/amin2783/pagepotter.git /opt/pagepotter
sudo bash /opt/pagepotter/setup.sh
```

`setup.sh` only makes sure `python3` and `git` are there and then starts `pagepotter setup`. From then on, use the command:

| Command | What it does |
|---|---|
| `sudo pagepotter setup` | asks for the two domains, shows the settings, then sets everything up. Running it again is safe: press Enter to keep an answer, or change the settings. It also adds another learner (see below). |
| `sudo pagepotter update` | gets the newest pagepotter with `git pull` and sets everything up again with the same answers, without questions. If there's nothing new, it says so and asks whether to reinstall anyway. |
| `sudo pagepotter status` | shows the answers and the nightly backups, and checks that each site and editor answers, and how long the certificates have left |
| `sudo pagepotter password` | gives an editor a new login; every browser has to log in again |
| `sudo pagepotter uninstall` | removes a learner's editor and site, or pagepotter itself; the sites' files are never deleted |
| `sudo pagepotter apply` | sets everything up again from the last answers, without questions (after a PHP upgrade, for example) |

With more than one learner, `setup`, `password` and `uninstall` ask which site, or take its domain: `sudo pagepotter password example.com`.

The command is one Python file with no packages to install: Python is already on the server, because certbot is written in it.

## Before you start

- **Server**: Ubuntu 24.04 or 26.04, or Debian 12 or 13. Others may work; setup warns and asks before trying. 1 GB of memory is plenty for a site or two (MariaDB takes about 100 MB more).
- **Two domains**, both pointing at the server's IP address (an `A` record each):
  - one for the website, e.g. `example.com`
  - one for the editor, e.g. `edit.example.com`

  The editor needs its own domain so that JavaScript on the learner's site can never reach the editor (see [security](security.md)). Free subdomains from [DuckDNS](https://www.duckdns.org) are fine for both.
- **Ports 80 and 443** reachable from the internet. With `ufw`, for example: `sudo ufw allow 'Nginx Full'` (after nginx is installed).

## What it asks

Setup asks for the two domains, then shows the settings it will use and asks **Change any of these?** (Enter means no). The first time, those are the defaults below; later, the last answers. Only a `y` brings the other questions.

| Question | Default | Notes |
|---|---|---|
| Domain for the website | | |
| Domain for the editor | `edit.<website domain>` | must be different from the website's, and point at this server too |
| *Change any of these?* | no | with `y`, the questions below |
| Folder for the website's files | `/var/www/<website domain>` | created if it doesn't exist |
| Run PHP on the site? | yes | |
| Install the common PHP extensions? | yes | only asked with PHP: `mbstring`, `gd`, `curl`, `xml`, `zip`, `sqlite3` (php-fpm leaves them out; most tutorials use them). They're installed for every PHP on the server. |
| Run Python on the site? | no | a Flask app in `app.py`; see [Python](#python) |
| Install packages that way? | no | only with PHP or Python: packages listed in `composer.json` or `requirements.txt` are installed when the list is saved; see [Packages](#packages) |
| Install MariaDB for the site? | no | only with PHP or Python; see [Databases](#databases) |
| Should search engines be able to find the site? | no | the editor itself is always hidden from them |

A few questions come only when they're needed, whatever the answer to *Change any of these?*:

| Question | Default | When |
|---|---|---|
| Keep private/ from visitors from now on? | yes | the site folder already has a `private/` folder with files in it; see [The private folder](#the-private-folder) |
| Take it over? | no | another nginx file already serves one of the domains; see below |
| Hand the folder to a new user? | yes | the site folder belongs to root |
| Editor username and password | `learner` | the first time; later runs offer to keep the login |

The first time a server uses Let's Encrypt, setup also asks you to accept their [Subscriber Agreement](https://letsencrypt.org/repository/) and, optionally, for an email address for expiry warnings.

## What it does

1. **Checks** the system, the answers, and that both domains point at this server. If the server sits behind NAT (some cloud providers), the public address isn't on any network interface, so setup asks `api.ipify.org` for it.
2. **Installs** what's missing: nginx, certbot, php-fpm, php-cli, openssl, and what the answers need (the PHP extensions, `composer`, Python's Flask and `venv`, `acl`, MariaDB). Only what's needed: apt's "recommended" extras are left out (for Flask alone they'd add 33 MB of translations and libraries a beginner's site doesn't use). If the PHP extensions or composer fail to install, setup warns and carries on; the site works without them.
3. **Backs up** `/etc/nginx`, the php-fpm pool folders, `/etc/pagepotter` and pagepotter's systemd units to `/var/backups/pagepotter/before-<date>.tar.gz` (the newest 20 are kept).
4. **Users and folders**:
   - The editor runs as the owner of the site folder. For a new folder that is a new system user, `pagepotter`, with no login. If an existing folder belongs to root, setup offers to hand it to `pagepotter`, because the editor must never run as root.
   - The site's PHP and Python run as `pagepotter-site`, a second user that can read the site, and write only in its `private/` folder.
   - A new site folder gets one small `index.html` so there's something to see.
   - The site's logs go to `/var/log/pagepotter/` (four weeks are kept), where the editor's Errors list reads them.
5. **The editor** is served straight from `/opt/pagepotter/editor`. Its settings (`/etc/pagepotter/editor.json`) and login (`/etc/pagepotter/login.json`) belong to root, so the editor can read them but not change them.
6. **PHP**: two php-fpm pools, one for the editor and one for the site (if PHP is on). Each is limited to the folders it needs (`open_basedir`) and has shell functions such as `exec` disabled.
7. **Python, packages and backups**: the Python app and the package installs run as systemd services, each locked to what it needs (see below). A timer copies the site's files every night (see [Backups](#backups)).
8. **nginx and certificates**: for each domain without a certificate, it first serves plain http so Let's Encrypt can check the domain, then asks certbot for a certificate, then writes the full https site. A renewal hook reloads nginx when certbot renews a certificate.
9. **MariaDB**, if asked for: a database and a user for the site.
10. **Checks** that nginx serves the new settings, the editor asks for a login, its libraries load, logging in works, the site answers, PHP runs as the right user, has the extensions, can write in `private/` and writes its errors where the editor shows them, visitors can't open `private/`, the Python app answers, the MariaDB login works, the search-engine setting took effect, and how long each certificate has left.

If php-fpm, nginx, systemd or certbot fails at any point, setup restores the backup from step 3 and reloads, so other sites on the server keep working. During `pagepotter update` it also goes back to the previous version of pagepotter.

`pagepotter` exits with 0 when everything worked, 1 when it stopped (and put the old settings back), and 2 when it finished but some checks failed.

## The private folder

With PHP or Python on, the site gets a `private/` folder. Visitors can't open it (nginx answers 403), and it's the one place the site's code may write: a SQLite database, a file a form appends to, uploads. Everything else in the site folder is read-only for the site's code, so a mistake in a form can't overwrite the pages.

The site's user gets its write access through ACLs (`setfacl`), so the files still belong to the editor's user and stay editable in the editor. If the site folder already has a `private/` folder with files in it, setup asks before keeping it from visitors.

## Python

With Python on, `app.py` in the site folder is a [Flask](https://flask.palletsprojects.com/) app. nginx serves the files that exist (pages, CSS, images, `static/`) and a folder's `index.html`, and every other address goes to the app. Flask comes from the system's packages, so `from flask import Flask` works right away.

- The app runs as `pagepotter-site`, as a systemd service (`pagepotter-python.service`) with 256 MB of memory, half a CPU, no access to the rest of the system, and write access only to `private/`.
- It starts again by itself when a `.py` file in the site changes, so a save in the editor shows on the next page load. Templates in `templates/` show their changes without a restart.
- Mistakes show on the page (like PHP's errors) and in the editor under Errors, and so does what `print()` prints.
- Without an `app.py`, the site shows a short note on how to start one.

`.py` files themselves are never served. If PHP is on as well, `.php` files go to PHP (a folder's `index.php` too), and everything else that isn't a file goes to Python. So a site can mix them: `index.html` or `index.php` for the home page, and the app for the addresses it makes up.

## Packages

With packages on, the learner lists what they need, the way real projects do, and saves:

- PHP: `composer.json` (for example `{"require": {"monolog/monolog": "^3"}}`). composer puts the packages in `vendor/`; the code loads them with `require __DIR__ . '/vendor/autoload.php';`.
- Python: `requirements.txt`, one package per line. pip installs them into the site's own Python environment, `/var/lib/pagepotter-python`, and the app starts again with them.

A systemd watcher (`pagepotter-packages.path`) notices the saved list and starts the install a few seconds later. It runs as the owner of the site's files and may only write the site folder, the Python environment and its own state, with memory, CPU and time limits. composer runs with `--no-scripts --no-plugins`, and leaves out the packages listed under `require-dev` (test tools, which need a terminal). What the install prints shows in the editor under Errors. `vendor/`, `composer.json`, `composer.lock` and `requirements.txt` are never served.

composer can't install PHP extensions; those come from the server's packages, which is why setup offers the common ones.

## Databases

**SQLite** needs nothing extra: the site's code makes a database file in `private/` (for example `new PDO('sqlite:' . __DIR__ . '/private/site.db')` in PHP, or `sqlite3.connect('private/site.db')` in Python), and the editor opens it to show the tables and run `SELECT`s.

**MariaDB** (MySQL) is there for tutorials that use it. Setup installs it once for the server, then makes a database and a user for the site with a random password, and writes the login to `private/database.txt`, where the learner can read it in the editor. The root copy is `/etc/pagepotter/mariadb.json`. MariaDB only listens on the server itself.

## Backups

Every night, between 3:30 and 4:30, a systemd timer copies each site's folder to `/var/backups/pagepotter-sites/pagepotter/<date>.tar.gz` and keeps the last 7. `private/` is in it (the site's database, say); `vendor/` isn't, because composer installs it again from `composer.json`. If the server was off at that time, the copy is made after it starts.

The learner gets files back in the editor: **Backups** lists the copies, opens one to put single files back, or downloads it as a `.zip`. Each site's copies can be read by its own editor and by root, nobody else. On the server they're ordinary `.tar.gz` files:

```bash
sudo ls /var/backups/pagepotter-sites/pagepotter/
mkdir -p /tmp/restore
sudo tar -xzf /var/backups/pagepotter-sites/pagepotter/2026-12-08.tar.gz -C /tmp/restore
```

The copies live on the same disk as the site, so they protect against mistakes, not against losing the server: for that, keep a `.zip` somewhere else too. A copy takes about as much disk as the site (compressed), seven times. `sudo pagepotter backup-sites` makes one right away.

## More than one learner

Run `sudo pagepotter setup` again and pick `+` at "Which site" to add another learner: another site with its own domains, folder, editor, login and users. Each learner is kept apart from the others like a site from the rest of the server.

The first learner is `pagepotter` in every name; the next ones are `pagepotter-2`, `pagepotter-3` and so on: users `pagepotter-2` and `pagepotter-2-site`, settings in `/etc/pagepotter-2/`, the editor's data in `/var/lib/pagepotter-2/`, logs in `/var/log/pagepotter-2/`, nginx files and php-fpm pools called `pagepotter-2-site` and `pagepotter-2-editor`.

`update`, `apply` and `status` handle all of them. `uninstall` asks which one; while other learners stay, removing one takes its site out of nginx along with its editor (the files stay).

## If nginx already serves one of the domains

Say your site has been running for a while with its own nginx file. pagepotter can take the domain over: it switches that file off and serves the domain itself, with everything pagepotter does for its own site (PHP as `pagepotter-site`, fresh CSS and JS in the preview, the search-engine setting).

- Setup shows which file it is and asks first. The answer defaults to no, and saying no stops setup without changing anything.
- The file isn't deleted. It moves to `/etc/pagepotter/disabled/`, and `pagepotter uninstall` puts it back.
- Anything special in that file stops working (extra locations, a proxy, redirects). Make sure the site's folder is the one you tell pagepotter.
- The existing certificate is reused. If certbot got it some other way (its nginx plugin, say), pagepotter gets it again once through its own folder, so that later renewals work without anyone watching.
- pagepotter only takes over a file whose every domain is one of its two, and never nginx's default site. If the file also serves something else, setup stops and says which line to change.

## Files and folders

For the first learner (the others have `pagepotter-2` and so on in the same places):

| Path | What |
|---|---|
| `/opt/pagepotter/` | pagepotter itself (a git clone): the `pagepotter` command, `setup.sh`, the editor and the two small programs systemd runs (`services/`) |
| `/usr/local/sbin/pagepotter` | a link to `/opt/pagepotter/pagepotter`, so `sudo pagepotter` works anywhere |
| `/etc/pagepotter/pagepotter.conf` | the answers from the last setup |
| `/etc/pagepotter/editor.json` | the site folder, the site's address, the version and what the site uses, for the editor |
| `/etc/pagepotter/login.json` | the editor username, a bcrypt hash of the password, and the secret that signs the login cookie |
| `/etc/pagepotter/mariadb.json` | the site's MariaDB login, if it has one (root only) |
| `/etc/pagepotter/disabled/` | nginx files pagepotter took over, and a list of where they came from |
| `/var/lib/pagepotter/` | what the editor keeps: recent wrong passwords per IP address (`fails.json`, for the lockout), the typing-help setting (`settings.json`) and file history (`history/`); also composer's cache |
| `/var/lib/pagepotter-python/` | the site's Python environment, if Python is on |
| `/var/log/pagepotter/` | the site's logs from PHP, nginx, Python and package installs, shown in the editor |
| `/etc/logrotate.d/pagepotter` | keeps four weeks of those logs |
| `/etc/nginx/sites-available/pagepotter-site` | the website (linked from `sites-enabled`) |
| `/etc/nginx/sites-available/pagepotter-editor` | the editor (linked from `sites-enabled`) |
| `/etc/nginx/snippets/pagepotter-ssl.conf` | TLS settings for all of them |
| `/etc/php/<version>/fpm/pool.d/pagepotter-*.conf` | the two php-fpm pools |
| `/var/lib/php/pagepotter-*-tmp/` | upload folders for the two pools |
| `/etc/systemd/system/pagepotter-python.service` | the Python app, if Python is on |
| `/etc/systemd/system/pagepotter-packages.path`, `.service` | the package watcher and installer, if packages are on |
| `/etc/letsencrypt/renewal-hooks/deploy/pagepotter-reload-nginx.sh` | reloads nginx after a renewal |
| `/var/www/pagepotter-acme/` | where certbot puts its domain checks |
| `/var/backups/pagepotter/` | backups of the settings from each run (the newest 20) |
| `/var/backups/pagepotter-sites/pagepotter/` | the nightly copies of the site's files (the last 7) |
| `/etc/systemd/system/pagepotter-backup.timer`, `.service` | makes those copies (one for all learners) |

## Uploading files another way

The site's files belong to the user the editor runs as (`pagepotter` for a new folder). If you also copy files in over SFTP or a file manager as a different user, make sure the editor can still write them, for example by running `sudo chown -R pagepotter: /var/www/example.com` afterwards. Or point setup at a folder that your SFTP user already owns: the editor then runs as that user.

## Moving from pagepotter 0.3 or 0.2

`sudo pagepotter update` keeps everything as it was: the new questions (Python, the private folder, packages, MariaDB) count as no until you run `sudo pagepotter setup` and answer them.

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
- **502 Bad Gateway** on the editor or site: php-fpm isn't running or the pool didn't start (`systemctl status php*-fpm`), or, for a Python site, the app isn't running (`journalctl -u pagepotter-python`).
- **The editor can't save** ("no permission to write"): the file belongs to a different user than the editor; see *Uploading files another way* above.
- **The site's code can't write a file**: only `private/` is writable for it; see [The private folder](#the-private-folder).
- **Too many wrong passwords**: after 10 wrong tries from one address in 15 minutes, logins from it are refused for 15 minutes. Deleting `/var/lib/pagepotter/fails.json` clears it.
- **Something else**: `sudo pagepotter status` shows what works and what doesn't.
