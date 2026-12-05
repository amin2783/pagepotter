# Roadmap

pagepotter aims to stay small. Each item has to help someone in their first months of writing code by hand; anything that mainly helps experienced developers is out of scope.

## Next

**Typing helpers you can switch off.** Absolute beginners often learn best when the editor does nothing for them. A settings menu in the editor with three presets and a custom mix:

| Helper | Plain (like Notepad) | Helpers | Full |
|---|---|---|---|
| Line numbers | on | on | on |
| Syntax colours | off | on | on |
| Auto-indent | off | on | on |
| Auto-close tags | off | on | on |
| Auto-close brackets and quotes | off | on | on |
| Highlight matching tag or bracket | off | on | on |
| Suggestions | off | off | on |
| Emmet | off | off | on |

Custom lets each line be switched on its own. Settings are saved on the server, so they follow the learner to any computer.

**File history.** Every save keeps the previous version (the last 20 or so per file, outside the site folder), with a Restore list. Beginners don't use Git yet, and breaking a working page shouldn't be scary.

**Error drawer.** PHP errors from the server log, shown in the editor, for the cases where the page just goes blank.

**Small things:**

- Copy the path of a file, or an `<img>` tag for an image, from the file list; show image size and dimensions.
- A width switch on the preview (desktop / tablet / phone).
- Download the whole site as a `.zip`.
- Plain-English hints next to the most common PHP errors.

## Later

- **SQLite**, from PHP (and Python, once it's there). One file in a folder, no database server. Setup already installs PHP's SQLite driver with the common extensions; what's missing is a place for the database file outside the public folder, and a way to look inside it.
- **Python** as a small Flask app that restarts when it's saved, running as its own service with memory and CPU limits.
- **Packages from a file**, the way real projects do it. The learner lists what they need in `composer.json` (PHP) or `requirements.txt` (Python) and saves; the server installs it a few seconds later, and the install's messages show up in the editor. Underneath, a systemd watcher runs `composer install --no-scripts --no-plugins` or `pip install` (into the site's own virtual environment) as the site's owner, locked down: it can only write the site folder, with memory, CPU and time limits. nginx keeps `vendor/`, `composer.json` and `composer.lock` private. This comes together with Python and after the error drawer, which is where install errors would show. Composer can't install PHP extensions (those come from apt as root), which is why setup offers the common ones.
- **More than one learner** on a server: running setup again adds another site, editor, folder and set of users.
- **MariaDB**, optional, for following MySQL tutorials.

## Not planned

- Node.js, npm, build tools: too heavy for a 1 GB server and too much too early.
- Docker as a requirement.
- Templates, themes, drag-and-drop page building.
- Git integration, collaboration, AI assistants.
- A hosting panel for many unrelated users.

Ideas and disagreements are welcome in [issues](https://github.com/amin2783/pagepotter/issues).
