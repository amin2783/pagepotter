# Security

pagepotter puts a code editor on the internet and runs a beginner's PHP on the same server. This page describes what keeps those two in their lanes, and what is left to you.

## The editor

- **Its own domain.** The editor and the learner's site live on different domains, so the browser keeps them apart: JavaScript on the site (which a learner may copy from anywhere) can't read the editor or call it with the learner's login. Behind Tailscale Funnel they share a name and differ by port, which browsers also keep apart for pages, but not for cookies: there nginx takes the editor's login cookie out of what the site's PHP gets, and the editor's login form checks the whole address it was sent from, port included.
- **Login.** A login page; the password is stored as a bcrypt hash in `/etc/pagepotter/login.json`, which belongs to root: the editor can read it but not change it. After logging in, the browser gets a cookie signed with HMAC-SHA256 and a random secret from the same file. The cookie is `HttpOnly`, `Secure`, `SameSite=Lax`, has the `__Host-` prefix (only this exact domain, only over https), and runs out 30 days after the last visit. With "Remember me" unticked on the login page, it is a session cookie instead: the browser drops it when it closes, and the editor stops accepting it 12 hours after the last visit. Its signature includes the password hash, so a new password invalidates every existing cookie.
- **Password guessing.** After 10 wrong passwords from one IP address within 15 minutes, logins from that address are refused for 15 minutes; each wrong try also waits 0.7 s.
- **Cross-site requests.** Every API call must carry an `X-Editor` header, which a page on another site can't add without the browser asking the editor first (and the editor doesn't allow it). The login form also rejects posts from other origins.
- **Files.** Every path is normalised and checked to stay inside the site folder: no `..`, no following symlinks out of it. php-fpm's `open_basedir` enforces the same thing a second time: the editor's PHP can only open the site folder, its own code, its two settings files, its state folder, the site's logs and the nightly copies of its own site.
- **No shell.** `exec`, `system`, `shell_exec`, `passthru`, `proc_open`, `popen` and friends are disabled in the editor's PHP, and so is `putenv`, which together with `mail()` is a known way around that list. The PHP syntax check uses PHP's own parser, not a command.
- **Headers.** A Content-Security-Policy (the editor's page runs only its own scripts, can't be framed, and frames only the learner's site), `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, HSTS, `Cache-Control: no-store` on the editor's pages, and `noindex` for search engines (plus a `robots.txt` that disallows everything).
- **What the editor keeps.** File history and the typing-help setting are in its state folder, `/var/lib/pagepotter`, which only the editor's user can open. Downloads and every API call need the login.
- **The preview.** The learner's page is shown in a sandboxed frame without the right to navigate the editor's tab, so a script copied from somewhere can't send the editor away and lose unsaved work. Pages in the preview get a small script that sends their JavaScript errors to the editor; the editor only takes such messages from the site's own address, and only shows them, as text.

## The learner's site

- **PHP runs as `pagepotter-site`**, a user with no login that can read the site's files and write only in its `private/` folder (an ACL gives it that), which visitors can't open. PHP stays inside the site folder (`open_basedir`), shell functions and `putenv` are disabled, and each request is limited to 30 seconds and 64 MB.
- **The site's PHP has a php-fpm of its own** (`pagepotter-php.service`), held in by systemd too: the system is read-only (`ProtectSystem=strict`), home folders are hidden, `/tmp` is its own, and it may write only `private/`, its temp folder, PHP's sessions and its log. It gets at most 320 MB of memory, 80% of a CPU and 32 processes, and keeps only the rights it needs to start its workers as `pagepotter-site`. So a mistake in PHP's own limits, or in the learner's code, still meets systemd's.
- **The nightly job** (the copy of the site and the server check) is a systemd service that runs as root (to read all of `private/`) but can only read files and may write only in `/var/backups/pagepotter-sites/`. It reaches the internet for one thing: asking GitHub which pagepotter version is the newest. Only root and the editor can read the copies and the check's result.
- **Behind Tailscale Funnel** nginx listens on `127.0.0.1` only, and trusts the visitor's address that Tailscale passes on (`X-Forwarded-For`) only from there. Everyone on the internet can reach the site and the editor's login page, as with a domain.
- **MariaDB** only listens on the server itself. Each site gets its own database and user; the login is in `private/database.txt`, which visitors can't open.
- **Errors are shown on the page** (`display_errors` on), because that's how beginners find their mistakes. They also go to `/var/log/pagepotter/site-php.log`, which only the site's PHP (to write) and the editor (to show them) can open. That also means visitors can see error messages, including file paths. Fine for a learning site. If the site becomes something real, start its PHP files with `ini_set('display_errors', '0');` (pagepotter writes its pool file again on every setup and update, so changes there don't last).
- **Never served:** dotfiles (`.git`, `.env`, ...) and `private/`.

## Signed releases

`sudo pagepotter update` installs only releases, and only signed ones. Each release's git tag is signed with the maker's SSH key, and the copy of pagepotter on the server has the matching public keys in `/opt/pagepotter/allowed_signers`. Update fetches the tags, takes the newest release that's newer than the installed one, and checks its signature against the `allowed_signers` *it already has*, not the one that comes with the new release. It also checks that the release follows the installed version. Anything else stops the update, and the installed version keeps running.

So someone who gets into the GitHub repository, but not the maker's key, can't change what servers run. The first install trusts what `git clone` brings, as with any software you download.

- **A new key.** A release that adds the new key to `allowed_signers` is signed with the old key; later releases can then be signed with the new one, and a release after that can drop the old key.
- **A lost key.** Without it, no server can be updated in the usual way. A server takes the new key with a fresh copy of pagepotter, which keeps the site, its files and the answers: `sudo mv /opt/pagepotter /root/pagepotter-old`, then `sudo git clone https://github.com/amin2783/pagepotter.git /opt/pagepotter` and `sudo pagepotter apply`. The same goes for a stolen key, once the repository is safe again.
- **Checking by hand:** `git -C /opt/pagepotter -c gpg.ssh.allowedSignersFile=/opt/pagepotter/allowed_signers verify-tag v0.11.0`

## Not covered

- **One login.** There is one username and password, and no two-factor login. Use a long password.
- **Backups somewhere else.** The nightly copies, the file history and the `.zip` download all live on the same server: they help with mistakes, not with losing the server. Copy the site somewhere else now and then.
- **Server hardening.** SSH, the firewall, system updates and the rest of the server are up to you. Enabling Ubuntu's or Debian's unattended security updates is a good idea.
- **What the learner publishes.** The site is public. A PHP form that writes files, or a page that includes user input, can be exploited like on any other server; the isolation above limits the damage to the site folder.

## Reporting a problem

Please report security problems privately through [GitHub's security advisories](https://github.com/amin2783/pagepotter/security/advisories/new) rather than in a public issue.
