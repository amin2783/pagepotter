# Changelog

Each version's "Known issues and limitations" are written when the next version comes out: what that version got wrong or lacked, and the next one changes. Limits that stay are in [docs/security.md](docs/security.md) ("Not covered") and [docs/roadmap.md](docs/roadmap.md) ("Not planned").

## v0.11.0 (2026-12-10)

- **Tailscale Funnel**, for a computer without a public address or a domain of its own: a PC at home, a Raspberry Pi, a cloud VM behind NAT. Install Tailscale on it, then give setup the computer's Tailscale name (`machine.tailnet.ts.net`; setup shows it). The site is at `https://<that name>`, the editor at `https://<that name>:8443`, and Tailscale brings the visitors in and looks after the certificates, so there's no DNS to set up, no port to open and no certificate to renew. It hasn't run on a real Funnel yet.
- **JavaScript errors under Errors.** Pages in the preview tell the editor about their JavaScript errors (promises that fail, too) and about pictures, scripts and stylesheets that don't load, each with a hint in plain words, and a click opens the file at the line. nginx adds the small script that reports them only when a page opens in the editor's preview; visitors get the site as it is.
- The nightly job also checks the server: free disk space, how long the certificates have left, and whether a newer pagepotter is out (it asks GitHub). When something needs whoever looks after the server, the editor shows **⚠ Server** at the bottom, with what to run; while all is well, nothing shows. `sudo pagepotter nightly` runs the job by hand (it was `backup-sites`), and `sudo pagepotter status` says when it last ran.
- Safer backups: SQLite databases are copied through SQLite itself, so a copy never catches one halfway through a write, and a night's copy is skipped (the older ones stay) when it would leave less than 512 MB of disk free. Folders, empty ones too, and links are kept as they are, and `vendor/` is copied too.
- **The site's PHP has a service of its own** (`pagepotter-php.service`), held in by systemd as well as by PHP's own limits: it may write only in `private/`, its temp folder and its log, and it gets at most 320 MB of memory, 80% of a CPU and 32 processes. The editor's PHP stays in the system's php-fpm.
- **Only signed releases:** `sudo pagepotter update` installs the newest release whose tag is signed with a key in the installed copy's `allowed_signers`, and only when it follows the installed version. Someone who got into the GitHub repository without the release key can't change servers. Before, update installed whatever was on the main branch.
- **A smaller first download** for the editor: about 1.4 MB instead of 1.9 MB. Monaco is built without the parts nothing here uses (inline completions, code lenses, the diff editors and a few more), and nginx compresses the editor's files better, its icon font too.
- A `404.html` at the top of the site is the page for addresses that don't exist.
- On a server without a mail server, PHP's `mail()` sends nothing and says nothing. Those calls now show under **Errors**, with a hint to save the messages in `private/` instead.
- The placeholder page of a new site links to MDN's "Your first website".
- Setup no longer asks for an email address for Let's Encrypt: their expiry warnings stopped in 2025, and an address given now only goes to their mailing list.
- **Note:** pagepotter 0.4.0 to 0.10.2 could run a Python (Flask) app and install packages from `composer.json` or `requirements.txt`; 0.11.0 and later can't. pagepotter is about HTML, CSS, JavaScript and PHP, and those two parts were the biggest and least used. `sudo pagepotter update` switches their services off (a Python app's files in `/var/lib/pagepotter-python` can then be deleted); a site that needs them should stay on 0.10.2.
- Gone: what moved installs from pagepotter 0.1, 0.2 and 0.3 (`setup.sh --update`, `--password` and `--uninstall`, the old login and settings places, and the docs about moving).
- For maintainers: the editor's JavaScript and CSS live in `editor/app.js` and `editor/app.css` instead of inside `index.php` (served the same way, still no build step); `tools/release.sh` makes and signs a release; and the command's tests are in `tests/` (`python3 tests/test_command.py`, no CI; where nginx is installed they also have nginx read the files pagepotter writes).

## v0.10.2 (2026-12-08)

- **⤓ .zip** and **Backups** moved to the bottom of the file list, and the tips there are folded behind a **Tips** button (closed at first). The list of files gets the room.
- The editor remembers whether the file list was hidden with **Files**, and whether the tips are open, in that browser.

### Known issues and limitations

