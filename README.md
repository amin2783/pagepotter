# pagepotter

A small website and an in-browser code editor on your own server, for people learning web development by hand.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/screenshot-dark.png">
  <img alt="The pagepotter editor: file list on the left, HTML in the middle, the live page on the right" src="docs/screenshot-light.png">
</picture>

pagepotter turns a cheap or free server, or a computer at home, into a real website plus a simple editor for it. The learner opens the editor in a browser, writes HTML, CSS, JavaScript or PHP, presses Ctrl+S, and the change is live on a real domain. Nothing to install on their computer, no FTP, no build step.

It is meant to stay small. The editor is a PHP file with its own JavaScript and CSS, plus a bundled copy of Monaco, the code editor inside VS Code; setup is one Python file that only uses Python's standard library.

## What you get

- **The site** at `https://example.com`, served by nginx, with PHP if you want it (plus the extensions most tutorials use, such as `mbstring`, `gd` and SQLite).
- **A private folder** for the site's data, such as a SQLite database the editor can look inside; optionally MariaDB for MySQL tutorials.
- **The editor** at `https://edit.example.com`:
  - a file list with new file, new folder, rename/move, delete and upload (or drag files onto it)
  - [Monaco](https://microsoft.github.io/monaco-editor/), the code editor inside VS Code, in GitHub's light and dark colours (following the computer, or picked with a switch), for HTML, CSS, JavaScript, PHP, JSON, Markdown, SQL and SVG: colours, indenting, closing tags and brackets, search with Ctrl+F, and VS Code's keys
  - [Emmet](https://emmet.io): type `ul>li*3`, press Tab
  - suggestions for HTML, CSS and PHP while typing
  - Ctrl+S saves in place and warns if the file was changed somewhere else in the meantime
  - a check on every save: PHP syntax errors with a hint in plain English, and in HTML a tag that's never closed, a closing tag with nothing to close, or a picture without `alt`
  - **typing help** from Beginner (the editor types only what you type) to Pro (suggestions and Emmet)
  - **history**: every save keeps the version it replaces, and one click brings it back
  - **a note when the server needs looking after**: a backup that didn't work, a disk nearly full, a certificate that isn't renewing, a new version
  - **backups**: the server copies the whole site every night and keeps a week of copies; the editor puts single files back from them, or downloads a day as a `.zip`
  - **errors**: what the site's PHP and web server report, and the JavaScript errors and missing files of the pages in the preview, with hints for the common mistakes
  - a preview of the page next to the code, reloaded on every save, at full, phone, tablet or laptop width
  - a file list where you drag files into folders, or right-click to copy, paste, duplicate, rename or download them; paste a screenshot to upload it
  - copy a file's path or an `<img>` tag from the file list, and download the whole site as a `.zip`
  - a login page with "Remember me for 30 days", so a computer stays logged in (untick it on a shared computer)
- **HTTPS** for both, from Let's Encrypt (or from Tailscale, behind Tailscale Funnel), renewed automatically.
- **Isolation**: the learner's code runs as its own user in a systemd sandbox, can only write in `private/`, and PHP can only see the site's folder. The editor can't touch anything outside it either.
- **Updates** with one command, which installs only releases signed by their maker.
- **Search engines** stay away from the editor. Setup asks whether they may find the site.

## Who it's for

People starting out with web development, and the parents, teachers or mentors who set up a server for them. If you already use VS Code and Git, you don't need this. It is not a hosting panel either: one server, one site, one editor. A second learner gets a second server (a free one works: see [A free server](docs/free-server.md)).

## What you need

- A server running **Ubuntu 24.04 or 26.04**, or **Debian 12 or 13**, with root access and a public IP address. A 1 GB VPS is plenty (see [How much it uses](#how-much-it-uses)). Free ones work too: [A free server](docs/free-server.md) shows how to get one from Oracle Cloud or Google Cloud, so with a DuckDNS name the whole thing can cost nothing.
- **A domain name** pointing at the server, for example `example.com`. The editor goes on `edit.example.com`, so that name has to point there too. A free name from [DuckDNS](https://www.duckdns.org) works: `myname.duckdns.org`, with the editor at `edit.myname.duckdns.org`, which DuckDNS answers by itself.
- Ports 80 and 443 open.

No public address or domain, like a computer at home behind a router? With [Tailscale Funnel](docs/setup.md#tailscale-funnel), the site gets a name and a certificate from Tailscale and needs neither.

It can share a server with other websites: it adds its own nginx files, backs up the rest first, and leaves them alone. If another nginx file already serves one of its domains, setup asks before taking that domain over.

## How much it uses

Measured with Ubuntu 24.04's packages: the disk sizes are what setup installs on a standard server (apt's "recommended" extras left out), and the memory is what the real programs use with pagepotter's settings. Other systems and bigger sites will differ a little.

**Disk**

| Part | Disk | Notes |
|---|---|---|
| pagepotter itself | 12 MB | the command, the editor and Monaco, with git's history |
| nginx | 1.5 MB | |
| PHP 8.3 | 23 MB | php-fpm and the command line |
| certbot | 8.5 MB | not with Tailscale Funnel |
| git | 27 MB | only if the server doesn't have it yet |
| *If you choose them:* | | |
| the six PHP extensions | 20 MB | |
| MariaDB | 185 MB | plus 113 MB of data before the first table |
| *Grows with use:* | | |
| config backups | under 1 MB | the newest 20 |
| site backups | about the site's size, compressed, 7 times | a copy every night, the last 7 kept |
| logs | small | four weeks, compressed |
| file history | small | text files only: 20 versions each, and one a day for a month |

So a PHP site with setup's defaults (PHP and its common extensions) takes about 60 MB, plus git if the server lacks it. MariaDB is the only big part.

**Memory**

| Part | Memory | Notes |
|---|---|---|
| nginx | 10 MB | one worker per CPU |
| php-fpm | 7 MB | the system's, for the editor, while nobody edits |
| the site's php-fpm | 5 MB | its own service, while nobody visits a PHP page |
| the editor | 15 MB | per PHP process while someone edits, at most two; gone 30 seconds after the last request |
| the site's PHP | 9 MB | per PHP process for a small page while visitors load PHP pages, at most four, each capped at 64 MB; gone 30 seconds later. The PHP extensions add a few MB to each process. |
| MariaDB | 100 MB | if you chose it, with its default settings |
| *Only while they run:* | | |
| `pagepotter` | 27 MB | during setup, update or status |
| certbot | 45 MB | a few seconds, twice a day, when it checks the certificates |

The editor runs in the learner's browser, so the server only sends it: about 1.4 MB the first time (compressed), after which the browser keeps it until pagepotter's next update. In the browser it needs about as much as a busy web page, so any laptop or desktop handles it; phones can open it, but Monaco isn't made for typing on them.

When nobody is editing or visiting, nginx and php-fpm take about 16 MB together, and the site's own php-fpm about 5 MB more; while the learner edits a PHP site, about 45 MB. A server that already runs nginx or php-fpm for other sites shares them.

## Install

```bash
sudo git clone https://github.com/amin2783/pagepotter.git /opt/pagepotter
sudo bash /opt/pagepotter/setup.sh
```

Setup asks for the domain and a username and password for the editor. It shows the rest of its settings (the editor at `edit.<domain>`, PHP with the common extensions, the site folder, search engines kept out, and so on), and you can change them or press Enter. Then it installs what's missing (nginx, PHP, certbot), gets the certificates, and checks that everything answers. It takes a few minutes.

[docs/setup.md](docs/setup.md) lists everything it asks, does and touches.

## Afterwards

```bash
sudo pagepotter status      # what's set up, and whether the site and the editor answer
sudo pagepotter update      # the newest signed release, set up again with no questions
sudo pagepotter setup       # change an answer (Enter keeps the others)
sudo pagepotter password    # new editor login; logs out every browser
sudo pagepotter uninstall   # remove pagepotter; the site's files are kept
```

## Documentation

- [Setup](docs/setup.md): requirements, questions, files, existing sites, Tailscale Funnel, troubleshooting
- [A free server](docs/free-server.md): Oracle Cloud, Google Cloud, or a computer at home
- [Using the editor](docs/editor.md): keys, Emmet, suggestions, preview
- [Security](docs/security.md): what protects what, and what isn't covered
- [Roadmap](docs/roadmap.md): what comes next, and what won't

## Status

Version 0.11.0. It grew out of an editor built for one learner, but it is young: expect rough edges, and please [open an issue](https://github.com/amin2783/pagepotter/issues) when something breaks.

## License

[MIT](LICENSE). The bundled [Monaco editor](https://github.com/microsoft/monaco-editor), [Emmet](https://github.com/emmetio/emmet), [emmet-monaco-es](https://github.com/troy351/emmet-monaco-es) and the colours of [GitHub's VS Code theme](https://github.com/primer/github-vscode-theme) are MIT licensed too; their license files are next to them in `editor/assets/`, and `tools/build-monaco.sh` shows how that copy was made.
