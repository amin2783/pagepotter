# Using the editor

Open the editor's address (for example `https://edit.example.com`) and log in. A computer stays logged in for 30 days after its last visit; every visit renews that.

## The screen

- **Top bar:** the pagepotter name (it opens the project page in a new tab), **Files** to show or hide the file list, the site's address and the open file, then **History**, **Save**, **Preview**, **Site ↗** and **Log out**.
- **Left: files.** Click a file to open it, a folder to open or close it. The folder you clicked last is where new files and uploads go (shown as "New files go in"). Hover a file to copy its path (⧉), rename (✎) or delete (✕) it. Renaming to a path like `images/cat.png` moves it. **⤓ .zip** downloads the whole site. The folder **private 🔒** is for the site's data (see below).
- **Middle: the code.** Under it, **Errors** lists what went wrong on the site, and **Typing help** sets how much the editor does for you.
- **Right: the preview** (closed at first; open it with **Preview**). It shows the page on the real site and reloads every time you save. Drag the bar between code and preview to resize it. **Phone**, **Tablet** and **Laptop** show the page at that width (made smaller when the pane is narrower); **Fit** fills the pane. **Site ↗** opens the site in a new tab.

Pictures, PDFs and other files that aren't text open in the preview. For a picture, the status line shows its size in pixels.

## Keys

| Keys | What it does |
|---|---|
| Ctrl+S | save |
| Tab | expand an Emmet abbreviation, or indent |
| Shift+Tab | un-indent |
| Ctrl+Space | show suggestions |
| Enter / Tab (with suggestions open) | pick the highlighted one |
| Esc | close suggestions |
| Ctrl+Z | undo (also after loading an older version from History) |
| Ctrl+/ | comment or uncomment the line |
| Ctrl+F | search |
| Alt+G | go to line |

On a Mac, use Cmd instead of Ctrl.

## Typing help

**Typing help**, at the bottom right, sets how much the editor does on its own:

| | Plain | Helpers | Full |
|---|---|---|---|
| Line numbers | on | on | on |
| Colours for the code | off | on | on |
| Indent new lines | off | on | on |
| Close HTML tags | off | on | on |
| Close brackets and quotes | off | on | on |
| Highlight the matching tag or bracket | off | on | on |
| Suggestions | off | off | while typing |
| Emmet | off | off | on |

**Plain** is like Notepad: the editor types only what you type, a good way to learn the tags by heart. **Full** is where it starts. Change any switch and it becomes **Custom**; suggestions can also come only when you press Ctrl+Space. Line numbers can be switched off in Custom, but errors name a line, so they help. The choice is saved on the server, so it's the same on every computer.

## Emmet

With Emmet on (Typing help: Full), type an abbreviation and press Tab:

| Type | You get |
|---|---|
| `!` | a full HTML page skeleton |
| `p` | `<p></p>` |
| `ul>li*3` | a list with three items |
| `div.box` | `<div class="box"></div>` |
| `a[href=about.html]` | a link to about.html |
| `m10` (in CSS) | `margin: 10px;` |

Emmet works in `.html` and `.css` files, and in the HTML parts of `.php` files (not inside `<?php ... ?>`). The [Emmet cheat sheet](https://docs.emmet.io/cheat-sheet/) has the rest.

## Suggestions

With suggestions on, a list appears while typing:

- in HTML, after `<` (tag names) and inside a tag (attributes)
- in CSS, property names and values
- in JavaScript, in `.js` files and `<script>` blocks
- in PHP, common functions and the variables already used in the file

It stays out of the way in plain text, strings and comments. Ctrl+Space opens it anywhere.

## Saving

Ctrl+S (or **Save**) writes the file. A dot next to the file name means there are unsaved changes, and the browser warns before you leave the page with unsaved work.

If the file was changed somewhere else after you opened it (another tab, another program), the editor asks before overwriting it.

For `.php` files, every save also checks the code for syntax errors. A red bar shows the first error with a hint in plain English, and clicking it jumps to the line. The file is saved either way.

## History

Every save keeps the version it replaces. **History** lists the earlier versions of the open file, newest first: the last 20, and one a day for a month before that. Pick one and it's loaded into the editor. Save to keep it, or press Ctrl+Z to go back to what you had.

Renaming a file takes its history along. Deleting one keeps its history: make a new file with the same name and open History to get it back. History covers the text files the editor opens, and lives on the server outside the site's folder.

## Errors

When the site's PHP, Python or the web server runs into a problem, it shows up under **Errors**, newest first, along with what package installs and `print()` say. After the preview reloads, the button shows how many are new. This is where to look when a page stays blank or says "500 Internal Server Error".

Each error says when it happened and, for the common ones, what it usually means in plain English. Click one that names a file and line to jump there. **Clear** hides the ones listed now.

## The private folder and databases

When the site runs PHP or Python, it has a folder called **private 🔒**. Visitors can't open it, and it's the only place the site's code may write files: keep a SQLite database there, or the messages a guestbook form saves.

Click a SQLite database (a `.db`, `.sqlite` or `.sqlite3` file) to look inside: its tables, how many rows each has, and a box for `SELECT` queries. The editor only looks; the site's code is what changes the database.

If the site has MariaDB, `private/database.txt` holds its login.

## Python

If the site runs Python, `app.py` is a Flask app, and every address that isn't a file goes to it. Saving a `.py` file starts the app again, and the preview reloads a moment later. Mistakes show on the page and under Errors, with only the lines from the site's own files; so does what `print()` prints.

## Packages

If packages are on, list what the site needs and save: `composer.json` for PHP (then `require __DIR__ . '/vendor/autoload.php';` in the code), `requirements.txt` for Python. The server installs them a few seconds later, and what the install says shows under Errors.

## Paths and pictures

Hover a file and click ⧉ to copy the path that leads to it from the open file: `images/cat.png` from `index.html`, `../images/cat.png` from a page in a folder. Paste it into a link (`href`) or a picture (`src`). With no file open, it copies the path from the top of the site (`/images/cat.png`), which works from any page.

Pictures also get **<img>**, which copies a ready tag: `<img src="images/cat.png" alt="">`. Fill in `alt` with a few words about the picture.

## Uploads

**Upload** or drag files onto the file list. Up to 50 MB per upload. If a file with the same name exists, the editor asks whether to replace it (a replaced text file keeps its old version in History).

## Download the site

**⤓ .zip** downloads the whole site as one `.zip` file, named after the site and the date. It's a handy copy to keep, but no backup on its own: put it somewhere safe.

## Logging out

**Log out** in the top bar ends the login on that computer. Changing the password on the server (`sudo pagepotter password`) logs out everywhere.
