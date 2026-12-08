# Using the editor

Open the editor's address (for example `https://edit.example.com`) and log in. With **Remember me for 30 days** ticked (it is, unless you untick it), the computer stays logged in for 30 days after its last visit, and every visit renews that. On a shared computer, untick it: the login then ends when the browser closes (or 12 hours after the last visit).

## The screen

- **Top bar:** the pagepotter name (it opens the project page in a new tab), **Files** to show or hide the file list (the editor remembers which), the site's address and the open file, then **History**, **Save**, **Preview**, **Site ↗** and **Log out**.
- **Left: files.** Click a file to open it, a folder to open or close it. The folder you clicked last is where new files and uploads go (shown as "New files go in"). Hover a file to copy its path (⧉), rename (✎) or delete (✕) it, right-click it for everything else, and drag it onto a folder to move it there (see [Moving and copying files](#moving-and-copying-files)). At the bottom of the list, **⤓ .zip** downloads the whole site, **Backups** lists the nightly copies (see [Backups](#backups)), and **Tips** shows the keys worth knowing. The folder **private 🔒** is for the site's data, and shows up once something is in it (see below).
- **Middle: the code**, in [Monaco](https://microsoft.github.io/monaco-editor/), the code editor inside VS Code, with GitHub's light or dark colours (whichever the computer uses). It knows HTML, CSS, JavaScript, PHP, Python, JSON, Markdown, SQL and SVG; other text files open without colours. Under it, **Errors** lists what went wrong on the site, **Theme** switches between light, dark and auto (like the computer), and **Typing help** sets how much the editor does for you.
- **Right: the preview** (closed at first; open it with **Preview**). It shows the page on the real site and reloads every time you save. Drag the bar between code and preview to resize it. **Phone**, **Tablet** and **Laptop** show the page at that width (made smaller when the pane is narrower); **Fit** fills the pane. **Site ↗** opens the site in a new tab.

Pictures, PDFs and other files that aren't text open in the preview. For a picture, the status line shows its size in pixels.

## Keys

| Keys | What it does |
|---|---|
| Ctrl+S | save |
| Tab | indent (or pick the highlighted suggestion, Emmet's too) |
| Shift+Tab | un-indent |
| Ctrl+Space | show suggestions |
| Enter / Tab (with suggestions open) | pick the highlighted one |
| Esc | close suggestions |
| Ctrl+Z | undo (also after loading an older version from History) |
| Ctrl+/ | comment or uncomment the line |
| Ctrl+F | search |
| Ctrl+G | go to line |
| F1 | every command the editor has, with its keys |

On a Mac, use Cmd instead of Ctrl.

Indenting is Monaco's own: 4 spaces, or whatever a file already uses (a file indented with 2 spaces stays at 2). A closing tag typed by hand, like `</tr>`, moves back to line up with its opening tag.

## Typing help

**Typing help**, at the bottom right, sets how much the editor does on its own:

| | Beginner | Intermediate | Pro |
|---|---|---|---|
| Line numbers | on | on | on |
| Indent new lines | off | on | on |
| Close HTML tags | off | on | on |
| Close brackets and quotes | off | on | on |
| Highlight the matching tag or bracket | off | on | on |
| Suggestions | off | off | while typing |
| Emmet | off | off | on |
| Pop-ups over the code (what a tag means, a function's arguments) | off | on | on |

The code is coloured in all of them. **Beginner** types only what you type, a good way to learn the tags by heart, and is where it starts. **Intermediate** closes tags as you type them (`<p>` becomes `<p>|</p>`, and Enter between the two puts the closing tag two lines down), closes brackets and quotes, and indents new lines. Change any switch and it becomes **Custom**; suggestions can also come only when you press Ctrl+Space. Line numbers can be switched off in Custom, but errors name a line, so they help. The choice is saved on the server, so it's the same on every computer.

## Emmet

With Emmet on (Typing help: Pro), type an abbreviation: it shows at the top of the suggestions, and Tab (or Enter) turns it into code.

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

- in HTML (also in `.php` files), tag names, attributes and their values, and the closing tag after `</`
- in CSS, property names and values
- in PHP code, common functions, and the variables already used in the file
- in Python and JavaScript, the words already used in the file
- in JSON (`composer.json`, say), mistakes are underlined as you type

Hovering a tag or a CSS property shows what it does. Ctrl+Space opens the list by hand, unless suggestions are off.

## Saving

Ctrl+S (or **Save**) writes the file. A dot next to the file name means there are unsaved changes, and the browser warns before you leave the page with unsaved work.

If the file was changed somewhere else after you opened it (another tab, another program), the editor asks before overwriting it.

For `.php` files, every save also checks the code for syntax errors. A red bar shows the first error with a hint in plain English, and clicking it jumps to the line. The file is saved either way.

For `.html` files, every save checks the tags: a tag that's never closed (`<div>` without `</div>`), a closing tag with nothing to close, or an `<img>` without `alt` text. Browsers show the page anyway, often not as meant, so the bar says where to look. Tags HTML allows you to leave open, like `<p>` and `<li>`, don't count.

## History

Every save keeps the version it replaces. **History** lists the earlier versions of the open file, newest first: the last 20, and one a day for a month before that. Pick one and it's loaded into the editor. Save to keep it, or press Ctrl+Z to go back to what you had.

Renaming a file takes its history along. Deleting one keeps its history: make a new file with the same name and open History to get it back. History covers the text files the editor opens, and lives on the server outside the site's folder.

## Backups

Every night the server copies the whole site, and keeps the last 7 copies. **Backups**, at the bottom of the file list, lists them by day:

- **Open** shows the files in that copy. Type part of a name to find one, then **Put back** copies it into the site as it was that day. That also brings back a file that was deleted, or a picture that got replaced. If the file is there now, a text file's current content goes to its History first, so that can come back too.
- **⤓ .zip** downloads the whole copy.

`vendor/` isn't in the copies (composer installs it again from `composer.json`); `private/` is.

## Errors

When the site's PHP, Python or the web server runs into a problem, it shows up under **Errors**, newest first, along with what package installs and `print()` say. After the preview reloads, the button shows how many are new. This is where to look when a page stays blank or says "500 Internal Server Error". Visits that pagepotter turns away on purpose aren't listed: bots try addresses like `/.git/config` or `/.env` on every website, and the server refuses them.

Each error says when it happened and, for the common ones, what it usually means in plain English. Click one that names a file and line to jump there. **Clear** hides the ones listed now.

## The private folder and databases

When the site runs PHP or Python, it has a folder called **private 🔒**. Visitors can't open it, and it's the only place the site's code may write files: keep a SQLite database there, or the messages a guestbook form saves. The file list leaves it out while it's empty, so it shows up once the code has saved something there (or when you make a folder called `private` yourself, to put a file in it by hand).

Click a SQLite database (a `.db`, `.sqlite` or `.sqlite3` file) to look inside: its tables, how many rows each has, and a box for `SELECT` queries. The editor only looks; the site's code is what changes the database.

If the site has MariaDB, `private/database.txt` holds its login.

## Python

If the site runs Python, `app.py` is a Flask app, and every address that isn't a file goes to it. A folder with an `index.html` (or `index.php`) shows that page instead, so the home page goes to the app only when there's no `index.html` next to `app.py`. Saving a `.py` file starts the app again, and the preview reloads a moment later. Mistakes show on the page and under Errors, with only the lines from the site's own files; so does what `print()` prints.

## Packages

If packages are on, list what the site needs and save: `composer.json` for PHP (then `require __DIR__ . '/vendor/autoload.php';` in the code), `requirements.txt` for Python. The server installs them a few seconds later, and what the install says shows under Errors.

## Paths and pictures

Hover a file and click ⧉ to copy the path that leads to it from the open file: `images/cat.png` from `index.html`, `../images/cat.png` from a page in a folder. Paste it into a link (`href`) or a picture (`src`). With no file open, it copies the path from the top of the site (`/images/cat.png`), which works from any page.

Pictures also get **<img>**, which copies a ready tag: `<img src="images/cat.png" alt="">`. Fill in `alt` with a few words about the picture.

## Moving and copying files

- **Drag** files or folders onto a folder to move them there. Hold Ctrl while dropping (Option on a Mac) to copy them instead.
- **Right-click** a file or folder for Cut, Copy, Paste, Duplicate, Rename, Download and Delete. Right-click a folder, or the empty space below the files, for New file, New folder and Upload here.
- **Ctrl+click** (Cmd+click on a Mac) and **Shift+click** select several at once.
- After clicking in the file list, **Ctrl+C**, **Ctrl+X** and **Ctrl+V** copy, cut and paste there too, **Delete** deletes and **F2** renames. A copied file pastes into the code as its path.
- A copy whose name is taken gets "copy" added: `index copy.html`. Moving never replaces anything: if the name is taken, rename one of them first.

## Uploads

**Upload**, drag files from your computer onto the file list (onto a folder to put them there), or copy files on your computer and paste them into the file list. A pasted screenshot becomes `pasted-<date and time>.png`. Up to 50 MB per upload. If a file with the same name exists, the editor asks whether to replace it (a replaced text file keeps its old version in History).

## Download the site

**⤓ .zip** downloads the whole site as one `.zip` file, named after the site and the date. It's a handy copy to keep, but no backup on its own: put it somewhere safe. To download one file, or one folder as a `.zip`, right-click it; that also works for the files in `private/`, which the site never serves.

## Logging out

**Log out** in the top bar ends the login on that computer. Changing the password on the server (`sudo pagepotter password`) logs out everywhere.

## Keys for people who know VS Code

The editor is VS Code's, so VS Code's keys work. The editor doesn't list them, so they don't get in a beginner's way; **F1** shows every command with its keys. The ones people use most:

| Keys | What it does |
|---|---|
| Alt+click | add a cursor |
| Shift+Alt+drag | select a box |
| Ctrl+D | add the next copy of the selection |
| Ctrl+Shift+L | select every copy |
| Ctrl+Alt+↑ / ↓ | add a cursor above / below |
| Ctrl+U | undo the last cursor change |
| Esc | back to one cursor |
| Alt+↑ / ↓ | move the line up / down |
| Shift+Alt+↑ / ↓ | copy the line up / down |
| Ctrl+Shift+K | delete the line |
| Ctrl+Enter, Ctrl+Shift+Enter | new line below / above |
| Ctrl+L | select the line |
| Ctrl+] / Ctrl+[ | indent / outdent |
| Shift+Alt+→ / ← | grow / shrink the selection |
| Ctrl+Shift+\ | jump to the matching bracket |
| Shift+Alt+A | toggle a block comment |
| Ctrl+Shift+[ / ] | fold / unfold |
| Alt+Z | line wrapping on or off |
| Ctrl+H | replace |
| F3, Shift+F3 | next / previous match |
| Ctrl+P | go to a file by typing part of its name |

On a Mac, use Cmd instead of Ctrl, and Option instead of Alt.
