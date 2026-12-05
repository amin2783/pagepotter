# Changelog

## Unreleased

- `sudo pagepotter-update`: pulls the newest version into the git clone setup ran from and applies it. Setup installs it when run from a clone; uninstall removes it.
- `setup.sh --update`: reapplies everything with the answers from the last run, without questions or a terminal. It stops and points to a normal run when the server no longer matches those answers.
- `setup.sh` exits with 2 when it finished but some checks failed.
- Only the newest 20 config backups are kept in `/var/backups/pagepotter/`.
- Setup asks whether to install the PHP extensions most tutorials use (`mbstring`, `gd`, `curl`, `xml`, `zip`, `sqlite3`), default yes, and checks that the site's PHP has them. Installs from v0.1.0 get the question on the next `sudo bash setup.sh`; `pagepotter-update` doesn't install them on its own.

## v0.1.0 (2026-12-05)

First public release.

- `setup.sh`: asks for the site's and the editor's domains, the site folder, PHP or not, and whether search engines may find the site; installs nginx, php-fpm and certbot as needed; gets Let's Encrypt certificates; sets up isolated php-fpm pools; backs up and restores the configuration if anything fails; checks the result. `--password` changes the editor login, `--uninstall` removes pagepotter and keeps the site's files.
- Editor: file list with new, rename/move, delete and upload; CodeMirror 5 with syntax highlighting, auto-closing tags and brackets and search; Emmet; suggestions for HTML, CSS, JavaScript and PHP; save with Ctrl+S, with a warning when the file changed elsewhere; PHP syntax check on save; preview next to the code that reloads on save; login page with a 30-day cookie that renews on every visit, and a lockout after repeated wrong passwords.
- The editor's libraries are bundled (no CDNs) and cached by browsers for a year.
- Search engines are always kept out of the editor; setup asks about the site.

### Known issues and limitations

- Tested in a local sandbox and with a local browser, but not yet installed on a real server. Certificates from Let's Encrypt and living next to other sites set up by certbot's nginx plugin are the least tested parts.
- Updating means `git pull` and running `setup.sh` through every question again (pressing Enter keeps each answer). `setup.sh` also exits with 0 when some of its final checks failed, so scripts can't tell.
- Each run adds a backup to `/var/backups/pagepotter/`, and none are ever removed.
- If setup fails after it installed the new editor files, the rollback restores nginx and php-fpm but not the previous editor files.
- When nginx already serves the website's domain, setup only adds the editor. That site's PHP still runs however it did before, without pagepotter's separate user and folder limits.
- No packages for the learner: PHP has only the extensions php-fpm installs by default (no `mbstring`, `gd`, `curl`, SQLite or MySQL drivers), there is no Composer, and no Python.
- The firewall isn't touched; ports 80 and 443 have to be opened by hand.
- One editor login, no two-factor login, and no backups of the site's files.
