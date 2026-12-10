#!/usr/bin/env bash
# Builds the copy of the Monaco editor that pagepotter ships in editor/assets/monaco-<version>-<build>/.
#
# Servers never run this: the result is committed, so installs need no Node and no build step.
# Run it on a computer with Node and npm when something below changes: raise BUILD (browsers keep
# the files under assets/ for a year, so a changed bundle needs a new folder name), run it, point
# $monaco in editor/index.php and the check in pagepotter at the new folder, and delete the old one.
#
# The bundle has Monaco's editor features, the languages a beginner's site uses (HTML, CSS, PHP,
# Python, JavaScript, JSON, Markdown, SQL, XML/SVG), Emmet for HTML and CSS, and GitHub's light
# and dark themes. JavaScript gets colours but not the TypeScript helper behind VS Code's
# JavaScript suggestions: that helper alone takes about 95 MB in the browser. The other 70-odd
# languages Monaco has are left out too, and so are the parts of Monaco that nothing here uses
# (see build.mjs below): about 135 KB less to download.
set -euo pipefail

MONACO=0.58.0
BUILD=3
EMMET=5.7.0           # emmet-monaco-es
GITHUB_THEME=6.3.5    # github-vscode-theme, with the colours of @primer/primitives 7.10.0
ESBUILD=0.27.7

here="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
out="$here/editor/assets/monaco-$MONACO-$BUILD"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

cd "$work"
echo '{"private": true}' > package.json
npm install --silent --no-audit --no-fund "monaco-editor@$MONACO" "emmet-monaco-es@$EMMET" "esbuild@$ESBUILD" \
    "github-vscode-theme@$GITHUB_THEME" "@primer/primitives@7.10.0" "chroma-js@2.6.0"
vs=node_modules/monaco-editor/esm/vs

# Monaco's own entry file, minus its languages: all the editor features (find, folding,
# several cursors, suggestions, ...), none of the language registrations.
grep -v -E "languages/|monaco-lsp-client|export \{ index as lsp \}|export \{ __src_languages" \
    "$vs/editor/editor.main.js" > "$vs/editor/pp-features.js"