- Nothing tells anyone when a nightly copy fails, the disk fills up, a certificate stops renewing or a new version is out, unless someone runs `sudo pagepotter status` on the server.
- A nightly copy can catch a SQLite database halfway through a write, and the copies don't check for disk space first.
- JavaScript errors only show in the browser's developer tools, where a beginner doesn't look.
- The site's PHP runs in the system's php-fpm, held in by `open_basedir` and disabled functions, without a systemd sandbox of its own.
- The server needs a public IP address and a domain.
- `pagepotter update` installs whatever is on GitHub's main branch, without checking who made it.
- The first visit to the editor downloads about 1.9 MB: nginx compresses its files only lightly, and its icon font not at all.
- A missing address always gets nginx's own "404 Not Found" page.
- PHP's `mail()` fails without a word on a server without a mail server.
- Setup asks for an email address that Let's Encrypt no longer uses for expiry warnings.

## v0.10.1 (2026-12-08)

- Setup's yes/no questions take only y, yes, n or no (or Enter for the default) and ask again otherwise. Before, anything that wasn't a "y" counted as no, so a typo at "Go ahead?" quietly cancelled setup. Ctrl+D at any question stops the command with a short message instead of taking the default (or, at the password, a Python error), and characters the terminal sends garbled are asked again.

### Known issues and limitations

- The tips under the file list are always shown and take room from the list, and hiding the list with **Files** is forgotten on reload.

## v0.10.0 (2026-12-08)

- One domain is enough: setup asks for the site's domain and puts the editor on `edit.<that domain>`. A free DuckDNS name covers both, because DuckDNS answers `edit.myname.duckdns.org` by itself; with your own domain, add a record for `edit` (or `*`). The editor's domain is still in the settings, to put it somewhere else, and one chosen before stays.
- One site per server: the numbered learners (`pagepotter-2`, ...) are gone, and so are "Which site?" and picking a site by its domain. A second learner gets a second server; small cloud VMs are free, and the docs say where.
- **Note:** pagepotter 0.4.0 to 0.9.1 could set up more than one learner on a server; 0.10.0 and later versions can't. A server with several learners has to stay on 0.9.1 (`sudo git -C /opt/pagepotter checkout v0.9.1`).

### Known issues and limitations

- Anything but "y" at a yes/no question counts as no, so a typo can cancel setup or a takeover without a word.
- Ctrl+D at a question takes its default, and at the password question it ends in a Python error, as do characters the terminal sends garbled.

## v0.9.1 (2026-12-08)

- Typing help's Beginner is quieter: no pop-ups when the mouse rests on a tag or property, no argument hints while typing a function call, and no "F1 lists all commands" tip. Intermediate and Pro keep them.

### Known issues and limitations

- Setup asks for two domains, though the editor's is almost always `edit.` plus the site's.
- More than one learner per server makes setup, status and uninstall ask which site, for a case few installs have.

## v0.9.0 (2026-12-08)

- Setup asks less: the two domains (the editor's defaults to `edit.` plus the site's), then it shows the settings it will use and asks "Change any of these?". Pressing Enter keeps them: PHP with the common extensions, a `private/` folder, no Python, packages or MariaDB, search engines kept out. Running setup again shows the last answers the same way.
- Nightly backups: a systemd timer copies each site's files every night and keeps the last 7 (`private/` included, `vendor/` left out). In the editor, **Backups** lists the copies: open one to put single files back (a deleted file, a replaced picture), or download it as a `.zip`. Each site's copies can be read only by root and that site's editor. `sudo pagepotter status` shows the newest one, and `sudo pagepotter backup-sites` makes one right away.
- An HTML check on every save, next to the PHP one: a tag that's never closed, a closing tag with nothing to close, or an `<img>` without `alt` shows in the red bar with its line. Tags HTML lets you leave open (`<p>`, `<li>`, `<td>`, ...) don't count.
- The whole editor and its login page are in GitHub's colours now, not just the code, and a **Theme** switch at the bottom picks light, dark or auto (like the computer). The choice is kept in a cookie, so the page has the right colours from the start.
- The roadmap lists what isn't planned, with the reasons: a web page for server settings, a choice of code editors, the editor on the site's own domain, and installing by piping a script into a shell.

### Known issues and limitations

