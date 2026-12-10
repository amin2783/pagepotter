#!/usr/bin/env bash
# Makes a pagepotter release. Every change that reaches main is one, so this is how changes go out.
#
# Before: write what changed under "## Unreleased" at the top of CHANGELOG.md (and, under the
# previous version, its "### Known issues and limitations").
# Then:   tools/release.sh 0.11.0 "what changed, in a few words"
#
# It puts the version in VERSION, README.md and CHANGELOG.md, runs the checks this computer has
# the tools for, looks for private words (one per line in .private-words, which git ignores),
# shows what goes in and asks. Then it commits, signs the tag with the release key (servers only
# install signed releases; see docs/security.md), pushes, and makes the GitHub release from the
# changelog. Answering no puts the version back as it was; nothing is committed.
#
# The key: ~/.ssh/pagepotter-release, or the one in $PAGEPOTTER_SIGNING_KEY. Its public half must
# be in allowed_signers.
set -euo pipefail
cd "$(dirname "$(readlink -f "$0")")/.."

version=${1:-}
summary=${2:-}
die() { echo "release: $*" >&2; exit 1; }
if ! [[ $version =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || [ -z "$summary" ]; then
    die 'usage: tools/release.sh X.Y.Z "what changed, in a few words"'
fi
[ "$(git branch --show-current)" = main ] || die "not on the main branch"
! git rev-parse -q --verify "refs/tags/v$version" >/dev/null || die "v$version exists already"
grep -qx '## Unreleased' CHANGELOG.md || die 'CHANGELOG.md has no "## Unreleased" section'
old=$(cat VERSION)
grep -q "^Version $old\." README.md || die "README.md has no \"Version $old.\" line"
key=${PAGEPOTTER_SIGNING_KEY:-$HOME/.ssh/pagepotter-release}
[ -f "$key" ] || die "no release key at $key (see docs/security.md, signed releases)"
grep -qF "$(ssh-keygen -y -f "$key" | cut -d' ' -f2)" allowed_signers \
    || die "the key $key isn't in allowed_signers, so servers wouldn't install this release"

echo "== checks"
# The tools, from the system or from .local-tests/ (PHP, shellcheck and pyflakes unpacked there).
php=$(command -v php || echo .local-tests/php/php)
shellcheck=$(command -v shellcheck || echo .local-tests/tools/shellcheck)
pyflakes=$(command -v pyflakes || echo .local-tests/tools/venv/bin/pyflakes)
"$php" -l editor/index.php >/dev/null
node --check editor/app.js
node --check editor/preview.js
python3 -m py_compile pagepotter tests/test_command.py
rm -rf __pycache__ tests/__pycache__
if [ -x "$shellcheck" ]; then "$shellcheck" setup.sh tools/*.sh; else echo "(no shellcheck here)"; fi
if [ -x "$pyflakes" ]; then "$pyflakes" pagepotter tests/test_command.py; else echo "(no pyflakes here)"; fi
# nginx reads the files pagepotter writes when there's one here (also unpacked in .local-tests/).
nginx=$(command -v nginx || echo .local-tests/tools/nginx)
log=$(mktemp)
if [ -x "$nginx" ]; then export PAGEPOTTER_TEST_NGINX=$nginx; fi
python3 tests/test_command.py >"$log" 2>&1 || { cat "$log"; rm -f "$log"; die "tests failed"; }
grep -E '^(nginx -t|update): skipped' "$log" || true
tail -1 "$log"
rm -rf "$log" __pycache__ tests/__pycache__

echo "== private words"
if [ -f .private-words ]; then
    if git ls-files -z --cached --others --exclude-standard | grep -zv '^editor/assets/' \
            | xargs -0 grep -n -i -I -F -f <(grep -v '^[[:space:]]*$' .private-words) --; then
        die "private words found (above)"
    fi
    echo "none"
else
    echo "(no .private-words here: not scanned)"
fi

echo "$version" > VERSION
sed -i "s/^Version $old\./Version $version./" README.md
day=$(date +%F)
sed -i "0,/^## Unreleased\$/s//## v$version ($day)/" CHANGELOG.md
undo() {
    echo "$old" > VERSION
    sed -i "s/^Version $version\./Version $old./" README.md
    sed -i "s/^## v$version ($day)\$/## Unreleased/" CHANGELOG.md
    git reset -q
}

git add -A
echo "== what goes in"
git status --short
read -rp "Release v$version: $summary? [y/N] " answer
if [ "$answer" != y ] && [ "$answer" != yes ]; then
    undo
    echo "Nothing released; the version is back to $old."
    exit 1
fi

notes=$(mktemp)
trap 'rm -f "$notes"' EXIT
awk -v head="## v$version ($day)" '$0 == head { on = 1; next } /^## v/ { on = 0 } on' CHANGELOG.md | sed '/./,$!d' > "$notes"
cat >> "$notes" <<'EOF'
Update an existing install:

```bash
sudo pagepotter update
```

Install on a fresh or shared Ubuntu 24.04/26.04 or Debian 12/13 server:

```bash
sudo git clone https://github.com/amin2783/pagepotter.git /opt/pagepotter
sudo bash /opt/pagepotter/setup.sh
```

See the [README](https://github.com/amin2783/pagepotter#readme), [docs/setup.md](https://github.com/amin2783/pagepotter/blob/main/docs/setup.md) and [docs/editor.md](https://github.com/amin2783/pagepotter/blob/main/docs/editor.md).
EOF

git commit -q -m "pagepotter v$version: $summary"
git -c gpg.format=ssh -c user.signingkey="$key" tag -s "v$version" -m "pagepotter v$version: $summary"
# The same check "pagepotter update" makes on servers, before anything leaves this computer.
git -c gpg.ssh.allowedSignersFile=allowed_signers verify-tag "v$version" 2>/dev/null \
    || die "v$version doesn't verify against allowed_signers; nothing was pushed (git tag -d v$version, git reset HEAD~)"
git push -q origin main "v$version"
gh release create "v$version" --title "pagepotter v$version" --notes-file "$notes"
