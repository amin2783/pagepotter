# Changelog

## v0.2.0 (2026-12-05)

Servers set up with 0.1 move over by themselves: in the old clone, run `git pull` and then `sudo bash setup.sh` once (see "Moving from pagepotter 0.1" in docs/setup.md).

- pagepotter is now run with the `pagepotter` command: `setup`, `update`, `status`, `password`, `uninstall` and `apply`. It's one Python file that only uses what comes with Python, and Python is already on the server because certbot is written in it. `setup.sh` is now a short starter for `pagepotter setup`; its 0.1 options still work.
- pagepotter lives in `/opt/pagepotter` as a git clone, and the editor is served from there. `pagepotter update` runs `git pull` and sets everything up again without questions. If the new version fails, it goes back to the previous one together with the old settings. If there's nothing new, it says so and asks whether to reinstall anyway.
- When another nginx file already serves one of the domains, setup asks to take that domain over instead of only adding the editor. The file is switched off (kept in `/etc/pagepotter/disabled/` and put back by `pagepotter uninstall`), and a certificate that certbot got some other way is fetched again once, so renewals keep working. The editor-only mode is gone.
- `pagepotter status` shows the settings, checks the site and the editor, and says how long each certificate has left.
- The editor's settings and login moved to `/etc/pagepotter` and belong to root: the editor can read them but not change them.
- The editor's page has a Content-Security-Policy (only its own scripts run, and only the site can be framed), and the preview frame can no longer send the editor's tab somewhere else.
- `putenv` is disabled in both PHP pools, closing a known way around the disabled shell functions.
- The checks wait until nginx really serves the new settings; before, they could run against the old ones right after a reload.
- `pagepotter` exits with 2 when it finished but some checks failed. Only the newest 20 config backups are kept.
- The editor shows the pagepotter name and a small clay pot in its top bar and on the login page, linking to the project page (in a new tab, so unsaved work stays put). The browser tab has the pot as its icon and ends in "pagepotter". The learner's site shows none of this.
- Setup asks whether to install the PHP extensions most tutorials use (`mbstring`, `gd`, `curl`, `xml`, `zip`, `sqlite3`), default yes, and checks that the site's PHP has them. Installs from 0.1 get the question on the next `sudo pagepotter setup`; `pagepotter update` doesn't install them on its own.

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