- Beginner shows the same pop-ups over the code as Pro (what a tag means, a function's arguments), which makes it look busier than it is.

## v0.8.0 (2026-12-08)

- More languages: JavaScript, JSON, Markdown, SQL and SVG/XML files get colours too (so does JavaScript inside `<script>`), and JSON files show their mistakes as you type. JavaScript gets colours and the words already in the file as suggestions, but not VS Code's full JavaScript helper: measured in Chrome, that helper alone takes about 95 MB of the browser's memory; the colours take about 3 MB.
- The code is in GitHub's colours: GitHub Light or GitHub Dark, following the computer's setting. They're made from GitHub's own VS Code theme when Monaco is bundled.

### Known issues and limitations

- Setup asks every question, even when the defaults would do.
- No backups of the site's files: History only covers text files saved in the editor, so a deleted picture is gone.
- Nothing checks HTML for unclosed tags.
- Only the code area is in GitHub's colours (the side panels and the bar aren't), and there's no way to pick light or dark other than the computer's setting.

## v0.7.0 (2026-12-08)

- The editor is [Monaco](https://microsoft.github.io/monaco-editor/), the code editor inside VS Code, instead of CodeMirror 5. It knows four languages: HTML, CSS, PHP and Python. Other text files (JavaScript, JSON, plain text) open without colours or help.
- Indenting is Monaco's own: 4 spaces, or whatever a file already uses. Enter between `<tr>` and `</tr>` puts the closing tag two lines down, lined up with the opening one, and a closing tag typed by hand moves back to line up with its opening tag, in `.php` files too.
- Typing help starts at Beginner for a new site (a choice made before stays as it was). Intermediate and Pro close a tag as soon as its `>` is typed: `<p>` becomes `<p>|</p>`.
- Suggestions come from Monaco and VS Code's HTML and CSS helpers: tags, attributes and their values, the closing tag after `</`, CSS properties and values, and a short description when hovering a tag or property. `.php` files get the HTML ones in their HTML parts, and PHP's common functions inside `<?php ... ?>`.
- Emmet abbreviations show at the top of the suggestions; Tab or Enter expands them. Emmet's other actions (wrap with an abbreviation, remove a tag, and so on) are gone.
- The keys are VS Code's; F1 lists every command with its keys.
- The browser downloads more the first time: about 1.5 MB instead of about 0.2 MB (compressed), then keeps it until the next update. `tools/build-monaco.sh` makes the bundled copy; servers never run it.

### Known issues and limitations

- JavaScript, JSON, Markdown and SQL files open as plain text, and code inside `<script>` isn't coloured.

## v0.6.2 (2026-12-08)

- Closing HTML tags: tags that hold other tags (`section`, `header`, `nav`, `main`, `footer`, `ul`, `table`, `form`, `div`, ...) get their closing tag two lines down, with the cursor on an indented line between. Tags that hold text (`h1` to `h6`, `p`, `li`, `a`, `button`, ...) stay on one line. CodeMirror's own list dates from HTML 4: it split `h1` and `p` but not `section` or `nav`.

### Known issues and limitations

- A closing tag can end up indented one step too far, for example `</tr>` after a few `<th>` lines.
- New lines are indented by 2 spaces, and a new site starts at the Pro typing help.

## v0.6.1 (2026-12-06)

- The file list leaves out `private/` while it's empty, and the note under it is gone: until the site's code saves something there, the folder was one more thing for a beginner to wonder about. It shows up as soon as something is in it, or when you make a folder called `private`. Hovering its name still explains it.
- The hint for a "Permission denied" error says where the site's code can save files instead (`__DIR__ . '/private/...'`), and that the folder appears in the file list once something is in it.

### Known issues and limitations

- Closing an HTML tag puts `h1`, `p` and `button` on three lines but keeps `section`, `nav`, `header` and `footer` on one.

## v0.6.0 (2026-12-06)

- Typing help's presets are called Beginner, Intermediate and Pro (they were Plain, Helpers and Full; a saved choice stays as it was). The code is coloured in all of them, so the "Colours for the code" switch is gone.
- The login page has a "Remember me for 30 days" tick, on by default. Unticked, the login ends when the browser closes, or 12 hours after the last visit. Logins from before stay remembered.
- The Errors list leaves out visits pagepotter's own rules turn away ("access forbidden by rule"). Bots try `/.git/config`, `/.env` and the like on every website, and on a public site those lines could fill the whole list.

### Known issues and limitations

- The empty `private/` folder shows in the file list with a note under it, which confuses beginners who haven't written code that saves files yet.
- The hint for a "Permission denied" error doesn't say where the site's code can save files.

## v0.5.0 (2026-12-05)

- Moving and copying files: drag files and folders onto a folder to move them (hold Ctrl, or Option on a Mac, to copy), or right-click for New file, New folder, Upload here, Cut, Copy, Paste, Duplicate, Rename, Copy path, Open on the site, Download, Download as .zip and Delete. Ctrl+click and Shift+click select several. In the file list, Ctrl+C, Ctrl+X, Ctrl+V, Delete and F2 work too. A copy whose name is taken gets "copy" added; a move never replaces anything.
- Files copied on the computer, or a screenshot, can be pasted into the file list to upload them, and files dragged in from the computer land in the folder they're dropped on.
- Single files (also the ones in `private/`) and any folder as a `.zip` can be downloaded.
- Emmet's other actions have keys now: next and previous edit point, wrap with an abbreviation, balance, go to the tag pair, remove a tag, split or join a tag, plus or minus 1 on a number, work out a sum, select the next or previous part, and comment a tag or rule.
- For people who know VS Code, without showing up anywhere in the editor (docs/editor.md lists them): several cursors (Alt+click, Ctrl+D, Ctrl+Shift+L, Ctrl+Alt+Up/Down), box selection, moving, copying and deleting lines, selecting a line, growing and shrinking the selection, jumping to the matching bracket, block comments, folding, line wrapping on Alt+Z, Ctrl+G, Ctrl+H, F3, and Ctrl+P to go to a file. Other copies of the selected text are highlighted, unless typing help is Plain.
- Opening `private/` in the file list shows a short note under it on what the folder is for.
- Fixed: with Python on, the home page and every other folder went to the app even when they had an `index.html` or `index.php`. Those pages come first now; the app gets the folders without one, and every address that isn't a file.
- Setup installs packages without apt's "recommended" extras: Python with Flask takes 6 MB instead of 36 (no Babel translations, no cryptography), certbot and MariaDB a little less. composer gets `unzip`, which it needs, and leaves out `require-dev` packages.
- The README says how much disk and memory each part takes, measured with Ubuntu 24.04's packages and the real programs.
- Four more files from CodeMirror 5.65.18 are bundled for this: the Sublime key map (for its multi-cursor and line commands; the keys themselves are VS Code's), folding, and match highlighting.

### Known issues and limitations

- Bots probing the site for `/.git/config`, `/.env` and similar files fill the Errors list with "access forbidden by rule" lines, up to the 200 it shows, hiding the learner's own errors.
- The Plain typing-help preset also switches off the colours for the code.
- The editor always keeps a computer logged in for 30 days; on a shared computer the only way out is Log out.

## v0.4.0 (2026-12-05)

Installs from 0.3 keep working as they are after `sudo pagepotter update`: the new questions count as no until `sudo pagepotter setup` asks them.

- More than one learner: `sudo pagepotter setup` and `+` at "Which site" adds another site with its own domains, folder, editor, login and users (`pagepotter-2`, `pagepotter-3`, ...). `update`, `apply` and `status` handle all of them; `password` and `uninstall` ask which, or take its domain. The first learner keeps every name it had.
- A private folder: with PHP or Python on, `private/` in the site folder is the one place the site's code may write (an ACL gives the site's user that), and visitors can't open it. The editor shows it with a lock.
- SQLite: the editor opens `.db`, `.sqlite` and `.sqlite3` files to show their tables and run `SELECT`s, read-only.
- Python: a Flask app in `app.py`, for every address that isn't a file. It runs as the site's user in a systemd service with memory and CPU limits, and starts again when a `.py` file changes. Mistakes and `print()` show on the page and under Errors, trimmed to the lines from the site's own files.
- Packages from a file: `composer.json` and `requirements.txt` are installed a few seconds after they're saved, by a systemd watcher that runs as the owner of the site's files in a sandbox, with composer's scripts and plugins off. What the install says shows under Errors. `vendor/` and the lists are never served.
- MariaDB, optional: a database and a user per site, with the login in `private/database.txt`.
- The checks also write in `private/` as the site, open it as a visitor, ask the Python app, and log in to MariaDB.

### Known issues and limitations

- With Python on, a folder's `index.html` or `index.php` is never shown: the home page and every other folder go to the app.
- composer is installed without `unzip`, which it needs, and apt brings its "recommended" extras along: Python with Flask takes 36 MB instead of 6.
- Files can only be moved by renaming them with a path, one at a time: no copying, no drag and drop, no right-click menu, and only the whole site downloads (so the files in `private/` can't be downloaded at all).
- Emmet only expands abbreviations; its other actions (next edit point, wrap, balance, ...) have no keys.
- No multiple cursors or other editing shortcuts beyond the basics.

## v0.3.0 (2026-12-05)

- Typing help: Plain (the editor types only what you type, like Notepad), Helpers (colours, indenting, closing tags and brackets), Full (also suggestions and Emmet; where it starts), or a custom mix, including suggestions only on Ctrl+Space. The choice is saved on the server, so it follows the learner to any computer.
- File history: every save keeps the version it replaces (the last 20, plus one a day for a month), outside the site folder. **History** loads one into the editor; saving keeps it, Ctrl+Z goes back. A renamed file takes its history along, and a deleted one leaves it behind, so making the file again brings the versions back.
- Errors: the site's PHP errors and nginx's errors for the site go to `/var/log/pagepotter/` (four weeks are kept), and the editor lists them under **Errors**, newest first, with a count of new ones after the preview reloads. An error that names a file and line opens it there. The most common PHP errors come with a hint in plain English, here and in the PHP check on save.
- The file list copies a file's path (counted from the open file) or a ready `<img>` tag for a picture. Opening a picture shows its size in pixels.
- The preview can show the page at a phone's, a tablet's or a laptop's width, made smaller when the pane is narrower.
- **⤓ .zip** downloads the whole site, written straight to the browser (no temporary copy on the server).
- The checks also make sure the site's PHP errors reach the editor's list.

### Known issues and limitations

- One learner per server.
- The site's PHP can't write anywhere, so a SQLite database or a form that saves to a file has nowhere to go, and the editor can't open a database.
- No Python, no packages from `composer.json` or `requirements.txt`, and no MariaDB.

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

### Known issues and limitations

- The editor always helps the same amount (suggestions, Emmet, closing tags); there is no way to type plainly.
- No file history: a bad save can only be undone with the editor's undo, and only until the page is reloaded.
- PHP errors only show on the page itself, so a blank page or a 500 gives no clue in the editor.
- The preview only shows the page at the width of its pane, and the site can't be downloaded from the editor.

## v0.1.0 (2026-12-05)

First public release.

- `setup.sh`: asks for the site's and the editor's domains, the site folder, PHP or not, and whether search engines may find the site; installs nginx, php-fpm and certbot as needed; gets Let's Encrypt certificates; sets up isolated php-fpm pools; backs up and restores the configuration if anything fails; checks the result. `--password` changes the editor login, `--uninstall` removes pagepotter and keeps the site's files.
- Editor: file list with new, rename/move, delete and upload; CodeMirror 5 with syntax highlighting, auto-closing tags and brackets and search; Emmet; suggestions for HTML, CSS, JavaScript and PHP; save with Ctrl+S, with a warning when the file changed elsewhere; PHP syntax check on save; preview next to the code that reloads on save; login page with a 30-day cookie that renews on every visit, and a lockout after repeated wrong passwords.
- The editor's libraries are bundled (no CDNs) and cached by browsers for a year.
- Search engines are always kept out of the editor; setup asks about the site.

### Known issues and limitations

- Updating means `git pull` and running `setup.sh` through every question again (pressing Enter keeps each answer), and `setup.sh` exits with 0 even when some of its final checks failed, so scripts can't tell.
- Each run adds a backup to `/var/backups/pagepotter/`, and none are ever removed.
- If setup fails after it installed the new editor files, the rollback restores nginx and php-fpm but not the previous editor files.
- When nginx already serves the website's domain, setup only adds the editor. That site's PHP still runs however it did before, without pagepotter's separate user and folder limits.
- The checks can run right after nginx reloads, while it still answers with the old settings.
- `putenv` isn't disabled in the PHP pools, a known way around the disabled shell functions, and the editor's page has no Content-Security-Policy, so the preview can send the editor's tab somewhere else.
- PHP has only the extensions php-fpm installs by default: no `mbstring`, `gd`, `curl` or SQLite.
