# Roadmap

pagepotter aims to stay small. Each item has to help someone in their first months of writing code by hand; anything that mainly helps experienced developers is out of scope.

## Next

Everything from the earlier lists is in: typing helpers, file history, the error list, the small helpers, SQLite with a private folder, Python, packages from a file, MariaDB, the Monaco editor, a shorter setup, nightly backups the editor can restore from, and an HTML check on save (see the changelog). Nothing big is planned next. Ideas that may come, if they help learners:

- The same systemd sandbox for the site's PHP that its Python app has.
- A first real-world shakedown: pagepotter has mostly run in tests so far, and the first installs will show what needs fixing.

(Updates already follow releases: every change that reaches the main branch is a release.)

## Not planned

- Node.js, npm, build tools: too heavy for a 1 GB server and too much too early.
- Docker as a requirement.
- Templates and themes for the site, drag-and-drop page building.
- Git integration, collaboration, AI assistants.
- A hosting panel for many unrelated users, or a web page for the server's settings: those changes need root, and the editor is built so it can't touch the server. `sudo pagepotter setup` changes them.
- More than one learner per server (pagepotter 0.4 to 0.9 had it): one server, one site keeps setup and the editor simple. A second learner gets a second server; small cloud VMs are free.
- A choice of code editors: one editor (Monaco) is enough to keep working well.
- The editor on the site's own domain (`example.com/edit`): the site's JavaScript could then use the editor with the learner's login.
- An install by piping a script from the internet into a shell: the two install lines say what they do.

Ideas and disagreements are welcome in [issues](https://github.com/amin2783/pagepotter/issues).
