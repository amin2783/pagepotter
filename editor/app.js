// pagepotter editor: the page's script. index.php serves it as ?asset=js, with its hash in the
// URL so browsers keep it until it changes. No build step: edit and save. It runs after monaco.js
// (the bundled Monaco, see tools/build-monaco.sh) and reads its settings from #pp-config.
"use strict";
const CONFIG = JSON.parse(document.getElementById('pp-config').textContent);
const $ = (id) => document.getElementById(id);
const store = {
  get(k, d) { try { const v = localStorage.getItem('pp.' + k); return v === null ? d : JSON.parse(v); } catch { return d; } },
  set(k, v) { try { localStorage.setItem('pp.' + k, JSON.stringify(v)); } catch {} },
};

// ---- server calls -------------------------------------------------------------------------
async function api(op, body, query) {
  let url = '?api=' + encodeURIComponent(op);
  if (query) url += '&' + new URLSearchParams(query);
  const opts = { headers: { 'X-Editor': '1' }, credentials: 'same-origin' };
  if (body instanceof FormData) { opts.method = 'POST'; opts.body = body; }
  else if (body) { opts.method = 'POST'; opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body); }
  let res;
  try { res = await fetch(url, opts); }
  catch { const e = new Error('Can\'t reach the server. Check the internet connection.'); e.status = 0; throw e; }
  let data = null;
  try { data = await res.json(); } catch {}
  if (!res.ok || !data || data.error) {
    let msg = data && data.error;
    if (!msg) msg = res.status === 413 ? 'Too big for the server (limit 50 MB)'
                 : res.status === 401 ? 'You were logged out. Log in again in a new tab, then save here again.'
                 : 'Server error ' + res.status;
    const e = new Error(msg); e.status = res.status; throw e;
  }
  return data;
}

// ---- status line --------------------------------------------------------------------------
let statusTimer = 0;
function setStatus(text, kind = '', sticky = false) {
  const s = $('status');
  s.textContent = text; s.className = 'status ' + kind; s.title = text;
  clearTimeout(statusTimer);
  if (!sticky && kind !== 'err' && text) statusTimer = setTimeout(() => { s.textContent = ''; }, 6000);
}
const timeNow = () => new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });

