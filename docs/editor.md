# Using the editor

Open the editor's address (for example `https://edit.example.com`) and log in. A computer stays logged in for 30 days after its last visit; every visit renews that.

## The screen

- **Top bar:** the pagepotter name (it opens the project page in a new tab), **Files** to show or hide the file list, the site's address and the open file, then **Save**, **Preview**, **Site ↗** and **Log out**.
- **Left: files.** Click a file to open it, a folder to open or close it. The folder you clicked last is where new files and uploads go (shown as "New files go in"). Hover a file to rename (✎) or delete (✕) it. Renaming to a path like `images/cat.png` moves it.
- **Middle: the code.**
- **Right: the preview** (closed at first; open it with **Preview**). It shows the page on the real site and reloads every time you save. Drag the bar between code and preview to resize. **Site ↗** opens the site in a new tab.

Images, PDFs and other non-text files open in the preview instead of the editor.

## Keys

| Keys | What it does |
|---|---|
| Ctrl+S | save |
| Tab | expand an Emmet abbreviation, or indent |
| Shift+Tab | un-indent |
| Ctrl+Space | show suggestions |
| Enter / Tab (with suggestions open) | pick the highlighted one |
| Esc | close suggestions |
| Ctrl+/ | comment or uncomment the line |
| Ctrl+F | search |
| Alt+G | go to line |

On a Mac, use Cmd instead of Ctrl.

## Emmet

Type an abbreviation and press Tab:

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

While typing, a list of suggestions appears:

- in HTML, after `<` (tag names) and inside a tag (attributes)
- in CSS, property names and values
- in JavaScript, in `.js` files and `<script>` blocks
- in PHP, common functions and the variables already used in the file

It stays out of the way in plain text, strings and comments. Ctrl+Space opens it anywhere.

## Saving

Ctrl+S (or **Save**) writes the file. A dot next to the file name means there are unsaved changes, and the browser warns before you leave the page with unsaved work.

If the file was changed somewhere else after you opened it (another tab, another program), the editor asks before overwriting it.

For `.php` files, every save also checks the code for syntax errors. A red bar shows the first error, and clicking it jumps to the line. The file is saved either way.

## Uploads

**Upload** or drag files onto the file list. Up to 50 MB per upload. If a file with the same name exists, the editor asks whether to replace it.

## Logging out

**Log out** in the top bar ends the login on that computer. Changing the password on the server (`sudo pagepotter password`) logs out everywhere.
