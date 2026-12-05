# Changelog

## v0.1.0 (2026-12-05)

First public release.

- `setup.sh`: asks for the site's and the editor's domains, the site folder, PHP or not, and whether search engines may find the site; installs nginx, php-fpm and certbot as needed; gets Let's Encrypt certificates; sets up isolated php-fpm pools; backs up and restores the configuration if anything fails; checks the result. `--password` changes the editor login, `--uninstall` removes pagepotter and keeps the site's files.
- Editor: file list with new, rename/move, delete and upload; CodeMirror 5 with syntax highlighting, auto-closing tags and brackets and search; Emmet; suggestions for HTML, CSS, JavaScript and PHP; save with Ctrl+S, with a warning when the file changed elsewhere; PHP syntax check on save; preview next to the code that reloads on save; login page with a 30-day cookie that renews on every visit, and a lockout after repeated wrong passwords.
- The editor's libraries are bundled (no CDNs) and cached by browsers for a year.
- Search engines are always kept out of the editor; setup asks about the site.