// ---- file types ---------------------------------------------------------------------------
const ext = (p) => { const m = /\.([^./]+)$/.exec(p); return m ? m[1].toLowerCase() : ''; };
const isPage = (p) => ['html', 'htm', 'php'].includes(ext(p));
// The languages a beginner's site uses. Other text files open as plain text.
function languageFor(p) {
  switch (ext(p)) {
    case 'html': case 'htm': return 'html';
    case 'php': case 'phtml': return 'php';
    case 'css': return 'css';
    case 'py': return 'python';
    case 'js': case 'mjs': return 'javascript';
    case 'json': return 'json';
    case 'md': return 'markdown';
    case 'sql': return 'sql';
    case 'svg': case 'xml': return 'xml';
    default: return 'plaintext';
  }
}
function dotClass(p, dir) {
  if (dir) return 'folder';
  const e = ext(p);
  if (['html', 'htm'].includes(e)) return 'html';
  if (['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'ico', 'avif'].includes(e)) return 'img';
  return ['css', 'js', 'php'].includes(e) ? e : '';
}

// ---- typing help --------------------------------------------------------------------------
// How much the editor does on its own. Beginners often learn best when it types nothing for them;
// the code is coloured in every preset. The choice is saved on the server, so it follows the
// learner to any computer. (The keys plain/helpers/full are what settings.json stores.)
const PRESETS = {
  plain:   { lineNumbers: true, indent: false, closeTags: false, closeBrackets: false, matching: false, suggest: 'off', emmet: false },
  helpers: { lineNumbers: true, indent: true, closeTags: true, closeBrackets: true, matching: true, suggest: 'off', emmet: false },
  full:    { lineNumbers: true, indent: true, closeTags: true, closeBrackets: true, matching: true, suggest: 'typing', emmet: true },
};
const mac = /Mac|iPhone|iPad/.test(navigator.platform);
const PRESET_NAMES = { plain: 'Beginner', helpers: 'Intermediate', full: 'Pro', custom: 'Custom' };
const PRESET_NOTES = {
  plain: 'The editor types only what you type, and shows no pop-ups. Good for learning the tags by heart.',
  helpers: 'Indenting, and closing tags and brackets for you.',
  full: 'Everything: also suggestions while you type, and Emmet.',
  custom: 'Your own mix of the switches below.',
};
function helpersFrom(saved) {
  const preset = saved && PRESET_NAMES[saved.preset] ? saved.preset : 'plain';
  const h = { preset, ...(PRESETS[preset] || PRESETS.plain) };
  if (preset === 'custom') for (const k of Object.keys(PRESETS.full)) if (saved[k] !== undefined) h[k] = saved[k];
  return h;
}
let helpers = helpersFrom(CONFIG.settings && CONFIG.settings.helpers);

// ---- editor -------------------------------------------------------------------------------
// Monaco, the editor inside VS Code, in GitHub's light or dark colours (built into the bundle by
// tools/build-monaco.sh), with its own keys and its own indenting (4 spaces, or what the file
// already uses). pagepotter adds only what it lacks: closing HTML tags as they're
// typed, HTML suggestions and Enter between tags in .php files, and the PHP words.
// Light or dark: like the computer (auto), or picked with the Theme button, which keeps the
// choice in a cookie so the server colours the page right from the start.
const dark = matchMedia('(prefers-color-scheme: dark)');
let theme = document.documentElement.dataset.theme || 'auto';
const isDark = () => theme === 'dark' || (theme === 'auto' && dark.matches);
const editor = monaco.editor.create($('editor'), {
  model: null, theme: isDark() ? 'github-dark' : 'github-light', automaticLayout: true, fixedOverflowWidgets: true,
  wordWrap: store.get('wrap', true) ? 'on' : 'off', minimap: { enabled: false },
});
function applyTheme() {
  if (theme === 'auto') delete document.documentElement.dataset.theme;
  else document.documentElement.dataset.theme = theme;
  monaco.editor.setTheme(isDark() ? 'github-dark' : 'github-light');
  $('themeBtn').textContent = 'Theme: ' + theme;
}
function nextTheme() {
  theme = { auto: 'light', light: 'dark', dark: 'auto' }[theme];
  document.cookie = 'pp_theme=' + (theme === 'auto' ? '; Max-Age=0' : theme + '; Max-Age=31536000')
    + '; Path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
  applyTheme();
}
dark.addEventListener('change', applyTheme);

function toggleWrap() {
  const on = editor.getOption(monaco.editor.EditorOption.wordWrap) !== 'on';
  editor.updateOptions({ wordWrap: on ? 'on' : 'off' });
  store.set('wrap', on);
}
const suggestOff = editor.createContextKey('ppSuggestOff', false);
editor.addCommand(monaco.KeyMod.CtrlCmd | monaco.KeyCode.Space, () => {}, 'ppSuggestOff');   // suggestions off: not even on Ctrl+Space
editor.addCommand(monaco.KeyMod.Alt | monaco.KeyCode.KeyZ, toggleWrap);

// Where the cursor is in a page: in PHP code (<?php ... ?>), in a <script> or <style>, in a
// comment, or in the HTML itself.
function textBefore(model, pos) {
  return model.getValueInRange(new monaco.Range(1, 1, pos.lineNumber, pos.column));
}
function inPhpCode(text) { return text.lastIndexOf('<?') > text.lastIndexOf('?>'); }
function inHtml(model, text) {
  const lang = model.getLanguageId(), low = text.toLowerCase();
  if (lang !== 'html' && lang !== 'php') return false;
  if (lang === 'php' && inPhpCode(text)) return false;
  return low.lastIndexOf('<script') <= low.lastIndexOf('</script') && low.lastIndexOf('<style') <= low.lastIndexOf('</style')
      && low.lastIndexOf('<!--') <= low.lastIndexOf('-->');
}

// Typing ">" at the end of an opening tag adds its closing tag after the cursor: <p>|</p>.
// Enter between the two then puts the closing tag two lines down, indented (Monaco does that).
const VOID_TAGS = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];
editor.onDidChangeModelContent((e) => {
  if (!helpers.closeTags || e.isUndoing || e.isRedoing || e.changes.length !== 1 || e.changes[0].text !== '>') return;
  const model = editor.getModel(), r = e.changes[0].range;
  const pos = new monaco.Position(r.startLineNumber, r.startColumn + 1);
  const before = textBefore(model, pos);
  const m = /<([a-zA-Z][\w:.-]*)(\s[^<>]*)?>$/.exec(before);
  if (!m || before.endsWith('/>') || VOID_TAGS.includes(m[1].toLowerCase()) || !inHtml(model, before.slice(0, m.index))) return;
  const closing = '</' + m[1] + '>';
  if (model.getLineContent(pos.lineNumber).slice(pos.column - 1).toLowerCase().startsWith(closing.toLowerCase())) return;
  queueMicrotask(() => {   // (not from inside the change itself)
    if (editor.getModel() !== model || !pos.equals(editor.getPosition())) return;
    const at = monaco.Selection.fromPositions(pos, pos);
    editor.executeEdits('close-tag', [{ range: at, text: closing }], [at]);
  });
});

// VS Code's indenting rules for HTML, which Monaco's own HTML lacks: a closing tag typed by hand
// (</tr>) moves back to line up with its opening tag.
const HTML_INDENT = {
  increaseIndentPattern: /<(?!\?|(?:area|base|br|col|frame|hr|html|img|input|keygen|link|menuitem|meta|param|source|track|wbr)\b|[^>]*\/>)([-_.A-Za-z0-9]+)(?=\s|>)\b[^>]*>(?!.*<\/\1>)|<!--(?!.*-->)|\{[^}"']*$/i,
  decreaseIndentPattern: /^\s*(<\/(?!html)[-_.A-Za-z0-9]+\b[^>]*>|-->|\})/i,
};
monaco.languages.setLanguageConfiguration('html', { indentationRules: HTML_INDENT });

// In .php files: the same, Enter between <p> and </p> works as in .html files, and the HTML
// parts get HTML's suggestions. (Monaco's PHP knows only the PHP.)
const OPEN_TAG = '<(?!(?:' + VOID_TAGS.join('|') + ')\\b)[a-zA-Z][\\w:.-]*(?:\\s[^<>]*)?(?<!/)>\\s*$';
monaco.languages.setLanguageConfiguration('php', { indentationRules: HTML_INDENT, onEnterRules: [
  { beforeText: new RegExp(OPEN_TAG, 'i'), afterText: /^<\/[a-zA-Z][\w:.-]*\s*>/i, action: { indentAction: monaco.languages.IndentAction.IndentOutdent } },
  { beforeText: new RegExp(OPEN_TAG, 'i'), action: { indentAction: monaco.languages.IndentAction.Indent } },
] });
monacoHtml.registerHTMLLanguageService('php', { suggest: {}, data: { useDefaultDataProvider: true } },
                                       { completionItems: true, hovers: true });

// The PHP functions and words beginners use most, offered inside <?php ... ?>. (Variables already
// in the file come from Monaco's own word suggestions.)
const PHP_WORDS = (
  'echo print if else elseif endif foreach endforeach as for while do switch case break continue default ' +
  'function return isset unset empty array list true false null include include_once require require_once ' +
  'new class public private protected static const global try catch finally throw match fn and or ' +
  'strlen str_replace str_contains str_starts_with str_ends_with strtoupper strtolower ucfirst ucwords ' +
  'trim ltrim rtrim substr strpos explode implode sprintf printf number_format nl2br htmlspecialchars ' +
  'strip_tags str_repeat str_pad strrev wordwrap count in_array array_push array_pop array_shift array_unshift ' +
  'array_merge array_keys array_values array_key_exists array_search array_slice array_map array_filter ' +
  'array_sum array_reverse array_unique range sort rsort asort arsort ksort krsort shuffle ' +
  'is_numeric is_string is_array is_int intval floatval strval round floor ceil abs min max rand random_int ' +
  'pow sqrt date time mktime strtotime var_dump print_r var_export json_encode json_decode ' +
  'file_exists file_get_contents file_put_contents fopen fclose fgets fwrite file unlink mkdir is_file is_dir ' +
  'scandir basename dirname header setcookie session_start session_destroy filter_var password_hash ' +
  'password_verify md5 uniqid mysqli_connect mysqli_query mysqli_fetch_assoc mysqli_close ' +
  '$_GET $_POST $_REQUEST $_SERVER $_SESSION $_COOKIE $_FILES').split(' ');
monaco.languages.registerCompletionItemProvider('php', {
  provideCompletionItems(model, pos) {
    if (!inPhpCode(textBefore(model, pos))) return { suggestions: [] };
    const w = model.getWordUntilPosition(pos);
    const range = new monaco.Range(pos.lineNumber, w.startColumn, pos.lineNumber, w.endColumn);
    const kind = monaco.languages.CompletionItemKind;
    return { suggestions: PHP_WORDS.map((word) => ({ label: word, insertText: word, range,
      kind: word.startsWith('$') ? kind.Variable : /_|^[a-z]+[a-z]$/.test(word) && word.length > 6 ? kind.Function : kind.Keyword })) };
  },
});

// Emmet's HTML abbreviations only where HTML goes: not in <?php ... ?>, <script> or <style>.
const htmlOnly = { ...monaco, languages: { ...monaco.languages,
  registerCompletionItemProvider: (lang, p) => monaco.languages.registerCompletionItemProvider(lang, { ...p,
    provideCompletionItems: (model, pos, ...rest) => inHtml(model, textBefore(model, pos)) ? p.provideCompletionItems(model, pos, ...rest) : undefined }) } };
let emmetOff = null;
function applyHelpers() {
  const h = helpers, close = h.closeBrackets ? 'languageDefined' : 'never';
  const quiet = h.preset === 'plain';   // Beginner: no pop-ups over the code, nothing that looks like VS Code
  editor.updateOptions({
    hover: { enabled: !quiet },                 // what a tag or property means, when the mouse rests on it
    parameterHints: { enabled: !quiet },        // a function's arguments, while typing a call
    lineNumbers: h.lineNumbers ? 'on' : 'off',
    autoIndent: h.indent ? 'full' : 'none',
    autoClosingBrackets: close, autoClosingQuotes: close, autoSurround: close,
    matchBrackets: h.matching ? 'always' : 'never',
    occurrencesHighlight: h.matching ? 'singleFile' : 'off', selectionHighlight: h.matching,   // other copies of the selected word
    quickSuggestions: h.suggest === 'typing', suggestOnTriggerCharacters: h.suggest === 'typing',
    wordBasedSuggestions: h.suggest === 'off' ? 'off' : 'matchingDocuments',
  });
  suggestOff.set(h.suggest === 'off');
  if (h.suggest === 'off') editor.trigger('pagepotter', 'hideSuggestWidget', null);
  if (h.emmet && !emmetOff) {
    // 'standard': Emmet's other way of finding abbreviations reads Monaco internals that 0.58 changed
    const opts = { tokenizer: 'standard' };
    const offHtml = emmetMonaco.emmetHTML(htmlOnly, ['html', 'php'], opts), offCss = emmetMonaco.emmetCSS(monaco, ['css'], opts);
    emmetOff = () => { offHtml(); offCss(); };
  } else if (!h.emmet && emmetOff) { emmetOff(); emmetOff = null; }
  $('helpBtn').textContent = 'Typing help: ' + PRESET_NAMES[h.preset];
  for (const b of document.querySelectorAll('#presets button')) b.setAttribute('aria-pressed', String(b.dataset.preset === h.preset));
  $('presetNote').textContent = PRESET_NOTES[h.preset];
  for (const el of document.querySelectorAll('#helpPanel [data-h]')) {
    if (el.type === 'checkbox') el.checked = !!h[el.dataset.h]; else el.value = h[el.dataset.h];
  }
  const tips = [];
  if (h.emmet) tips.push('Emmet: type <code>!</code> or <code>ul>li*3</code>, then <kbd>Tab</kbd> picks it from the list');
  if (h.suggest === 'typing') tips.push('Suggestions: <kbd>Enter</kbd> picks, <kbd>Esc</kbd> closes, <kbd>Ctrl+Space</kbd> opens');
  if (h.suggest === 'key') tips.push('Suggestions: <kbd>Ctrl+Space</kbd> opens, <kbd>Enter</kbd> picks');
  tips.push('<kbd>Ctrl+S</kbd> saves, <kbd>Ctrl+F</kbd> searches' + (quiet ? '' : ', <kbd>F1</kbd> lists all commands'));
  $('sideHint').innerHTML = tips.join('<br>');
}
let helpersTimer = 0;
function setHelpers(h) {
  helpers = h;
  applyHelpers();
  clearTimeout(helpersTimer);
  helpersTimer = setTimeout(() => {
    api('settings', { helpers }).catch((e) => setStatus('Typing help not saved: ' + e.message, 'err'));
  }, 400);
}

let cur = null;          // { path, hash, cleanVersion }
let saving = false;
const lintMark = editor.createDecorationsCollection();

const isDirty = () => !!cur && editor.getModel().getAlternativeVersionId() !== cur.cleanVersion;
function updateDirty() {
  const d = isDirty();
  $('dirty').hidden = !d;
  $('saveBtn').disabled = !cur;
  $('historyBtn').disabled = !cur;
  document.title = (d ? '● ' : '') + (cur ? cur.path.split('/').pop() + ' · ' : '') + 'pagepotter';
}
editor.onDidChangeModelContent(updateDirty);

function goToLine(line) {
  const model = editor.getModel();
  if (!model) return;
  const l = Math.max(1, Math.min(model.getLineCount(), line));
  editor.setPosition({ lineNumber: l, column: 1 });
  editor.revealLineInCenter(l);
  editor.focus();
}
function clearLint() {
  lintMark.clear();
  $('lintBar').hidden = true;
}
function showLint(lint) {
  clearLint();
  if (!lint) return;
  const line = Math.max(1, Math.min(editor.getModel().getLineCount(), lint.line));
  lintMark.set([{ range: new monaco.Range(line, 1, line, 1), options: { isWholeLine: true, className: 'pp-lint-line' } }]);
  const bar = $('lintBar');
  bar.textContent = (lint.html ? 'HTML problem on line ' : 'PHP error on line ') + lint.line + ': ' + lint.message
    + '  (click to jump there)';
  const hint = hintFor(lint.message);
  if (hint) { const h = document.createElement('span'); h.className = 'hint'; h.textContent = 'Hint: ' + hint; bar.append(h); }
  bar.onclick = () => goToLine(line);
  bar.hidden = false;
}

// ---- HTML check -----------------------------------------------------------------------------
// After saving an .html file: a tag that's never closed, a closing tag with nothing to close,
// or a picture without alt text. Browsers show the page anyway, often not as meant. Tags HTML
// lets you leave open (<p>, <li>, <td>, ...) don't count, and neither does what's inside
// <script>, <style> and comments.
const VOID_ELEMENTS = new Set(['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr']);
const MAY_STAY_OPEN = new Set(['p', 'li', 'dt', 'dd', 'option', 'optgroup', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th',
  'rt', 'rp', 'colgroup', 'caption', 'html', 'head', 'body']);
const CLOSES_P = new Set(['address', 'article', 'aside', 'blockquote', 'details', 'div', 'dl', 'fieldset', 'figcaption', 'figure',
  'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'main', 'menu', 'nav', 'ol', 'p', 'pre', 'section',
  'table', 'ul']);
const ENDS_SIBLING = { li: ['li'], dt: ['dt', 'dd'], dd: ['dt', 'dd'], option: ['option'], tr: ['tr', 'td', 'th'],
  td: ['td', 'th'], th: ['td', 'th'], tbody: ['thead', 'tbody', 'tr', 'td', 'th'], tfoot: ['thead', 'tbody', 'tr', 'td', 'th'] };
function checkHtml(text) {
  const lineAt = (i) => text.slice(0, i).split('\n').length;
  const stack = [];
  let alt = null;
  const re = /<!--[\s\S]*?(?:-->|$)|<(script|style|textarea|title)\b[^>]*>[\s\S]*?(?:<\/\1\s*>|$)|<(\/?)([a-zA-Z][\w:-]*)((?:[^>"']|"[^"]*"|'[^']*')*)>/gi;
  for (let m; (m = re.exec(text));) {
    if (m[0].startsWith('<!--')) continue;
    if (m[1]) {   // a whole <script>...</script>: check that it closes, skip what's inside
      if (!new RegExp('</' + m[1] + '\\s*>$', 'i').test(m[0])) return { html: true, line: lineAt(m.index), message: '<' + m[1].toLowerCase() + '> is never closed.' };
      continue;
    }
    const closing = m[2] === '/', name = m[3].toLowerCase(), line = lineAt(m.index);
    if (VOID_ELEMENTS.has(name)) {
      if (name === 'img' && !closing && !alt && !/\salt\s*=/i.test(m[4])) alt = line;
      continue;
    }
    if (!closing) {
      if (/\/\s*$/.test(m[4])) continue;   // <svg ... /> and the like
      const ends = ENDS_SIBLING[name] || [];
      while (stack.length && (ends.includes(stack[stack.length - 1].name) || (stack[stack.length - 1].name === 'p' && CLOSES_P.has(name)))) stack.pop();
      stack.push({ name, line });
      continue;
    }
    let i = stack.length - 1;
    while (i >= 0 && stack[i].name !== name) i--;
    if (i < 0) return { html: true, line, message: '</' + name + '> has no <' + name + '> before it to close.' };
    const open = stack.slice(i + 1).filter((t) => !MAY_STAY_OPEN.has(t.name));
    if (open.length) {
      const t = open[open.length - 1];
      return { html: true, line: t.line, message: '<' + t.name + '> is never closed: </' + name + '> on line ' + line + ' comes first.' };
    }
    stack.length = i;
  }
  const open = stack.filter((t) => !MAY_STAY_OPEN.has(t.name));
  if (open.length) {
    const t = open[open.length - 1];
    return { html: true, line: t.line, message: '<' + t.name + '> is never closed (there is no </' + t.name + '> after it).' };
  }
  if (alt) return { html: true, line: alt, message: 'This <img> has no alt text. Add alt="..." with a few words about the picture, for people who can\'t see it.' };
  return null;
}

// ---- plain-English hints for the PHP errors beginners meet most -------------------------
const HINTS = [
  [/unexpected end of file/i, 'PHP got to the end of the file while something was still open: a { without its }, a quote that never closes, or a missing ; near the end.'],
  [/Unclosed '[{([]'/, 'A bracket that opens here never closes. Count the { ( [ and their } ) ].'],
  [/Unmatched '[})\]]'/, 'A closing bracket has no opening one before it.'],
  [/syntax error, unexpected/i, 'PHP found something it didn\'t expect here. Most often the line before is missing a ; at its end, or a quote or bracket isn\'t closed.'],
  [/Undefined variable \$(\w+)/, (m) => '$' + m[1] + ' is used before it has a value. Check the spelling (PHP cares about upper and lower case), or give it a value first.'],
  [/Undefined (array key|index)/, 'The array has no item with that name. For $_GET and $_POST it means the form or link didn\'t send it (when the page first opens, nothing has been sent yet): check with isset() first.'],
  [/Call to undefined function ([\w\\]+)\(\)/, (m) => 'PHP doesn\'t know a function called ' + m[1] + '(). Check the spelling, or define it before calling it.'],
  [/Call to a member function (\w+)\(\) on (null|bool|false)/, (m) => 'What comes before ->' + m[1] + '() is ' + m[2] + ', not an object: whatever should have made it failed (a database connection or query, for example).'],
  [/Class "?([\w\\]+)"? not found/, (m) => 'PHP doesn\'t know the class ' + m[1] + '. Check the spelling, or include the file that defines it.'],
  [/Undefined constant "?(\w+)"?/, (m) => m[1] + ' has no $ and no quotes, so PHP takes it for a constant. Text needs quotes; a variable needs a $.'],
  [/[Ff]ailed to open stream: No such file or directory/, 'The file isn\'t where the code looks for it. Paths count from the page that was opened; __DIR__ . \'/file.php\' always works.'],
  [/^open\(\) .*Permission denied/, 'The web server may not read this file. Files copied in some other way than the editor (SFTP, say) can have the wrong permissions: chmod 644 for files, 755 for folders.'],
  [/Permission denied/, 'The site\'s code may read the site\'s files, but it can only save files in the private/ folder: for example __DIR__ . \'/private/messages.txt\' in PHP. The folder shows in the file list once something is in it.'],
  [/readonly database|unable to open database file/, 'The site\'s code can only write in private/, so keep the database there: for example __DIR__ . \'/private/site.db\' in PHP.'],
  [/headers already sent/, 'header(), setcookie() and session_start() must come before anything is sent to the page, even a space or an empty line before <?php.'],
  [/Allowed memory size of \d+ bytes exhausted/, 'The script used too much memory, usually a loop that never stops or a huge array.'],
  [/Maximum execution time of \d+ seconds? exceeded/, 'The script ran too long, usually a loop that never stops.'],
  [/Array to string conversion/, 'An array was used where text is expected (echo $list, say). Show it with print_r($list), or join it with implode(\', \', $list).'],
  [/Division by zero/, 'A number was divided by 0.'],
  [/^mail\(\) on /, 'This server doesn\'t send email, so mail() sends nothing (it returns false). For a contact form, save the messages in private/ instead, e.g. file_put_contents(__DIR__ . \'/private/messages.txt\', $message . "\\n", FILE_APPEND), and read them here in the editor.'],
  [/open_basedir restriction in effect/, 'The site\'s PHP can only open files inside the site\'s folder.'],
];
// What the browser says about the preview's pages (Chrome's words first, then Firefox's).
const JS_HINTS = [
  [/is not valid JSON|JSON\.parse/, 'The answer wasn\'t JSON. Usually the address is wrong (a 404 page came back) or PHP printed an error: open the address in a new tab to see what it sends.'],
  [/([\w$][\w$.]*) is not defined/, (m) => 'JavaScript doesn\'t know ' + m[1] + '. Check the spelling (capital letters count), and that the script that makes it is loaded before this one.'],
  [/Cannot (read|set) properties of (null|undefined)|is (null|undefined)$/, 'Something here is null or undefined. Often querySelector() or getElementById() found nothing: check the id or class, and that the script runs after the element is on the page (put the <script> at the end of <body>, or add defer).'],
  [/is not a function/, 'This is called like a function but isn\'t one. Check the spelling and the capital letters (getElementById, not getElementByID).'],
  [/Assignment to constant/, 'A const can\'t get a new value. Use let for a variable that changes.'],
  [/has already been declared|redeclaration of/, 'The same name is declared twice with let or const. Remove one, or give one of them another name.'],
  [/SyntaxError|Unexpected (token|end of input|identifier)|missing \) |expected expression/, 'JavaScript couldn\'t read the code here: look for a missing or extra bracket, quote or comma on this line or the one before.'],
  [/^Script error\.?$/, 'An error in a script from another site. Browsers hide the details of other sites\' scripts.'],
  [/Failed to fetch|NetworkError/, 'fetch() got no answer: check the address. Another site also has to allow requests from yours (CORS).'],
  [/^Couldn't load/, 'Check the file\'s name and folder. Capital letters matter on the server (Cat.jpg and cat.jpg are two different names), and a path without / at the start counts from the page\'s folder.'],
];
function hintFor(text, source) {
  for (const [re, hint] of source === 'js' || source === 'load' ? JS_HINTS : HINTS) {
    const m = re.exec(text);
    if (m) return typeof hint === 'function' ? hint(m) : hint;
  }
  return '';
}

async function openFile(path, { quiet = false } = {}) {
  if (cur && cur.path === path) {   // already open: just bring the preview back to it
    if (isPage(path) && !$('preview').hidden && previewPath !== path) previewGo(path);
    return;
  }
  if (isDirty() && !confirm('"' + cur.path + '" has changes that are not saved.\n\nOK = throw the changes away\nCancel = stay here')) return;
  let r;
  try { r = await api('read', null, { path }); }
  catch (e) { if (!quiet) setStatus(e.message, 'err'); return; }
  if (r.binary && isDb(r.path)) return openDb(r.path);
  if (r.binary) {
    previewGo(r.path); showPreview(true);
    if (r.width) setStatus(r.path.split('/').pop() + ': ' + r.width + ' × ' + r.height + ' pixels, ' + niceSize(r.size), 'ok');
    else setStatus(r.path + ' is not a text file, so it is shown in the preview', 'warn');
    return;
  }
  closePops();
  closeDb();
  closeBackup();
  clearLint();
  cur = { path: r.path, hash: r.hash };
  const old = editor.getModel();
  editor.setModel(monaco.editor.createModel(r.content, languageFor(r.path)));
  if (old) old.dispose();
  cur.cleanVersion = editor.getModel().getAlternativeVersionId();
  $('empty').hidden = true;
  $('filePath').textContent = '/' + r.path; $('filePath').classList.add('open');
  store.set('last', r.path);
  store.set('recent', [r.path, ...store.get('recent', []).filter((p) => p !== r.path)].slice(0, 10));
  cwd = parentOf(r.path);
  renderTree(); updateDirty();
  if (isPage(r.path) && !$('preview').hidden) previewGo(r.path);
  else if (isPage(r.path)) previewPath = r.path;
  editor.focus();
}

function closeFile() {
  cur = null; clearLint(); closePops();
  const old = editor.getModel();
  editor.setModel(null);
  if (old) old.dispose();
  $('empty').hidden = false;
  $('filePath').textContent = 'no file open'; $('filePath').classList.remove('open');
  updateDirty();
}

async function save(force = false) {
  if (!cur || saving) return;
  const version = editor.getModel().getAlternativeVersionId();
  const content = editor.getModel().getValue();
  const file = cur;
  saving = true; setStatus('Saving…', '', true);
  let r, conflict = false;
  try {
    r = await api('save', { path: file.path, content, base: file.hash, force });
  } catch (e) {
    if (e.status === 409 && !force) conflict = true;
    else setStatus('Not saved: ' + e.message, 'err');
  } finally { saving = false; }
  if (conflict) {
    setStatus('');
    if (confirm('"' + file.path + '" was changed somewhere else (another program or another tab) after you opened it.\n\nOK = overwrite it with what you have here\nCancel = don\'t save now')) return save(true);
    setStatus('Not saved. Copy your changes somewhere, then reopen the file to see the other version.', 'warn', true);
    return;
  }
  if (!r || cur !== file) return;
  file.hash = r.hash; file.cleanVersion = version;
  const lint = r.lint || (['html', 'htm'].includes(ext(file.path)) ? checkHtml(content) : null);
  updateDirty(); showLint(lint);
  if (lint) setStatus(lint.html ? 'Saved, but the HTML has a problem (see below)' : 'Saved, but the PHP has an error (see below)', 'warn', true);
  else setStatus('Saved ' + timeNow(), 'ok');
  refreshPreviewAfterSave(file.path);
}

// ---- file tree ----------------------------------------------------------------------------
// A click opens a file or a folder; Ctrl+click (Cmd on a Mac) and Shift+click select several.
// Drag rows onto a folder to move them (hold Ctrl, or Option on a Mac, to copy instead), or use
// the right-click menu. While the list has the focus, Ctrl+C / Ctrl+X / Ctrl+V, Delete and F2
// work too, and files pasted from the computer (a screenshot, say) are uploaded.
let treeData = [];
let cwd = '';
const open = new Set(store.get('open', []));
let selected = new Set();   // paths selected in the list
let anchor = null;          // where a Shift+click range starts
let clip = null;            // { cut, paths } after Copy or Cut
let shown = [];             // the paths in the order the list shows them
const DRAG_TYPE = 'application/x-pagepotter-paths';
const parentOf = (p) => p.includes('/') ? p.slice(0, p.lastIndexOf('/')) : '';
const joinPath = (dir, name) => dir ? dir + '/' + name : name;
const inside = (p, dir) => p === dir || p.startsWith(dir + '/');
const isPrivate = (p) => !!CONFIG.private && inside(p, 'private');
// private/ (where the site's code may write) stays out of the list while it's empty: until the
// code saves something there, it's only one more thing to wonder about. Making a folder called
// "private" shows it.
let showPrivate = false;
function itemAt(path) {
  let found = null;
  const walk = (items) => items.some((it) => (it.path === path && (found = it)) || (it.dir && walk(it.children)));
  walk(treeData);
  return found;
}
const exists = (path) => itemAt(path) !== null;
/** Leave out what is inside another one of the paths (moving a folder moves what's in it). */
const topmost = (paths) => paths.filter((p) => !paths.some((q) => q !== p && p.startsWith(q + '/')));

async function loadTree() {
  try { treeData = (await api('tree')).tree; }
  catch (e) { setStatus(e.message, 'err'); }
  for (const p of [...selected]) if (!exists(p)) selected.delete(p);
  renderTree();
}

function renderTree() {
  const box = $('tree');
  const scroll = box.scrollTop;
  box.textContent = '';
  shown = [];
  const addRows = (items, depth) => {
    for (const it of items) {
      if (it.path === 'private' && CONFIG.private && !it.children.length && !showPrivate) continue;   // see showPrivate
      const row = document.createElement('div');
      row.className = 'row';
      row.setAttribute('role', 'treeitem');
      row.dataset.path = it.path;
      if (it.dir) row.dataset.dir = '1';
      row.style.paddingLeft = (8 + depth * 14) + 'px';
      row.draggable = true;
      if ((cur && it.path === cur.path) || it.path === dbPath) row.classList.add('active');
      if (it.dir && it.path === cwd) row.classList.add('cwd');
      const twist = document.createElement('span'); twist.className = 'twist';
      twist.textContent = it.dir ? (open.has(it.path) ? '▾' : '▸') : '';
      const dot = document.createElement('span'); dot.className = 'dot ' + dotClass(it.name, it.dir);
      const name = document.createElement('span'); name.className = 'name'; name.textContent = it.name;
      name.title = '/' + it.path;
      if (it.dir && it.path === 'private' && CONFIG.private) {
        name.textContent = 'private 🔒';
        name.title = 'Visitors can\'t open this folder. It\'s where your site\'s code saves files, like a database or the messages from a form.';
      }
      const acts = document.createElement('span'); acts.className = 'acts';
      if (!it.dir) {
        const cp = document.createElement('button'); cp.textContent = '⧉'; cp.title = 'Copy its path, for a link or a src';
        cp.onclick = (e) => { e.stopPropagation(); copyText(linkTo(it.path), 'the path'); };
        acts.append(cp);
        if (isImage(it.path)) {
          const tag = document.createElement('button'); tag.textContent = '<img>'; tag.title = 'Copy an <img> tag for this picture';
          tag.onclick = (e) => { e.stopPropagation(); copyText('<img src="' + linkTo(it.path) + '" alt="">', 'an <img> tag'); };
          acts.append(tag);
        }
        name.title = '/' + it.path + ' (' + niceSize(it.size || 0) + ')';
      }
      const ren = document.createElement('button'); ren.textContent = '✎'; ren.title = 'Rename or move';
      ren.onclick = (e) => { e.stopPropagation(); renameItem(it); };
      const del = document.createElement('button'); del.textContent = '✕'; del.title = 'Delete';
      del.onclick = (e) => { e.stopPropagation(); deleteItems([it.path]); };
      acts.append(ren, del);
      row.append(twist, dot, name, acts);
      row.onclick = (e) => clickRow(e, it);
      row.oncontextmenu = (e) => { e.stopPropagation(); treeMenu(e, it); };
      row.ondragstart = (e) => dragStart(e, it);
      box.append(row);
      shown.push(it.path);
      if (it.dir && open.has(it.path)) addRows(it.children, depth + 1);
    }
  };
  const top = document.createElement('div');
  top.className = 'row' + (cwd === '' ? ' cwd' : '');
  top.dataset.path = ''; top.dataset.dir = '1';
  top.style.paddingLeft = '8px';
  top.innerHTML = '<span class="twist">▾</span><span class="dot folder"></span><span class="name">/ (website)</span>';
  top.onclick = () => { cwd = ''; select([], null); renderTree(); };
  top.oncontextmenu = (e) => { e.stopPropagation(); treeMenu(e, null); };
  box.append(top);
  addRows(treeData, 1);
  box.scrollTop = scroll;
  paintSelection();
  $('where').textContent = 'New files go in: /' + cwd;
}

function select(paths, from = anchor) {
  selected = new Set(paths);
  anchor = from;
  paintSelection();
}
function paintSelection() {
  for (const row of $('tree').querySelectorAll('.row')) {
    const p = row.dataset.path;
    row.classList.toggle('sel', selected.has(p));
    row.classList.toggle('cut', !!(clip && clip.cut && p && clip.paths.some((c) => inside(p, c))));
  }
}

function clickRow(e, it) {
  if (e.shiftKey && anchor !== null && shown.includes(anchor)) {   // a range, in the order shown
    const a = shown.indexOf(anchor), b = shown.indexOf(it.path);
    select(shown.slice(Math.min(a, b), Math.max(a, b) + 1));
    $('tree').focus({ preventScroll: true });
    return;
  }
  if (e.ctrlKey || e.metaKey) {
    const s = new Set(selected);
    if (s.has(it.path)) s.delete(it.path); else s.add(it.path);
    select([...s], it.path);
    $('tree').focus({ preventScroll: true });
    return;
  }
  select([it.path], it.path);
  if (it.dir) {
    if (open.has(it.path) && cwd === it.path) open.delete(it.path); else open.add(it.path);
    cwd = it.path; store.set('open', [...open]); renderTree();
    $('tree').focus({ preventScroll: true });
  } else openFile(it.path);
}

/** The folder something goes into when it's dropped or pasted on this row (a file: its folder). */
function folderOf(row) {
  if (!row) return '';
  return row.dataset.dir ? row.dataset.path : parentOf(row.dataset.path);
}

function dragStart(e, it) {
  if (!selected.has(it.path)) select([it.path], it.path);
  const paths = topmost([...selected]);
  e.dataTransfer.setData(DRAG_TYPE, JSON.stringify(paths));
  e.dataTransfer.setData('text/plain', paths.map(linkTo).join('\n'));   // dropped into the code: the path
  e.dataTransfer.effectAllowed = 'copyMove';
}

let dropShown = null;
function markDrop(dir) {
  if (dir === dropShown) return;
  dropShown = dir;
  for (const row of $('tree').querySelectorAll('.row')) row.classList.toggle('drop', dir !== null && !!row.dataset.dir && row.dataset.path === dir);
}

function moved(from, to) {   // something was renamed or moved: the open file, folders and preview follow
  const remap = (p) => p === from ? to : p.startsWith(from + '/') ? to + p.slice(from.length) : p;
  if (cur && cur.path !== remap(cur.path)) { cur.path = remap(cur.path); $('filePath').textContent = '/' + cur.path; store.set('last', cur.path); }
  if (dbPath && dbPath !== remap(dbPath)) { dbPath = remap(dbPath); $('filePath').textContent = '/' + dbPath; }
  for (const p of [...open]) { const q = remap(p); if (q !== p) { open.delete(p); open.add(q); } }
  store.set('open', [...open]);
  cwd = remap(cwd);
  if (previewPath) previewPath = remap(previewPath);
  selected = new Set([...selected].map(remap));
  updateDirty();
}

async function newItem(type, dir = cwd) {
  const what = type === 'dir' ? 'folder' : 'file';
  const name = prompt('Name of the new ' + what + ' in /' + dir + (type === 'dir' ? '' : '\n(for example: about.html, style.css, test.php)'), '');
  if (!name || !name.trim()) return;
  if (type === 'dir' && joinPath(dir, name.trim()) === 'private' && CONFIG.private && exists('private')) {
    showPrivate = true;   // it was there all along, only hidden while empty
    open.add('private'); cwd = 'private'; store.set('open', [...open]);
    renderTree();
    setStatus('private/ is ready: visitors can\'t open it, and your site\'s code can save files in it', 'ok');
    return;
  }
  try {
    const r = await api('create', { path: joinPath(dir, name.trim()), type });
    if (dir) open.add(dir);
    if (type === 'dir') { open.add(r.path); cwd = r.path; }
    store.set('open', [...open]);
    await loadTree();
    if (type !== 'dir') await openFile(r.path);
    setStatus('Created /' + r.path, 'ok');
  } catch (e) { setStatus(e.message, 'err'); }
}

async function renameItem(it) {
  const to = prompt('New name for /' + it.path + '\n(you can also move it: type a path like images/' + it.name + ')', it.path);
  if (!to || to.trim() === it.path) return;
  if (cur && inside(cur.path, it.path) && isDirty()) { alert('Save the open file first.'); return; }
  try {
    const r = await api('rename', { from: it.path, to: to.trim() });
    moved(it.path, r.path);
    await loadTree();
    setStatus('Renamed to /' + r.path, 'ok');
  } catch (e) { setStatus(e.message, 'err'); }
}

function setClip(paths, cut) {
  clip = { cut, paths: topmost(paths) };
  paintSelection();
  const what = clip.paths.length === 1 ? '/' + clip.paths[0] : clip.paths.length + ' items';
  setStatus((cut ? 'Cut ' : 'Copied ') + what + ': paste into a folder with Ctrl+V or the right-click menu', 'ok');
}

async function paste(dir) {
  if (!clip) return;
  const { cut, paths } = clip;
  if (cut) clip = null;   // what was cut moves once; a copy can be pasted again
  await pasteInto(dir, paths, cut);
}

/** Copy or move paths into a folder. A copy whose name is taken gets " copy" added; a move
 *  never replaces anything. */
async function pasteInto(dir, paths, move) {
  paths = topmost(paths);
  if (move && cur && isDirty() && paths.some((p) => inside(cur.path, p))) { alert('Save the open file first.'); return; }
  const done = [], problems = [];
  for (const p of paths) {
    try {
      if (!move) { done.push((await api('copy', { from: p, dir })).path); continue; }
      if (parentOf(p) === dir) continue;
      if (inside(dir, p)) throw new Error('/' + p + ' can\'t go inside itself');
      const r = await api('rename', { from: p, to: joinPath(dir, p.split('/').pop()) });
      moved(p, r.path);
      done.push(r.path);
    } catch (e) { problems.push(e.message); }
  }
  if (dir) { open.add(dir); store.set('open', [...open]); }
  await loadTree();
  if (done.length) select(done, done[0]);
  if (problems.length) setStatus(problems.join('; '), 'err');
  else if (done.length) setStatus((move ? 'Moved ' : 'Copied ') + (done.length === 1 ? 'to /' + done[0] : done.length + ' items to /' + dir), 'ok');
}

async function duplicate(paths) {
  for (const p of topmost(paths)) await pasteInto(parentOf(p), [p], false);
}

async function deleteItems(paths) {
  paths = topmost(paths);
  const items = paths.map(itemAt).filter(Boolean);
  if (!items.length) return;
  const count = (list) => list.reduce((n, x) => n + 1 + (x.dir ? count(x.children) : 0), 0);
  const what = items.length > 1 ? items.length + ' items (' + count(items) + ' with what is in the folders)'
    : items[0].dir ? 'the folder /' + items[0].path + ' and everything in it (' + count(items[0].children) + ' items)'
    : '/' + items[0].path;
  if (!confirm('Delete ' + what + '?\n\nThe history of text files is kept: to get one back, make a new file with the same name and open History.')) return;
  let gone = 0;
  for (const it of items) {
    try { await api('delete', { path: it.path }); gone++; }
    catch (e) { setStatus(e.message, 'err'); continue; }
    if (cur && inside(cur.path, it.path)) closeFile();
    if (dbPath && inside(dbPath, it.path)) { closeDb(); closeFile(); }
    if (inside(cwd, it.path)) cwd = parentOf(it.path);
  }
  selected.clear();
  await loadTree();
  if (gone) setStatus('Deleted ' + (items.length === 1 ? '/' + items[0].path : gone + ' items'), 'ok');
}

function stampName(name) {   // a screenshot pasted as "image.png" gets a name of its own
  const d = new Date(), two = (n) => String(n).padStart(2, '0');
  const stamp = d.getFullYear() + two(d.getMonth() + 1) + two(d.getDate()) + '-' + two(d.getHours()) + two(d.getMinutes()) + two(d.getSeconds());
  return 'pasted-' + stamp + '.' + ext(name);
}

async function uploadFiles(fileList, dir = cwd, pasted = false) {
  const files = [...fileList].map((f) => pasted && /^image\.(png|jpe?g|gif|webp)$/i.test(f.name)
    ? new File([f], stampName(f.name), { type: f.type }) : f);
  if (!files.length) return;
  const clash = files.filter((f) => exists(joinPath(dir, f.name))).map((f) => f.name);
  let overwrite = false;
  if (clash.length) {
    overwrite = confirm('These already exist in /' + dir + ':\n' + clash.join('\n') + '\n\nOK = replace them\nCancel = skip them');
  }
  const big = files.find((f) => f.size > 50 * 1024 * 1024);
  if (big) { setStatus(big.name + ' is over 50 MB, too big', 'err'); return; }
  const fd = new FormData();
  fd.append('dir', dir);
  fd.append('overwrite', overwrite ? '1' : '0');
  files.forEach((f) => { if (overwrite || !clash.includes(f.name)) fd.append('files[]', f, f.name); });
  if (!fd.has('files[]')) return;
  setStatus('Uploading…', '', true);
  try {
    const r = await api('upload', fd);
    if (dir) { open.add(dir); store.set('open', [...open]); }
    await loadTree();
    select(r.uploaded, r.uploaded[0] || null);
    if (r.errors.length) setStatus('Uploaded ' + r.uploaded.length + '. Problems: ' + r.errors.join('; '), 'err');
    else setStatus('Uploaded ' + r.uploaded.length + ' file(s) to /' + dir, 'ok');
  } catch (e) { setStatus('Upload failed: ' + e.message, 'err'); }
}

function downloadUrl(url) {
  const a = document.createElement('a');
  a.href = url; a.download = '';
  document.body.append(a); a.click(); a.remove();
}

/** The right-click menu: for a row (it), or for the whole site (it = null). */
function treeMenu(e, it) {
  e.preventDefault();
  $('tree').focus({ preventScroll: true });
  if (it && !selected.has(it.path)) select([it.path], it.path);
  if (!it) select([], null);
  const paths = it ? topmost([...selected]) : [];
  const one = paths.length === 1 ? itemAt(paths[0]) : null;
  const dir = !it ? '' : one && one.dir ? one.path : parentOf(it.path);
  const items = [];
  if (!it || (one && one.dir)) {
    items.push({ label: 'New file', act: () => newItem('file', dir) },
               { label: 'New folder', act: () => newItem('dir', dir) },
               { label: 'Upload here…', act: () => { cwd = dir; renderTree(); $('uploadInput').click(); } }, '-');
  }
  if (paths.length) {
    items.push({ label: 'Cut', key: mac ? '⌘X' : 'Ctrl+X', act: () => setClip(paths, true) },
               { label: 'Copy', key: mac ? '⌘C' : 'Ctrl+C', act: () => setClip(paths, false) });
  }
  if (clip) {
    const n = clip.paths.length;
    items.push({ label: 'Paste' + (n > 1 ? ' ' + n + ' items' : '') + (dir ? ' into /' + dir : ''), key: mac ? '⌘V' : 'Ctrl+V', act: () => paste(dir) });
  }
  if (paths.length) items.push({ label: 'Duplicate', act: () => duplicate(paths) });
  if (one) items.push('-', { label: 'Rename or move…', key: 'F2', act: () => renameItem(one) });
  if (one && !one.dir) {
    items.push({ label: 'Copy path', act: () => copyText(linkTo(one.path), 'the path') });
    if (isImage(one.path)) items.push({ label: 'Copy <img> tag', act: () => copyText('<img src="' + linkTo(one.path) + '" alt="">', 'an <img> tag') });
    if (!isPrivate(one.path)) items.push({ label: 'Open on the site ↗', act: () => window.open(siteUrl(one.path), '_blank', 'noopener') });
    items.push({ label: 'Download', act: () => downloadUrl('?download=file&path=' + encodeURIComponent(one.path)) });
  }
  if (!it || (one && one.dir)) items.push({ label: 'Download as .zip', act: () => downloadUrl('?download=zip&path=' + encodeURIComponent(dir)) });
  if (paths.length) items.push('-', { label: paths.length > 1 ? 'Delete ' + paths.length + ' items' : 'Delete', key: mac ? '⌘⌫' : 'Delete', act: () => deleteItems(paths) });
  showMenu(e.clientX, e.clientY, items);
}

function showMenu(x, y, items) {
  closePops();
  const m = $('menu');
  m.textContent = '';
  let sep = false;
  for (const item of items) {
    if (item === '-') { sep = m.children.length > 0; continue; }
    if (sep) { const hr = document.createElement('div'); hr.className = 'menu-sep'; m.append(hr); sep = false; }
    const b = document.createElement('button');
    b.className = 'menu-item'; b.setAttribute('role', 'menuitem');
    const label = document.createElement('span'); label.textContent = item.label;
    b.append(label);
    if (item.key) { const k = document.createElement('kbd'); k.textContent = item.key; b.append(k); }
    b.onclick = () => { closePops(); item.act(); };
    m.append(b);
  }
  m.hidden = false;
  const r = m.getBoundingClientRect();
  m.style.left = Math.max(4, Math.min(x, innerWidth - r.width - 4)) + 'px';
  m.style.top = Math.max(4, Math.min(y, innerHeight - r.height - 4)) + 'px';
  m.querySelector('button').focus();
}

// ---- small helpers ------------------------------------------------------------------------
const isImage = (p) => ['png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg', 'ico', 'bmp'].includes(ext(p));
const niceSize = (n) => n < 1024 ? n + ' bytes' : n < 1048576 ? (n / 1024).toFixed(1) + ' KB' : (n / 1048576).toFixed(1) + ' MB';
function niceTime(ms) {
  const d = new Date(ms), now = new Date();
  const day = (x) => new Date(x.getFullYear(), x.getMonth(), x.getDate()).getTime();
  const ago = Math.round((day(now) - day(d)) / 86400000);
  if (ago === 0) return 'Today ' + d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
  const t = d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  if (ago === 1) return 'Yesterday ' + t;
  return d.toLocaleDateString([], { weekday: 'short', day: 'numeric', month: 'short' }) + ' ' + t;
}
// How the open file points at another one: images/cat.png from index.html, ../images/cat.png
// from a page inside a folder. With no file open: /images/cat.png, which works from any page.
function linkTo(target) {
  if (!cur) return '/' + target;
  const from = cur.path.split('/').slice(0, -1), to = target.split('/');
  let i = 0;
  while (i < from.length && i < to.length - 1 && from[i] === to[i]) i++;
  return '../'.repeat(from.length - i) + to.slice(i).join('/');
}
async function copyText(text, what) {
  try { await navigator.clipboard.writeText(text); setStatus('Copied ' + what + ': ' + text, 'ok'); }
  catch { prompt('Copy ' + what + ' with Ctrl+C:', text); }
}

// ---- pop-up panels ------------------------------------------------------------------------
function closePops() {
  for (const p of document.querySelectorAll('.pop')) p.hidden = true;
  for (const b of [$('helpBtn'), $('historyBtn'), $('backupBtn'), $('healthBtn')]) b.setAttribute('aria-expanded', 'false');
}
function togglePop(pop, btn) {
  const opening = pop.hidden;
  closePops();
  if (opening) { pop.hidden = false; btn.setAttribute('aria-expanded', 'true'); }
  return opening;
}
function placeBelow(pop, btn) {   // or above it, when there's no room below
  const r = btn.getBoundingClientRect();
  const below = r.bottom + 6, room = innerHeight - below - 8;
  pop.style.top = (pop.offsetHeight > room && r.top > room ? Math.max(8, r.top - 6 - pop.offsetHeight) : below) + 'px';
  pop.style.left = Math.max(8, Math.min(innerWidth - pop.offsetWidth - 8, r.right - pop.offsetWidth)) + 'px';
}
document.addEventListener('mousedown', (e) => { if (!e.target.closest('.pop, #helpBtn, #historyBtn, #backupBtn, #healthBtn')) closePops(); });
document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closePops(); });

// ---- go to file (Ctrl+P) ------------------------------------------------------------------
// Type a few letters of a file's name, Enter opens it. The last opened files come first.
let qoItems = [], qoIndex = 0;
function allFiles() {
  const out = [];
  const walk = (items) => { for (const it of items) { if (it.dir) walk(it.children); else out.push(it.path); } };
  walk(treeData);
  return out;
}
function fuzzy(path, q) {   // every typed letter in order; letters in the file name and back to back count more
  const p = path.toLowerCase(), base = p.lastIndexOf('/') + 1;
  let score = 0, at = 0, run = 0;
  for (const ch of q) {
    const i = p.indexOf(ch, at);
    if (i < 0) return -1;
    run = i === at ? run + 1 : 0;
    score += 1 + run * 2 + (i >= base ? 2 : 0);
    at = i + 1;
  }
  return score - p.length / 100;
}
function quickOpen() {
  closePops();
  $('quickOpen').hidden = false;
  $('qoInput').value = '';
  renderQuickOpen();
  $('qoInput').focus();
}
function renderQuickOpen() {
  const q = $('qoInput').value.toLowerCase().replace(/\s+/g, '');
  const files = allFiles(), recent = store.get('recent', []).filter((p) => files.includes(p));
  qoItems = (q ? files.map((p) => [p, fuzzy(p, q)]).filter(([, s]) => s >= 0).sort((a, b) => b[1] - a[1]).map(([p]) => p)
               : [...recent, ...files.filter((p) => !recent.includes(p))]).slice(0, 50);
  qoIndex = 0;
  const list = $('qoList');
  list.textContent = qoItems.length ? '' : 'No file matches';
  qoItems.forEach((p, i) => {
    const b = document.createElement('button');
    b.className = 'qo-item' + (i === 0 ? ' on' : '');
    const name = document.createElement('span'); name.textContent = p.split('/').pop();
    const where = document.createElement('span'); where.className = 'muted'; where.textContent = '/' + parentOf(p);
    b.append(name, where);
    b.onmousedown = (e) => e.preventDefault();   // the typing stays in the box
    b.onclick = () => pickQuickOpen(i);
    list.append(b);
  });
}
function quickOpenKeys(e) {
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    e.preventDefault();
    if (!qoItems.length) return;
    qoIndex = (qoIndex + (e.key === 'ArrowDown' ? 1 : -1) + qoItems.length) % qoItems.length;
    [...$('qoList').children].forEach((b, i) => b.classList.toggle('on', i === qoIndex));
    $('qoList').children[qoIndex].scrollIntoView({ block: 'nearest' });
  } else if (e.key === 'Enter') {
    e.preventDefault();
    pickQuickOpen(qoIndex);
  }
}
function pickQuickOpen(i) {
  const p = qoItems[i];
  closePops();
  if (p) openFile(p); else if (cur) editor.focus();
}

