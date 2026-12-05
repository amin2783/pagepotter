#!/usr/bin/env bash
# =============================================================================
# pagepotter: a website plus a browser code editor for learning web development
# https://github.com/amin2783/pagepotter
# =============================================================================
# The first step of an install:
#   sudo git clone https://github.com/amin2783/pagepotter.git /opt/pagepotter
#   sudo bash /opt/pagepotter/setup.sh
#
# This only makes sure python3 and git are there, moves pagepotter to /opt/pagepotter if it
# was downloaded somewhere else, and starts "pagepotter setup". After that, use the command:
#   sudo pagepotter setup | update | status | password | uninstall
# =============================================================================
set -euo pipefail
home="${PAGEPOTTER_TEST_ROOT:-}/opt/pagepotter"   # PAGEPOTTER_TEST_ROOT: tests only (sudo never passes it on)
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

case "${1:-}" in   # the options of pagepotter 0.1 still work
    "") set -- setup ;;
    --update) set -- apply ;;
    --password) set -- password ;;
    --uninstall) set -- uninstall ;;
    -h|--help) set -- help ;;
esac

if [ -z "${PAGEPOTTER_TEST_ROOT:-}" ] && [ "$(id -u)" -ne 0 ]; then
    echo "run it as root: sudo bash $0" >&2
    exit 1
fi

need=()
command -v python3 >/dev/null || need+=(python3)
command -v git >/dev/null || need+=(git)
if [ "${#need[@]}" -gt 0 ]; then
    echo "installing ${need[*]}…"
    DEBIAN_FRONTEND=noninteractive apt-get update -qq
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends "${need[@]}"
fi

if [ "$here" != "$home" ]; then
    if [ -f "$home/pagepotter" ]; then
        echo "pagepotter is already in $home, so that copy runs (update it with: sudo pagepotter update)"
    else
        if [ -e "$home" ]; then
            # pagepotter 0.1 kept a copy of the editor there, and nothing else
            for f in "$home"/* "$home"/.[!.]*; do
                [ -e "$f" ] || continue
                case "$(basename "$f")" in
                    editor|editor.new|editor.old) ;;
                    *) echo "$home has files pagepotter doesn't know ($f); move them away first" >&2; exit 1 ;;
                esac
            done
            rm -rf "$home"
        fi
        mkdir -p "$(dirname "$home")"
        cp -a "$here" "$home"
        [ -n "${PAGEPOTTER_TEST_ROOT:-}" ] || chown -R root:root "$home"
        echo "copied pagepotter to $home; it runs from there from now on"
    fi
fi

exec python3 -I "$home/pagepotter" "$@"
