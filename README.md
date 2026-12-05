# pagepotter

A small website and an in-browser code editor on your own server, for people learning web development by hand.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/screenshot-dark.png">
  <img alt="The pagepotter editor: file list on the left, HTML in the middle, the live page on the right" src="docs/screenshot-light.png">
</picture>

pagepotter turns a cheap VPS into a real website plus a simple editor for it. The learner opens the editor in a browser, writes HTML, CSS, JavaScript or PHP, presses Ctrl+S, and the change is live on a real domain. Nothing to install on their computer, no FTP, no build step.

It is meant to stay small. The editor is one PHP file and a bundled copy of CodeMirror; setup is one Python file that needs nothing beyond what certbot already installs.

## What you get

- **The site** at `https://example.com`, served by nginx, with PHP if you want it (plus the extensions most tutorials use, such as `mbstring`, `gd` and SQLite), and Python (a Flask app) if you want that.
- **A private folder** for the site's data, such as a SQLite database the editor can look inside; optionally MariaDB for MySQL tutorials.
- **Packages** listed in `composer.json` or `requirements.txt`, installed a few seconds after the list is saved.
- **The editor** at `https://edit.example.com`:
  - a file list with new file, new folder, rename/move, delete and upload (or drag files onto it)
  - syntax highlighting, auto-closing tags and brackets, search with Ctrl+F
  - [Emmet](https://emmet.io): type `ul>li*3`, press Tab
  - autocomplete for HTML, CSS, JavaScript and PHP, with the things beginners use first at the top
  - Ctrl+S saves in place and warns if the file was changed somewhere else in the meantime
  - a PHP syntax check on every save that highlights the line with the mistake, with a hint in plain English
  - **typing help** from Plain (nothing happens on its own, like Notepad) to Full (suggestions and Emmet)
  - **history**: every save keeps the version it replaces, and one click brings it back
  - **errors**: what the site's PHP and web server report, with hints for the common mistakes
  - a preview of the page next to the code, reloaded on every save, at full, phone, tablet or laptop width
  - copy a file's path or an `<img>` tag from the file list, and download the whole site as a `.zip`
  - a login page that keeps a computer logged in for 30 days after its last visit
- **HTTPS** for both, from Let's Encrypt, renewed automatically.
- **Isolation**: the learner's code runs as its own user, can only write in `private/`, and PHP can only see the site's folder. The editor can't touch anything outside it either.
- **More than one learner** if you like: running setup again adds another site with its own editor.
- **Search engines** stay away from the editor. Setup asks whether they may find the site.

## Who it's for

People starting out with web development, and the parents, teachers or mentors who set up a server for them. If you already use VS Code and Git, you don't need this. It is not a hosting panel either: one site and one editor per learner, and a few learners at most on a server.

## What you need

- A server running **Ubuntu 24.04 or 26.04**, or **Debian 12 or 13**, with root access. A 1 GB VPS is plenty.
- **Two domain names** pointing at the server: one for the site, one for the editor (for example `example.com` and `edit.example.com`). Free subdomains from [DuckDNS](https://www.duckdns.org) work fine.
- Ports 80 and 443 open.

It can share a server with other websites: it adds its own nginx files, backs up the rest first, and leaves them alone. If another nginx file already serves one of its domains, setup asks before taking that domain over.

## Install

```bash
sudo git clone https://github.com/amin2783/pagepotter.git /opt/pagepotter
sudo bash /opt/pagepotter/setup.sh
```

Setup asks for the two domains, the folder for the site's files, whether to run PHP, whether search engines may find the site, and a username and password for the editor. Then it installs what's missing (nginx, PHP, certbot), gets the certificates, and checks that everything answers. It takes a few minutes.

[docs/setup.md](docs/setup.md) lists everything it asks, does and touches.

## Afterwards

```bash
sudo pagepotter status      # what's set up, and whether the site and the editor answer
sudo pagepotter update      # get the newest version and set it up again, no questions
sudo pagepotter setup       # change an answer (Enter keeps the others), or add another learner
sudo pagepotter password    # new editor login; logs out every browser
sudo pagepotter uninstall   # remove pagepotter; the site's files are kept
```

## Documentation

- [Setup](docs/setup.md): requirements, questions, files, existing sites, troubleshooting
- [Using the editor](docs/editor.md): keys, Emmet, autocomplete, preview
- [Security](docs/security.md): what protects what, and what isn't covered
- [Roadmap](docs/roadmap.md): what comes next, and what won't

## Status

Version 0.3.0. It grew out of an editor built for one learner, but it is young: expect rough edges, and please [open an issue](https://github.com/amin2783/pagepotter/issues) when something breaks.

## License

[MIT](LICENSE). The bundled [CodeMirror 5](https://codemirror.net/5/) and [Emmet plugin for CodeMirror](https://github.com/emmetio/codemirror-plugin) are MIT licensed too; their license files are next to them in `editor/assets/`.