// ---- history ------------------------------------------------------------------------------
async function showHistory() {
  if (!cur || !togglePop($('historyPanel'), $('historyBtn'))) return;
  const file = cur, box = $('versions');
  $('historyTitle').textContent = 'History of /' + file.path;
  box.textContent = 'Loading…';
  placeBelow($('historyPanel'), $('historyBtn'));
  let r;
  try { r = await api('history', null, { path: file.path }); }
  catch (e) { box.textContent = e.message; return; }
  box.textContent = '';
  if (!r.versions.length) {
    box.innerHTML = '<p class="pop-note">No earlier versions yet. From now on, every save keeps one.</p>';
  }
  for (const v of r.versions) {
    const b = document.createElement('button');
    const when = document.createElement('span'); when.textContent = niceTime(v.time);
    const size = document.createElement('span'); size.className = 'size'; size.textContent = niceSize(v.size);
    b.append(when, size);
    b.title = 'Load this version into the editor';
    b.onclick = () => loadVersion(file, v);
    box.append(b);
  }
  placeBelow($('historyPanel'), $('historyBtn'));
}
async function loadVersion(file, v) {
  let r;
  try { r = await api('version', null, { path: file.path, id: v.id }); }
  catch (e) { setStatus(e.message, 'err'); return; }
  if (cur !== file) return;
  closePops();
  // One ordinary change, so Ctrl+Z goes back to what was there.
  editor.pushUndoStop();
  editor.executeEdits('restore', [{ range: editor.getModel().getFullModelRange(), text: r.content }]);
  editor.pushUndoStop();
  editor.focus();
  setStatus('Loaded the version from ' + niceTime(v.time) + '. Save to keep it, or press Ctrl+Z to go back.', 'warn', true);
}