# GitHub's VS Code themes (GitHub Light Default, GitHub Dark Default) as Monaco themes. VS Code
# colours tokens by TextMate scope; Monaco's languages name their tokens differently, so each
# Monaco token gets the scope VS Code would give it, and GitHub's colour for that scope.
cat > themes.cjs <<'EOF'
const getTheme = require('github-vscode-theme/src/theme.js');
const TOKENS = {
  '': 'source', comment: 'comment', string: 'string', 'string.escape': 'constant.character.escape',
  'string.invalid': 'invalid.illegal', keyword: 'keyword', 'keyword.flow': 'keyword.control', number: 'constant.numeric',
  regexp: 'string.regexp', type: 'support.type', 'type.identifier': 'entity.name.type', tag: 'entity.name.tag',
  metatag: 'punctuation.section.embedded', 'metatag.content': 'meta.tag.metadata.doctype', 'attribute.name': 'entity.other.attribute-name',
  'attribute.value': 'string', variable: 'variable', 'variable.predefined': 'support.variable', 'variable.parameter': 'variable.parameter',
  predefined: 'support.function', constant: 'constant', identifier: 'variable.other', delimiter: 'punctuation', annotation: 'entity.name.function',
  'attribute.name.css': 'support.type.property-name.css', 'attribute.value.css': 'support.constant.property-value.css',
  'attribute.value.number.css': 'constant.numeric.css', 'attribute.value.unit.css': 'keyword.other.unit.css', 'attribute.value.hex.css': 'constant.other.color.css',
  'tag.css': 'entity.name.tag.css', 'string.key.json': 'support.type.property-name.json', 'string.value.json': 'string', 'keyword.json': 'constant.language',
  'keyword.md': 'markup.heading', strong: 'markup.bold', emphasis: 'markup.italic', 'string.link': 'string.other.link', 'variable.source': 'markup.inline.raw',
};
const hex = (c) => (typeof c === 'string' && /^#[0-9a-f]{3,8}$/i.test(c)) ? c.slice(1) : null;
function settingsFor(theme, scope) {   // the most specific of GitHub's rules that covers the scope
  let best = {}, bestLen = -1;
  for (const rule of theme.tokenColors) {
    for (let s of [].concat(rule.scope).join(',').split(',')) {
      s = s.trim();
      if (s && !s.includes(' ') && (scope === s || scope.startsWith(s + '.')) && s.length >= bestLen) { best = rule.settings; bestLen = s.length; }
    }
  }
  return best;
}
// Monaco's own themes colour some tokens more specifically (delimiter.html, metatag.php, ...),
// and those would win over the rules above, so each of them gets GitHub's colour too.
const vs = 'node_modules/monaco-editor/esm/vs/editor/standalone/common/themes.js';
for (const [, token] of require('fs').readFileSync(vs, 'utf8').matchAll(/token: '([^']*)'/g)) {
  let k = token;
  while (!(k in TOKENS)) k = k.includes('.') ? k.slice(0, k.lastIndexOf('.')) : '';
  if (!(token in TOKENS)) TOKENS[token] = TOKENS[k];
}
function monacoTheme(theme, base) {
  const text = hex(theme.colors['editor.foreground']);
  const rules = Object.entries(TOKENS).map(([token, scope]) => {
    const s = settingsFor(theme, scope);
    return { token, foreground: hex(s.foreground) || text, ...(s.fontStyle ? { fontStyle: s.fontStyle } : {}) };
  });
  const colors = Object.fromEntries(Object.entries(theme.colors).filter(([, v]) => hex(v)));
  return { base, inherit: true, rules, colors };
}
require('fs').writeFileSync('themes.json', JSON.stringify({
  'github-light': monacoTheme(getTheme({ theme: 'light', name: 'GitHub Light Default' }), 'vs'),
  'github-dark': monacoTheme(getTheme({ theme: 'dark', name: 'GitHub Dark Default' }), 'vs-dark'),
}));
EOF
node themes.cjs

cat > entry.js <<'EOF'
import './node_modules/monaco-editor/esm/vs/editor/pp-features.js';
import * as monaco from './node_modules/monaco-editor/esm/vs/editor/editor.api.js';
import './node_modules/monaco-editor/esm/vs/languages/definitions/html/register.js';
import './node_modules/monaco-editor/esm/vs/languages/definitions/css/register.js';
import './node_modules/monaco-editor/esm/vs/languages/definitions/php/register.js';
import './node_modules/monaco-editor/esm/vs/languages/definitions/python/register.js';
import './node_modules/monaco-editor/esm/vs/languages/definitions/javascript/register.js';
import './node_modules/monaco-editor/esm/vs/languages/definitions/markdown/register.js';
import './node_modules/monaco-editor/esm/vs/languages/definitions/sql/register.js';
import './node_modules/monaco-editor/esm/vs/languages/definitions/xml/register.js';
import { registerHTMLLanguageService } from './node_modules/monaco-editor/esm/vs/languages/features/html/register.js';
import './node_modules/monaco-editor/esm/vs/languages/features/css/register.js';
import './node_modules/monaco-editor/esm/vs/languages/features/json/register.js';
import { emmetHTML, emmetCSS } from 'emmet-monaco-es';
import themes from './themes.json';

// The workers (HTML, CSS and JSON suggestions, and the editor's own) are files next to this one.
const base = new URL('.', document.currentScript.src).href;
const WORKERS = { html: 'html', php: 'html', handlebars: 'html', razor: 'html', css: 'css', scss: 'css', less: 'css', json: 'json' };
self.MonacoEnvironment = {
  getWorker: (_, label) => new Worker(base + (WORKERS[label] || 'editor') + '.worker.js', { name: label }),
};
for (const [name, theme] of Object.entries(themes)) monaco.editor.defineTheme(name, theme);
self.monaco = monaco;
self.emmetMonaco = { emmetHTML, emmetCSS };
self.monacoHtml = { registerHTMLLanguageService };   // HTML suggestions in .php files too
EOF

