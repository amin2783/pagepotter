# Security

pagepotter puts a code editor on the internet and runs a beginner's PHP on the same server. This page describes what keeps those two in their lanes, and what is left to you.

## The editor

- **Its own domain.** The editor and the learner's site live on different domains, so the browser keeps them apart: JavaScript on the site (which a learner may copy from anywhere) can't read the editor or call it with the learner's login.
- **Login.** A login page; the password is stored as a bcrypt hash in `/var/lib/pagepotter/login.json`. After logging in, the browser gets a cookie signed with HMAC-SHA256 and a random secret from the same file. The cookie is `HttpOnly`, `Secure`, `SameSite=Lax`, has the `__Host-` prefix (only this exact domain, only over https), and runs out 30 days after the last visit. Its signature includes the password hash, so a new password invalidates every existing cookie.
- **Password guessing.** After 10 wrong passwords from one IP address within 15 minutes, logins from that address are refused for 15 minutes; each wrong try also waits 0.7 s.
- **Cross-site requests.** Every API call must carry an `X-Editor` header, which a page on another site can't add without the browser asking the editor first (and the editor doesn't allow it). The login form also rejects posts from other origins.
- **Files.** Every path is normalised and checked to stay inside the site folder: no `..`, no following symlinks out of it. php-fpm's `open_basedir` enforces the same thing a second time: the editor's PHP can only open the site folder, its own code and its state folder.
- **No shell.** `exec`, `system`, `shell_exec`, `passthru`, `proc_open`, `popen` and friends are disabled in the editor's PHP. The PHP syntax check uses PHP's own parser, not a command.
- **Headers.** `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, HSTS, `Cache-Control: no-store` on the editor's pages, and `noindex` for search engines (plus a `robots.txt` that disallows everything).

## The learner's site

- **PHP runs as `pagepotter-site`**, a user with no login that can read the site's files but not change them, and only inside the site folder (`open_basedir`). Shell functions are disabled there too, and each request is limited to 30 seconds and 64 MB.
- **Errors are shown on the page** (`display_errors` on), because that's how beginners find their mistakes. That also means visitors can see error messages, including file paths. Fine for a learning site; turn it off in `/etc/php/<version>/fpm/pool.d/pagepotter-site.conf` if the site becomes something real.
- **Dotfiles** (`.git`, `.env`, ...) are never served.

## Not covered

- **One login.** There is one username and password, and no two-factor login. Use a long password.
- **Backups of the site's files.** pagepotter backs up its own configuration changes, not the learner's work. Copy the site folder somewhere now and then.
- **Server hardening.** SSH, the firewall, system updates and the rest of the server are up to you. Enabling Ubuntu's or Debian's unattended security updates is a good idea.
- **What the learner publishes.** The site is public. A PHP form that writes files, or a page that includes user input, can be exploited like on any other server; the isolation above limits the damage to the site folder.

## Reporting a problem

Please report security problems privately through [GitHub's security advisories](https://github.com/amin2783/pagepotter/security/advisories/new) rather than in a public issue.
