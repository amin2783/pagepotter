#!/usr/bin/env bash
# Builds the copy of the Monaco editor that pagepotter ships in editor/assets/monaco-<version>/.
#
# Servers never run this: the result is committed, so installs need no Node and no build step.
# Run it on a computer with Node and npm when Monaco or Emmet gets an update (change the
# versions below, run it, then point $monaco in editor/index.php at the new folder).
#
# The bundle has Monaco's editor features with four languages only: HTML, CSS, PHP and Python,
# plus Emmet for HTML and CSS. Everything else Monaco has (TypeScript, JSON, 80 more languages)
# is left out, which keeps the download small.
set -euo pipefail

MONACO=0.58.0
EMMET=5.7.0          # emmet-monaco-es
ESBUILD=0.27.7

here="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
out="$here/editor/assets/monaco-$MONACO"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

cd "$work"
echo '{"private": true}' > package.json
npm install --silent --no-audit --no-fund "monaco-editor@$MONACO" "emmet-monaco-es@$EMMET" "esbuild@$ESBUILD"
vs=node_modules/monaco-editor/esm/vs

# Monaco's own entry file, minus its languages: all the editor features (find, folding,
# several cursors, suggestions, ...), none of the language registrations.
grep -v -E "languages/|monaco-lsp-client|export \{ index as lsp \}|export \{ __src_languages" \
    "$vs/editor/editor.main.js" > "$vs/editor/pp-features.js"

cat > entry.js <<'EOF'
import './node_modules/monaco-editor/esm/vs/editor/pp-features.js';
import * as monaco from './node_modules/monaco-editor/esm/vs/editor/editor.api.js';
import './node_modules/monaco-editor/esm/vs/languages/definitions/html/register.js';
import './node_modules/monaco-editor/esm/vs/languages/definitions/css/register.js';
import './node_modules/monaco-editor/esm/vs/languages/definitions/php/register.js';
import './node_modules/monaco-editor/esm/vs/languages/definitions/python/register.js';
import { registerHTMLLanguageService } from './node_modules/monaco-editor/esm/vs/languages/features/html/register.js';
import './node_modules/monaco-editor/esm/vs/languages/features/css/register.js';
import { emmetHTML, emmetCSS } from 'emmet-monaco-es';

// The workers (HTML and CSS suggestions, and the editor's own) are files next to this one.
const base = new URL('.', document.currentScript.src).href;
const WORKERS = { html: 'html', php: 'html', handlebars: 'html', razor: 'html', css: 'css', scss: 'css', less: 'css' };
self.MonacoEnvironment = {
  getWorker: (_, label) => new Worker(base + (WORKERS[label] || 'editor') + '.worker.js', { name: label }),
};
self.monaco = monaco;
self.emmetMonaco = { emmetHTML, emmetCSS };
self.monacoHtml = { registerHTMLLanguageService };   // HTML suggestions in .php files too
EOF

rm -rf "$out"
mkdir -p "$out"
common=(--bundle --minify --format=iife --target=es2022 --legal-comments=none --log-level=error --log-override:empty-import-meta=silent)
node_modules/.bin/esbuild entry.js "${common[@]}" --outfile="$out/monaco.js" --loader:.ttf=file --asset-names='[name]'
node_modules/.bin/esbuild "$vs/editor/editor.worker.js" "${common[@]}" --outfile="$out/editor.worker.js"
node_modules/.bin/esbuild "$vs/language/html/html.worker.js" "${common[@]}" --outfile="$out/html.worker.js"
node_modules/.bin/esbuild "$vs/language/css/css.worker.js" "${common[@]}" --outfile="$out/css.worker.js"

cp node_modules/monaco-editor/LICENSE "$out/LICENSE"
cp node_modules/monaco-editor/ThirdPartyNotices.txt "$out/ThirdPartyNotices.txt"
cp node_modules/emmet-monaco-es/LICENSE "$out/LICENSE-emmet-monaco-es"
cp node_modules/emmet/LICENSE "$out/LICENSE-emmet"
ls -l "$out"