// ---- databases ----------------------------------------------------------------------------
// A SQLite file opens as its tables and a box for SELECTs. The editor only reads it; the
// site's code is what changes it.
const isDb = (p) => ['db', 'sqlite', 'sqlite3'].includes(ext(p));
let dbPath = null;
function closeDb() { dbPath = null; $('dbView').hidden = true; }
async function openDb(path) {
  closeFile();
  closeBackup();
  dbPath = path;
  $('dbView').hidden = false; $('empty').hidden = true;
  $('filePath').textContent = '/' + path; $('filePath').classList.add('open');
  $('dbTitle').textContent = path.split('/').pop();
  $('dbSql').value = ''; $('dbResult').textContent = '';
  renderTree();
  await runDb('');
}
async function runDb(sql) {
  const path = dbPath, res = $('dbResult');
  let r;
  try { r = await api('db', null, { path, sql }); }
  catch (e) { if (dbPath === path) { res.className = 'db-result err'; res.textContent = e.message; } return; }
  if (dbPath !== path) return;
  const box = $('dbTables');
  box.textContent = r.tables.length ? '' : 'No tables yet: the site\'s code makes them (CREATE TABLE ...).';
  for (const t of r.tables) {
    const b = document.createElement('button');
    b.textContent = t.name + (t.rows === null ? '' : ' (' + t.rows + ')');
    b.title = 'Show what is in ' + t.name;
    b.onclick = () => { $('dbSql').value = 'SELECT * FROM "' + t.name.replace(/"/g, '""') + '" LIMIT 100'; runDb($('dbSql').value); };
    box.append(b);
  }
  res.className = 'db-result'; res.textContent = '';
  if (!r.columns) return;
  const table = document.createElement('table');
  const head = table.createTHead().insertRow();
  for (const c of r.columns) { const th = document.createElement('th'); th.textContent = c; head.append(th); }
  const body = table.createTBody();
  for (const row of r.rows) {
    const tr = body.insertRow();
    for (const v of row) { const td = tr.insertCell(); td.textContent = v === null ? 'NULL' : String(v); if (v === null) td.className = 'null'; td.title = td.textContent; }
  }
  const note = document.createElement('p'); note.className = 'muted';
  note.textContent = r.rows.length + (r.rows.length === 1 ? ' row' : ' rows') + (r.more ? ' (only the first 500 are shown)' : '');
  res.append(table, note);
}

// ---- backups ------------------------------------------------------------------------------
// The server copies the whole site every night and keeps the last 7. Open a day to see its
// files and put one back (what the file has now goes to its History first), or download the
// day as a .zip. A file deleted by mistake, or a picture that got overwritten, comes back here.
let backupDay = null, backupFiles = [];
function niceDay(day) {
  const [y, m, d] = day.split('-').map(Number), date = new Date(y, m - 1, d);
  const ago = Math.round((new Date().setHours(0, 0, 0, 0) - date.getTime()) / 86400000);
  return date.toLocaleDateString([], { weekday: 'short', day: 'numeric', month: 'short' }) + (ago === 0 ? ' (last night)' : '');
}
async function showBackups() {
  if (!togglePop($('backupPanel'), $('backupBtn'))) return;
  const box = $('backupList');
  box.textContent = 'Loading…';
  placeBelow($('backupPanel'), $('backupBtn'));
  let r;
  try { r = await api('backups'); }
  catch (e) { box.textContent = e.message; return; }
  box.textContent = '';
  if (!r.backups.length) box.innerHTML = '<p class="pop-note">No copies yet: the first one is made tonight.</p>';
  for (const b of r.backups) {
    const row = document.createElement('div'); row.className = 'backup-row';
    const when = document.createElement('span'); when.className = 'when'; when.textContent = niceDay(b.day);
    const size = document.createElement('span'); size.className = 'size muted'; size.textContent = niceSize(b.size);
    const files = document.createElement('button'); files.textContent = 'Open'; files.title = 'See the files of this copy, and get one back';
    files.onclick = () => openBackup(b.day);
    const zip = document.createElement('a'); zip.className = 'btn'; zip.textContent = '⤓ .zip';
    zip.href = '?download=backup&day=' + encodeURIComponent(b.day); zip.download = '';
    zip.title = 'Download this copy of the whole site';
    row.append(when, size, files, zip);
    box.append(row);
  }
  placeBelow($('backupPanel'), $('backupBtn'));
}
async function openBackup(day) {
  closePops();
  closeDb();
  backupDay = day;
  $('backupView').hidden = false; $('empty').hidden = true;
  $('bkTitle').textContent = 'Backup from ' + niceDay(day);
  $('bkFilter').value = '';
  $('bkList').textContent = 'Loading…';
  let r;
  try { r = await api('backup', null, { day }); }
  catch (e) { if (backupDay === day) $('bkList').textContent = e.message; return; }
  if (backupDay !== day) return;
  backupFiles = r.files;
  renderBackup();
  $('bkFilter').focus();
}
function renderBackup() {
  const q = $('bkFilter').value.trim().toLowerCase(), list = $('bkList');
  const files = backupFiles.filter((f) => !q || f.path.toLowerCase().includes(q));
  list.textContent = '';
  for (const f of files.slice(0, 500)) {
    const row = document.createElement('div'); row.className = 'bk-row';
    const name = document.createElement('span'); name.className = 'bk-path'; name.textContent = '/' + f.path; name.title = '/' + f.path;
    const note = document.createElement('span'); note.className = 'muted';
    note.textContent = exists(f.path) ? niceSize(f.size) : niceSize(f.size) + ', not in the site now';
    const btn = document.createElement('button'); btn.textContent = 'Put back';
    btn.title = 'Copy this file into the site as it was then';
    btn.onclick = () => restoreFile(f.path);
    row.append(name, note, btn);
    list.append(row);
  }
  if (!files.length) list.innerHTML = '<div class="empty-note">' + (backupFiles.length ? 'No file matches.' : 'This copy has no files.') + '</div>';
  else if (files.length > 500) list.insertAdjacentHTML('beforeend', '<div class="empty-note">Type part of a name to see the others.</div>');
}
async function restoreFile(path) {
  const day = backupDay, when = niceDay(day);
  const kept = isImage(path) ? 'The picture there now is replaced.' : 'What it has now goes to its History, so that can come back too.';
  if (exists(path) && !confirm('Put back /' + path + ' as it was on ' + when + '?\n\n' + kept)) return;
  if (cur && cur.path === path && isDirty() && !confirm('"' + path + '" has changes that are not saved here. Throw them away?')) return;
  try { await api('restore', { day, path }); }
  catch (e) { setStatus(e.message, 'err'); return; }
  await loadTree();
  if (cur && cur.path === path) {   // the open file: show what it has now (this closes the backup)
    cur = null;
    await openFile(path, { quiet: true });
  } else if (backupDay === day) renderBackup();
  setStatus('Put back /' + path + ' from ' + when, 'ok');
  refreshPreviewAfterSave(path);
}
function closeBackup() {
  backupDay = null;
  $('backupView').hidden = true;
  if (!cur && !dbPath) $('empty').hidden = false;
}

// ---- the server's nightly check ------------------------------------------------------------
// What the server found about itself last night that needs whoever looks after it: a backup that
// didn't work, a full disk, a certificate about to run out, a newer pagepotter. The button only
// shows when there's something (index.php's health_notices() decides).
function showHealth() {
  const notes = CONFIG.health || [];
  const btn = $('healthBtn');
  btn.hidden = !notes.length;
  if (!notes.length) return;
  const warn = notes.some((n) => n.level === 'warn');
  btn.textContent = warn ? '⚠ Server' : 'Update available';
  btn.classList.toggle('has-new', warn);
  const list = $('healthList');
  list.textContent = '';
  for (const n of notes) {
    const row = document.createElement('div'); row.className = 'health-note';
    const text = document.createElement('div'); text.textContent = n.text;
    const fix = document.createElement('code'); fix.textContent = n.fix;
    row.append(text, fix);
    list.append(row);
  }
}

// ---- errors drawer ------------------------------------------------------------------------
// The newest entries of the site's error logs (PHP, the web server, ...), with a hint for the
// common ones. A count of new ones shows on the Errors button after the preview loads.
const SOURCE_NAMES = { php: 'PHP', nginx: 'web server', js: 'JavaScript', load: 'browser' };
let logEntries = [], logBusy = false, logTimer = 0;
let pageEntries = [];   // what the preview's pages reported (see onPreviewMessage)
const allEntries = () => pageEntries.concat(logEntries).sort((a, b) => b.time - a.time);
let logSeen = store.get('logSeen', 0), logCleared = store.get('logCleared', 0);
async function loadLog() {
  if (!CONFIG.logs || logBusy) return;
  logBusy = true;
  let r = null;
  try { r = await api('log'); } catch {}
  logBusy = false;
  if (!r) return;
  logEntries = r.entries.filter((e) => e.time > logCleared);
  renderLog();
}
function renderLog() {
  const open = !$('drawer').hidden;
  const entries = allEntries();
  const fresh = entries.filter((e) => e.time > logSeen).length;
  if (open && entries.length && entries[0].time > logSeen) { logSeen = entries[0].time; store.set('logSeen', logSeen); }
  $('errCount').textContent = !open && fresh ? fresh + ' new' : '';
  $('errBtn').classList.toggle('has-new', !open && fresh > 0);
  if (!open) return;
  const list = $('logList');
  list.textContent = '';
  if (!entries.length) {
    list.innerHTML = '<div class="empty-note">No errors. When PHP or the web server reports a problem with the site, or a page in the preview has a JavaScript error, it shows up here.</div>';
  }
  for (const e of entries) list.append(logEntry(e));
}
function logEntry(e) {
  const div = document.createElement('div'); div.className = 'entry';
  const meta = document.createElement('div'); meta.className = 'meta';
  const src = document.createElement('span'); src.className = 'src ' + e.source; src.textContent = SOURCE_NAMES[e.source] || e.source;
  const when = document.createElement('span'); when.textContent = e.time ? niceTime(e.time * 1000) : '';
  meta.append(src, when);
  const msg = document.createElement('div'); msg.className = 'msg'; msg.textContent = e.text.replace(/: {2,}/, ': ');
  div.append(meta, msg);
  const hint = hintFor(e.text, e.source);
  if (hint) { const h = document.createElement('div'); h.className = 'hint'; h.textContent = 'Hint: ' + hint; div.append(h); }
  const m = /(\/[^\s"':,()]+\.\w+)"?(?:, line | on line |:)(\d+)/.exec(e.text);
  const at = e.at || (m && { path: m[1].slice(1), line: +m[2] });
  if (at && exists(at.path)) {
    div.classList.add('go');
    div.title = 'Open ' + at.path + (at.line ? ' at line ' + at.line : '');
    div.onclick = () => at.line ? openAt(at.path, at.line) : openFile(at.path);
  }
  return div;
}
async function openAt(path, line) {
  await openFile(path);
  if (cur && cur.path === path) goToLine(line);
}
function toggleDrawer() {
  const open = $('drawer').hidden;
  $('drawer').hidden = !open;
  $('errBtn').setAttribute('aria-expanded', String(open));
  renderLog();
  if (open) loadLog();
}

// ---- preview ------------------------------------------------------------------------------
let previewPath = null;
const siteUrl = (p) => CONFIG.site + '/' + (p || '').split('/').map(encodeURIComponent).join('/');
function showPreview(on) {
  $('preview').hidden = !on; $('splitter').hidden = !on;
  $('previewBtn').setAttribute('aria-pressed', String(on));
  if (on) {
    const w = store.get('previewWidth', 0);
    if (w) $('preview').style.width = w + 'px';
    if (!$('frame').getAttribute('src')) previewGo(previewPath || (cur && isPage(cur.path) ? cur.path : ''));
  }
}
function previewGo(path) {
  previewPath = path;
  const url = siteUrl(path);
  $('frame').src = url;
  $('previewUrl').textContent = url.replace(/^https?:\/\//, ''); $('previewUrl').title = url;
  $('popBtn').href = url;
}
function reloadPreview() {
  const f = $('frame');
  const url = f.getAttribute('src');
  if (!url) return;
  // The site lives on another address, so the browser only lets us send the frame to a URL
  // (location.replace), not call reload(). The site sends no-cache, so this fetches it fresh.
  try { f.contentWindow.location.replace(url); }
  catch { f.src = 'about:blank'; setTimeout(() => { f.src = url; }, 0); }
}
// Pages in the preview get a small script from the site (editor/preview.js, added by nginx) that
// sends their JavaScript errors and files that don't load here. Only the site may send them, and
// they are only shown, as text.
const SITE_ORIGIN = new URL(CONFIG.site).origin;
/** The file in the list that an address on the site comes from, or null. */
function siteFile(url) {
  let u, p;
  try { u = new URL(url); p = decodeURIComponent(u.pathname).replace(/^\/+/, ''); } catch { return null; }
  if (u.origin !== SITE_ORIGIN) return null;
  if (p === '' || p.endsWith('/')) return ['index.php', 'index.html', 'index.htm'].map((i) => p + i).find(exists) || null;
  return exists(p) ? p : null;
}
function onPreviewMessage(ev) {
  const d = ev.data;
  if (ev.origin !== SITE_ORIGIN || !d || d.source !== 'pagepotter-preview' || typeof d.page !== 'string') return;
  const page = d.page.split('#')[0];
  const pageFile = siteFile(page);
  const short = (url) => siteFile(url) || String(url).replace(SITE_ORIGIN + '/', '');
  if (d.kind === 'start') {
    pageEntries = pageEntries.filter((e) => e.page !== page);
  } else if (d.kind === 'error' || d.kind === 'load') {
    const entry = { source: d.kind === 'error' ? 'js' : 'load', time: Date.now() / 1000, page };
    if (d.kind === 'error') {
      const file = siteFile(String(d.file || '')), line = Math.max(0, Math.floor(+d.line || 0));
      // A PHP page's line numbers are those of the HTML it made, so those open at the top.
      const lineOk = file && ext(file) !== 'php';
      const where = d.file ? (file || String(d.file)) + (line && (lineOk || !file) ? ', line ' + line : '') : pageFile || page;
      entry.text = String(d.message).slice(0, 500) + ' (' + where + ')';
      if (file) entry.at = { path: file, line: lineOk ? line : 0 };
    } else {
      const tag = /^[a-z][a-z0-9-]*$/.test(d.tag) ? '<' + d.tag + '>' : 'file';
      entry.text = 'Couldn\'t load ' + short(String(d.url).slice(0, 300)) + ' (' + tag + ' on ' + (pageFile || page) + ')';
      if (pageFile) entry.at = { path: pageFile, line: 0 };
    }
    pageEntries = [entry].concat(pageEntries).slice(0, 50);
  } else return;
  renderLog();
}
addEventListener('message', onPreviewMessage);
function refreshPreviewAfterSave(path) {
  if ($('preview').hidden) { if (isPage(path)) previewPath = path; return; }
  if (isPage(path) && path !== previewPath) previewGo(path);
  else reloadPreview();
}
$('frame').addEventListener('load', () => {
  try {   // keep the address line in step when links are clicked inside the preview
    const href = $('frame').contentWindow.location.href;
    if (href && href !== 'about:blank') { $('previewUrl').textContent = href.replace(/^https?:\/\//, ''); $('popBtn').href = href; }
  } catch {}
  clearTimeout(logTimer);
  logTimer = setTimeout(loadLog, 300);   // the page has run: any new errors?
});

// The preview at a phone's, a tablet's or a laptop's width, scaled down when the pane is narrower.
function layoutFrame() {
  const w = +$('sizeSel').value, box = $('frameBox'), f = $('frame');
  box.classList.toggle('sized', w > 0);
  if (!w) { f.style.width = f.style.height = '100%'; f.style.left = f.style.transform = ''; return; }
  if (!box.clientWidth) return;   // hidden
  const s = Math.min(1, box.clientWidth / w);
  f.style.width = w + 'px';
  f.style.height = (box.clientHeight / s) + 'px';
  f.style.left = s < 1 ? '0' : ((box.clientWidth - w) / 2) + 'px';
  f.style.transform = s < 1 ? 'scale(' + s + ')' : '';
  $('sizeSel').title = 'How wide the preview is' + (s < 1 ? ' (shown at ' + Math.round(s * 100) + '%)' : '');
}

// drag the bar between code and preview
(() => {
  const sp = $('splitter'), pv = $('preview'), lay = $('layout');
  let startX = 0, startW = 0;
  const move = (e) => {
    const w = Math.max(220, Math.min(lay.clientWidth - 320, startW + (startX - e.clientX)));
    pv.style.width = w + 'px';
  };
  const up = () => {
    sp.classList.remove('drag'); lay.classList.remove('dragging');
    removeEventListener('pointermove', move); removeEventListener('pointerup', up);
    store.set('previewWidth', pv.getBoundingClientRect().width);
  };
  sp.addEventListener('pointerdown', (e) => {
    e.preventDefault(); startX = e.clientX; startW = pv.getBoundingClientRect().width;
    sp.classList.add('drag'); lay.classList.add('dragging');
    addEventListener('pointermove', move); addEventListener('pointerup', up);
  });
})();

// ---- wiring -------------------------------------------------------------------------------
$('siteLink').href = CONFIG.site + '/';
applyHelpers();
$('helpBtn').onclick = () => togglePop($('helpPanel'), $('helpBtn'));
document.querySelectorAll('#presets button').forEach((b) => {
  b.onclick = () => setHelpers(b.dataset.preset === 'custom' ? { ...helpers, preset: 'custom' }
                                                            : { preset: b.dataset.preset, ...PRESETS[b.dataset.preset] });
});
document.querySelectorAll('#helpPanel [data-h]').forEach((el) => {
  el.onchange = () => setHelpers({ ...helpers, preset: 'custom', [el.dataset.h]: el.type === 'checkbox' ? el.checked : el.value });
});
$('historyBtn').onclick = showHistory;
showHealth();
$('healthBtn').onclick = () => { if (togglePop($('healthPanel'), $('healthBtn'))) placeBelow($('healthPanel'), $('healthBtn')); };
$('themeBtn').onclick = nextTheme;
applyTheme();
$('backupBtn').hidden = !CONFIG.backups;
$('backupBtn').onclick = showBackups;
$('bkClose').onclick = closeBackup;
$('bkFilter').addEventListener('input', renderBackup);
$('dbForm').onsubmit = (e) => { e.preventDefault(); runDb($('dbSql').value); };
$('errBtn').hidden = !CONFIG.logs;
$('errBtn').onclick = toggleDrawer;
$('logClose').onclick = toggleDrawer;
$('logReload').onclick = loadLog;
$('logClear').onclick = () => {
  if (logEntries.length) logCleared = Math.max(logCleared, logEntries[0].time);
  store.set('logCleared', logCleared);
  logEntries = [];
  pageEntries = [];
  renderLog();
};
addEventListener('focus', loadLog);
$('sizeSel').value = String(store.get('previewSize', 0));
$('sizeSel').onchange = () => { store.set('previewSize', +$('sizeSel').value); layoutFrame(); };
new ResizeObserver(layoutFrame).observe($('frameBox'));
$('saveBtn').onclick = () => save();
$('previewBtn').onclick = () => showPreview($('preview').hidden);
$('reloadBtn').onclick = reloadPreview;
// The file list and the tips under it stay as they were left (in this browser).
function showSide(on) {
  $('side').classList.toggle('hidden', !on);
  $('sideBtn').setAttribute('aria-pressed', String(on));
}
$('sideBtn').onclick = () => {
  const on = $('side').classList.contains('hidden');
  showSide(on);
  store.set('side', on);
};
function showTips(on) {
  $('sideHint').hidden = !on;
  $('tipsBtn').setAttribute('aria-expanded', String(on));
}
$('tipsBtn').onclick = () => { const on = $('sideHint').hidden; showTips(on); store.set('tips', on); };
showTips(store.get('tips', false));
$('newFileBtn').onclick = () => newItem('file');
$('newDirBtn').onclick = () => newItem('dir');
$('refreshBtn').onclick = loadTree;
$('uploadBtn').onclick = () => $('uploadInput').click();
$('uploadInput').onchange = (e) => { uploadFiles(e.target.files); e.target.value = ''; };
const treeBox = $('tree');
treeBox.tabIndex = 0;
treeBox.addEventListener('contextmenu', (e) => { if (!e.target.closest('.row')) treeMenu(e, null); });
treeBox.addEventListener('dragover', (e) => {
  const ours = e.dataTransfer.types.includes(DRAG_TYPE);
  if (!ours && !e.dataTransfer.types.includes('Files')) return;
  e.preventDefault();
  e.dataTransfer.dropEffect = !ours || e.ctrlKey || (mac && e.altKey) ? 'copy' : 'move';
  markDrop(folderOf(e.target.closest('.row')));
});
treeBox.addEventListener('dragleave', (e) => { if (!treeBox.contains(e.relatedTarget)) markDrop(null); });
treeBox.addEventListener('dragend', () => markDrop(null));
treeBox.addEventListener('drop', (e) => {
  e.preventDefault();
  const dir = folderOf(e.target.closest('.row'));
  markDrop(null);
  if (e.dataTransfer.types.includes(DRAG_TYPE)) {
    pasteInto(dir, JSON.parse(e.dataTransfer.getData(DRAG_TYPE) || '[]'), !(e.ctrlKey || (mac && e.altKey)));
  } else if (e.dataTransfer.files.length) uploadFiles(e.dataTransfer.files, dir);
});
treeBox.addEventListener('keydown', (e) => {
  const one = selected.size === 1 ? itemAt([...selected][0]) : null;
  if ((e.key === 'Delete' || (mac && e.metaKey && e.key === 'Backspace')) && selected.size) { e.preventDefault(); deleteItems([...selected]); }
  else if (e.key === 'F2' && one) { e.preventDefault(); renameItem(one); }
  else if (e.key === 'Enter' && one && !one.dir) { e.preventDefault(); openFile(one.path); }
  else if (e.key === 'Escape') { select([], null); if (clip) { clip = null; paintSelection(); } }
});
// Ctrl+C / Ctrl+X / Ctrl+V while the file list has the focus. A copied file also lands in the
// clipboard as its path, for pasting into the code. Pasted files from the computer are uploaded.
const listFocused = () => treeBox.contains(document.activeElement);
function clipEvent(e, cut) {
  if (!listFocused() || !selected.size) return;
  e.preventDefault();
  setClip([...selected], cut);
  e.clipboardData.setData('text/plain', clip.paths.map(linkTo).join('\n'));
}
document.addEventListener('copy', (e) => clipEvent(e, false));
document.addEventListener('cut', (e) => clipEvent(e, true));
document.addEventListener('paste', (e) => {
  if (!listFocused()) return;
  e.preventDefault();
  const one = selected.size === 1 ? itemAt([...selected][0]) : null;
  const dir = one ? (one.dir ? one.path : parentOf(one.path)) : cwd;
  const files = [...((e.clipboardData && e.clipboardData.files) || [])];
  if (files.length) uploadFiles(files, dir, true);
  else if (clip) paste(dir);
});
$('menu').addEventListener('keydown', (e) => {
  if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
  e.preventDefault();
  const items = [...$('menu').querySelectorAll('button')];
  const i = items.indexOf(document.activeElement);
  items[(i + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length].focus();
});
$('qoInput').addEventListener('input', renderQuickOpen);
$('qoInput').addEventListener('keydown', quickOpenKeys);
document.addEventListener('keydown', (e) => {
  const mod = e.ctrlKey || e.metaKey;
  if (mod && !e.altKey && e.key.toLowerCase() === 's') { e.preventDefault(); save(); }
  if (mod && !e.altKey && !e.shiftKey && e.key.toLowerCase() === 'p') { e.preventDefault(); quickOpen(); }
});
addEventListener('beforeunload', (e) => { if (isDirty()) { e.preventDefault(); e.returnValue = ''; } });
showSide(store.get('side', true) && !matchMedia('(max-width: 760px)').matches);   // phones: closed at first

(async () => {
  await loadTree();
  loadLog();
  const last = store.get('last', null);
  const first = (last && exists(last)) ? last : ['index.html', 'index.php', 'index.htm'].find(exists);
  if (first) {
    if (first.includes('/')) { let p = parentOf(first); while (p) { open.add(p); p = parentOf(p); } }
    await openFile(first, { quiet: true });
  }
})();
