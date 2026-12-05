# Setup

`setup.sh` turns a Debian or Ubuntu server into a site plus an editor for it. Run it as root from the pagepotter folder:

```bash
sudo bash setup.sh
```

Running it again is safe. It remembers the last answers, so you can press Enter through everything you don't want to change.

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
| Editor username and password | `learner` | asked on the first run; later runs offer to keep it |

The first time a server uses Let's Encrypt, setup also asks you to accept their [Subscriber Agreement](https://letsencrypt.org/repository/) and, optionally, for an email address for expiry warnings.

## What it does

1. **Checks** the system, the answers, and that both domains point at this server. If the server sits behind NAT (some cloud providers), the public address isn't on any network interface, so setup asks `api.ipify.org` for it.
2. **Installs** what's missing: nginx, certbot, php-fpm, php-cli, curl, openssl, and the PHP extensions if you said yes. If the extensions fail to install, setup warns and carries on; the site works without them.
3. **Backs up** `/etc/nginx` and the php-fpm pool folders to `/var/backups/pagepotter/before-<date>.tar.gz`.
4. **Users and folders**:
   - The editor runs as the owner of the site folder. For a new folder that is a new system user, `pagepotter`, with no login. If an existing folder belongs to root, setup offers to hand it to `pagepotter`, because the editor must never run as root.
   - If PHP is on, the site's PHP runs as `pagepotter-site`, a second user that can read the site but not change it.
   - A new site folder gets one small `index.html` so there's something to see.
5. **Installs the editor** to `/opt/pagepotter/editor`.
6. **PHP**: two php-fpm pools, one for the editor and one for the site (if PHP is on). Each is limited to the folders it needs (`open_basedir`) and has shell functions such as `exec` disabled.
7. **nginx and certificates**: for each domain without a certificate, it first serves plain http so Let's Encrypt can check the domain, then asks certbot for a certificate, then writes the full https site. A renewal hook reloads nginx when certbot renews a certificate.
8. **Checks** that the editor asks for a login, its libraries load, logging in works, the site answers, PHP runs as the right user and has the extensions, and the search-engine setting took effect.

If php-fpm, nginx or certbot fails at any point, setup restores the backup from step 3 and reloads, so other sites on the server keep working.

## Files and folders

| Path | What |
|---|---|
| `/opt/pagepotter/editor/` | the editor (`index.php`) and its bundled libraries (`assets/`) |
| `/var/lib/pagepotter/config.json` | the site folder and address the editor works on |
| `/var/lib/pagepotter/login.json` | the editor username, a bcrypt hash of the password, and the secret that signs the login cookie |
| `/var/lib/pagepotter/fails.json` | recent wrong passwords per IP address (for the lockout) |
| `/etc/pagepotter/pagepotter.conf` | the answers from the last run |
| `/etc/nginx/sites-available/pagepotter-site` | the website (linked from `sites-enabled`) |
| `/etc/nginx/sites-available/pagepotter-editor` | the editor (linked from `sites-enabled`) |
| `/etc/nginx/snippets/pagepotter-ssl.conf` | TLS settings for both |
| `/etc/php/<version>/fpm/pool.d/pagepotter-*.conf` | the two php-fpm pools |
| `/etc/letsencrypt/renewal-hooks/deploy/pagepotter-reload-nginx.sh` | reloads nginx after a renewal |
| `/var/www/pagepotter-acme/` | where certbot puts its domain checks |
| `/var/backups/pagepotter/` | backups from each run (the newest 20) |
| `/usr/local/sbin/pagepotter-update` | the update command (only when setup ran from a git clone) |

## If nginx already serves the website's domain

When another nginx file already has the website's domain in a `server_name`, setup doesn't touch it. It only adds the editor and points it at the folder you gave. The PHP and search-engine answers then don't apply, because that's the other file's job. Things you may want to add to that site's `server` block by hand:

```nginx
# fresh CSS/JS in the editor's preview after every save
add_header Cache-Control "no-cache" always;
# keep search engines out
add_header X-Robots-Tag "noindex, nofollow" always;
```

Make sure the site's root is the same folder the editor edits.

## Uploading files another way

The site's files belong to the user the editor runs as (`pagepotter` for a new folder). If you also copy files in over SFTP or a file manager as a different user, make sure the editor can still write them, for example by running `sudo chown -R pagepotter: /var/www/example.com` afterwards. Or point setup at a folder that your SFTP user already owns: the editor then runs as that user.

## Updating

```bash
sudo pagepotter-update
```

Setup installs this command when you ran it from a git clone. It runs `git pull` in that clone (as the clone's owner, so root never writes into your folder), then `sudo bash setup.sh --update`. Update mode asks nothing: it reuses the answers in `/etc/pagepotter/pagepotter.conf`, installs the new editor, rewrites the pools and nginx files, and runs the checks. Backups and rollback work the same as in a normal run, and only the newest 20 backups are kept.

If something on the server no longer matches the saved answers (a certificate is missing, another nginx file now serves one of the domains, the site folder is gone), update mode stops and asks you to run `sudo bash setup.sh` instead. If `git pull` refuses because files in the clone were changed by hand, `git status` in the clone shows which.

`setup.sh` exits with 0 when everything worked, 1 when it stopped (and restored the old settings), and 2 when it finished but some checks failed.

## Change the password

```bash
sudo bash setup.sh --password
```

This also logs out every browser that was logged in, because the login cookie's signature includes the password hash.

## Uninstall

```bash
sudo bash setup.sh --uninstall
```

It removes the editor and asks whether to stop serving the site too. It never deletes the site's files. Certificates, the `pagepotter` users, and nginx/PHP/certbot themselves stay; the script prints how to remove them if you want to.

## Troubleshooting

- **"points to …, not this server"**: the domain's DNS record isn't set or hasn't spread yet. Check with `dig +short example.com`, wait a few minutes, run setup again.
- **certbot fails**: almost always DNS or a closed port 80. Let's Encrypt has to reach `http://<domain>/.well-known/acme-challenge/` from the internet. Setup shows the end of certbot's log.
- **502 Bad Gateway** on the editor or site: php-fpm isn't running or the pool didn't start. `systemctl status php*-fpm` and `journalctl -u php*-fpm` show why.
- **The editor can't save** ("no permission to write"): the file belongs to a different user than the editor; see *Uploading files another way* above.
- **Too many wrong passwords**: after 10 wrong tries from one address in 15 minutes, logins from it are refused for 15 minutes. Deleting `/var/lib/pagepotter/fails.json` clears it.
