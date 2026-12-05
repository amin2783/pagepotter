# Roadmap

pagepotter aims to stay small. Each item has to help someone in their first months of writing code by hand; anything that mainly helps experienced developers is out of scope.

## Next

The typing helpers, file history, the error list and the small things from the last list are done (see the changelog). Next, roughly in this order:

- **SQLite**, from PHP (and Python, once it's there). One file in a folder, no database server. Setup already installs PHP's SQLite driver with the common extensions; what's missing is a place for the database file outside the public folder, and a way to look inside it.
- **Python** as a small Flask app that restarts when it's saved, running as its own service with memory and CPU limits.
- **Packages from a file**, the way real projects do it. The learner lists what they need in `composer.json` (PHP) or `requirements.txt` (Python) and saves; the server installs it a few seconds later, and the install's messages show up in the editor. Underneath, a systemd watcher runs `composer install --no-scripts --no-plugins` or `pip install` (into the site's own virtual environment) as the site's owner, locked down: it can only write the site folder, with memory, CPU and time limits. nginx keeps `vendor/`, `composer.json` and `composer.lock` private. This comes together with Python. Composer can't install PHP extensions (those come from apt as root), which is why setup offers the common ones.
- **More than one learner** on a server: running setup again adds another site, editor, folder and set of users.
- **MariaDB**, optional, for following MySQL tutorials.

## Not planned

- Node.js, npm, build tools: too heavy for a 1 GB server and too much too early.
- Docker as a requirement.
- Templates, themes, drag-and-drop page building.
- Git integration, collaboration, AI assistants.
- A hosting panel for many unrelated users.

Ideas and disagreements are welcome in [issues](https://github.com/amin2783/pagepotter/issues).