# Monaco's HTML, CSS and JSON support imports every editor feature Monaco has (through
# vs/internal/common/workers.js), so leaving features out of pp-features.js isn't enough. These
# are replaced by empty modules instead: what they do needs something no language here offers
# (inline completions, code lenses, inlay hints, semantic tokens) or nobody here uses it (the GPU
# renderer's actions, the floating menu, the minimap's section headers, the token inspector, and
# the diff editors, which only remain as empty classes for the code that names them).
cat > build.mjs <<'EOF'
import * as esbuild from 'esbuild';
const EMPTY = [
  /contrib\/inlineCompletions\/browser\/inlineCompletions\.contribution\.js$/, /contrib\/suggest\/browser\/suggestInlineCompletions\.js$/,
  /contrib\/codelens\/browser\/codelensController\.js$/, /contrib\/inlayHints\/browser\/inlayHintsContribution\.js$/,
  /contrib\/semanticTokens\/browser\/(viewport|document)SemanticTokens\.js$/, /contrib\/gpu\/browser\/gpuActions\.js$/,
  /contrib\/floatingMenu\/browser\/floatingMenu\.contribution\.js$/, /contrib\/sectionHeaders\/browser\/sectionHeaders\.js$/,
  /standalone\/browser\/inspectTokens\/inspectTokens\.js$/, /contrib\/structuralDiff\/common\/structuralDiff\.contribution\.js$/,
  /contrib\/diffEditorBreadcrumbs\/browser\/contribution\.js$/, /widget\/diffEditor\/diffEditor\.contribution\.js$/,
];
const CLASSES = {
  'widget/diffEditor/diffEditorWidget.js': 'export class DiffEditorWidget {}',
  'widget/multiDiffEditor/multiDiffEditorWidget.js': 'export class MultiDiffEditorWidget {}',
};
await esbuild.build({
  entryPoints: ['entry.js'], outfile: process.argv[2] + '/monaco.js', bundle: true, minify: true, format: 'iife',
  target: 'es2022', legalComments: 'none', logLevel: 'error', logOverride: { 'empty-import-meta': 'silent' },
  loader: { '.ttf': 'file' }, assetNames: '[name]',
  plugins: [{ name: 'leave-out', setup(build) {
    build.onLoad({ filter: /\.js$/ }, ({ path }) => {
      if (EMPTY.some((re) => re.test(path))) return { contents: '', loader: 'js' };
      for (const [end, code] of Object.entries(CLASSES)) if (path.endsWith(end)) return { contents: code, loader: 'js' };
      return undefined;
    });
  } }],
});
EOF

rm -rf "$out"
mkdir -p "$out"
node build.mjs "$out"
common=(--bundle --minify --format=iife --target=es2022 --legal-comments=none --log-level=error --log-override:empty-import-meta=silent)
for worker in editor/editor language/html/html language/css/css language/json/json; do
    node_modules/.bin/esbuild "$vs/$worker.worker.js" "${common[@]}" --outfile="$out/${worker##*/}.worker.js"
done

cp node_modules/monaco-editor/LICENSE "$out/LICENSE"
cp node_modules/monaco-editor/ThirdPartyNotices.txt "$out/ThirdPartyNotices.txt"
cp node_modules/emmet-monaco-es/LICENSE "$out/LICENSE-emmet-monaco-es"
cp node_modules/emmet/LICENSE "$out/LICENSE-emmet"
cp node_modules/github-vscode-theme/LICENSE "$out/LICENSE-github-vscode-theme"
cp node_modules/@primer/primitives/LICENSE "$out/LICENSE-primer-primitives"
ls -l "$out"
