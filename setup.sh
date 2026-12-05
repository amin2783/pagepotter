#!/usr/bin/env bash
# =============================================================================
# pagepotter setup: a website plus a browser code editor for learning web development
# https://github.com/amin2783/pagepotter
# =============================================================================
# Run it as root from the pagepotter folder:
#   sudo bash setup.sh               set up, or change the answers given last time
#   sudo bash setup.sh --update      apply this version with the last answers, no questions
#   sudo bash setup.sh --password    change the editor login (logs out every browser)
#   sudo bash setup.sh --uninstall   remove pagepotter (the site's files are never deleted)
#   sudo pagepotter-update           git pull in this folder, then setup.sh --update
#                                    (installed when this folder is a git clone)
#
# It asks a few questions (the site's domain, the editor's domain, the site folder, PHP
# or not, visible to search engines or not, an editor login), then installs and wires up
# nginx, Let's Encrypt certificates, php-fpm and the editor. docs/setup.md explains every
# step and every file it touches.
#
# Before changing anything it saves /etc/nginx and the php-fpm pools to
# /var/backups/pagepotter/. If php-fpm, nginx or certbot fails, it puts the old settings
# back, so sites already running on this server are never left broken. Running it again
# is safe.
# =============================================================================
set -uo pipefail
export PATH="/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
umask 022

VERSION="0.1.0"
SRC_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
CODE_DIR="/opt/pagepotter"
STATE_DIR="/var/lib/pagepotter"
CONF_DIR="/etc/pagepotter"
CONF_FILE="$CONF_DIR/pagepotter.conf"
BACKUP_DIR="/var/backups/pagepotter"
ACME_ROOT="/var/www/pagepotter-acme"
LE_DIR="/etc/letsencrypt"
DEFAULT_OWNER="pagepotter"        # owns the site files when the folder is new; the editor runs as the owner
SITE_PHP_USER="pagepotter-site"   # the learner's PHP runs as this user, which can't write anywhere
EDITOR_SOCK="/run/php/pagepotter-editor.sock"
SITE_SOCK="/run/php/pagepotter-site.sock"
EDITOR_TMP="/var/lib/php/pagepotter-editor-tmp"
SITE_TMP="/var/lib/php/pagepotter-site-tmp"
NGX_AVAIL="/etc/nginx/sites-available"
NGX_ENABLED="/etc/nginx/sites-enabled"
NGX_SITE="$NGX_AVAIL/pagepotter-site"
NGX_EDITOR="$NGX_AVAIL/pagepotter-editor"
NGX_SSL="/etc/nginx/snippets/pagepotter-ssl.conf"
RENEW_HOOK="$LE_DIR/renewal-hooks/deploy/pagepotter-reload-nginx.sh"
UPDATE_CMD="/usr/local/sbin/pagepotter-update"
KEEP_BACKUPS=20
PHP_EXTRAS_LIST="mbstring gd curl xml zip sqlite3"   # what most beginner PHP tutorials expect

if [ -t 1 ]; then B=$'\e[1m'; G=$'\e[32m'; Y=$'\e[33m'; R=$'\e[31m'; N=$'\e[0m'; else B=; G=; Y=; R=; N=; fi
step() { echo; echo "${B}== $* ==${N}"; }
say()  { echo "   $*"; }
ok()   { echo "   ${G}✓${N} $*"; }
warn() { echo "   ${Y}!${N} $*" >&2; }
die()  { echo "${R}ERROR:${N} $*" >&2; exit 1; }
ask() {      # ask "Question" "default" -> prints the answer
    local a=""
    read -r -p "   $1${2:+ [$2]}: " a || true
    echo "${a:-${2:-}}"
}
ask_yn() {   # ask_yn "Question?" Y|N -> exit status 0 for yes
    local a="" hint="[Y/n]"; [ "${2:-Y}" = N ] && hint="[y/N]"
    read -r -p "   $1 $hint: " a || true
    a="${a:-${2:-Y}}"; [[ "$a" =~ ^[Yy] ]]
}
yn() { [ "$1" = yes ] && echo Y || echo N; }

MODE="install"
case "${1:-}" in
    "") ;;
    --update) MODE="update" ;;
    --password) MODE="password" ;;
    --uninstall) MODE="uninstall" ;;
    -h|--help) sed -n '2,23p' "$0"; exit 0 ;;
    *) die "unknown option: $1 (try --help)" ;;
esac

[ "$(id -u)" -eq 0 ] || die "run it as root: sudo bash $0"
# --update asks nothing, so it can run without a terminal.
[ "$MODE" = update ] || [ -t 0 ] || die "this script asks questions; run it in a terminal"

# Answers from the last run (written by this script, values checked before saving).
SITE_DOMAIN=""; EDITOR_DOMAIN=""; SITE_ROOT=""; OWNER=""; PHP="yes"; PHP_EXTRAS=""; INDEXABLE="no"; EXISTING_SITE="no"
# shellcheck disable=SC1090
[ -r "$CONF_FILE" ] && . "$CONF_FILE"

# --- helpers -------------------------------------------------------------------------------
valid_domain() { [[ "$1" =~ ^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$ ]]; }
valid_root() {
    [[ "$1" =~ ^/[A-Za-z0-9._/-]+$ ]] || return 1
    case "${1%/}" in /|/etc|/usr|/var|/root|/home|/opt|/bin|/sbin|/lib|/boot|/dev|/proc|/sys|/run|/tmp|/var/www|/srv) return 1 ;; esac
    return 0
}
serves_domain() {   # serves_domain FILE DOMAIN: is DOMAIN in one of FILE's server_name lines?
    awk -v d="$2" '{gsub(/;/, " ")} $1 == "server_name" {for (i = 2; i <= NF; i++) if ($i == d) f = 1} END {exit !f}' "$1" 2>/dev/null
}
other_config_for() {  # prints an nginx file (not ours) that already serves the domain
    local f
    for f in "$NGX_ENABLED"/* /etc/nginx/conf.d/*.conf; do
        [ -e "$f" ] || continue
        case "$(basename "$f")" in pagepotter-*) continue ;; esac
        if serves_domain "$f" "$1"; then readlink -f "$f"; return 0; fi
    done
    return 1
}
php_version() {   # newest PHP with php-fpm installed, e.g. 8.3
    find /etc/php -mindepth 2 -maxdepth 2 -name fpm -type d 2>/dev/null | sed 's|/fpm$||; s|.*/||' | sort -V | tail -n 1
}
wait_socket() { local _; for _ in $(seq 1 40); do [ -S "$1" ] && return 0; sleep 0.25; done; return 1; }

# --- login --------------------------------------------------------------------------------
NEW_USER=""; NEW_PASS=""
ask_login() {
    local u p p2
    u="$(ask "Editor username" "learner")"
    [[ "$u" =~ ^[A-Za-z0-9._-]{1,32}$ ]] || die "username may only have letters, digits, . _ -"
    while :; do
        read -r -s -p "   Editor password (8+ characters): " p; echo
        [ "${#p}" -ge 8 ] || { warn "too short"; continue; }
        read -r -s -p "   Same password again: " p2; echo
        [ "$p" = "$p2" ] && break
        warn "they don't match, try again"
    done
    NEW_USER="$u"; NEW_PASS="$p"
}
write_login() {   # login.json: username, bcrypt hash, and a fresh secret that signs the login cookie
    command -v php >/dev/null || die "the php command is missing"
    install -d -o "$OWNER" -g "$(id -gn "$OWNER")" -m 700 "$STATE_DIR" || die "could not make $STATE_DIR"
    local tmp
    tmp="$(mktemp)"
    # The password goes in on stdin, so it never shows up in the process list.
    # shellcheck disable=SC2016
    printf '%s\n%s' "$NEW_USER" "$NEW_PASS" | php -r '
        [$user, $pass] = explode("\n", stream_get_contents(STDIN), 2);
        echo json_encode(["user" => $user, "hash" => password_hash($pass, PASSWORD_DEFAULT),
                          "secret" => bin2hex(random_bytes(32))], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";' > "$tmp"
    [ -s "$tmp" ] || { rm -f "$tmp"; die "php could not hash the password"; }
    install -o "$OWNER" -g "$(id -gn "$OWNER")" -m 600 "$tmp" "$STATE_DIR/login.json" || { rm -f "$tmp"; die "could not save the login"; }
    rm -f "$tmp"
    ok "editor login saved for \"$NEW_USER\" (any browser that was logged in has to log in again)"
}

if [ "$MODE" = password ]; then
    { [ -n "$OWNER" ] && [ -d "$STATE_DIR" ]; } || die "pagepotter isn't set up on this server yet; run: sudo bash $0"
    step "Editor login"
    ask_login
    write_login
    exit 0
fi

# --- backup and rollback ------------------------------------------------------------------
BACKUP=""
NEW_FILES=()
backup_configs() {
    local php_dirs
    mkdir -p "$BACKUP_DIR"; chmod 700 "$BACKUP_DIR"
    BACKUP="$BACKUP_DIR/before-$(date +%Y%m%d-%H%M%S).tar.gz"
    php_dirs="$(find /etc/php -mindepth 3 -maxdepth 3 -path '*/fpm/pool.d' 2>/dev/null | sed 's|^/||' | tr '\n' ' ')"
    # shellcheck disable=SC2086
    tar -czf "$BACKUP" -C / etc/nginx $php_dirs 2>/dev/null || die "could not write the backup $BACKUP"
    ok "nginx and php-fpm settings saved to $BACKUP"
    # Every update makes one; keep the newest few.
    find "$BACKUP_DIR" -maxdepth 1 -name 'before-*.tar.gz' -printf '%f\n' | sort -r | tail -n +$((KEEP_BACKUPS + 1)) \
        | while read -r old; do rm -f "$BACKUP_DIR/$old"; done
}
rollback() {
    warn "putting the previous nginx and php-fpm settings back"
    local f
    for f in "${NEW_FILES[@]}"; do rm -f "$f"; done
    tar -xzf "$BACKUP" -C / && ok "restored from $BACKUP"
    [ -n "${FPM:-}" ] && { systemctl reload "$FPM" 2>/dev/null || systemctl restart "$FPM" || true; }
    if nginx -t >/dev/null 2>&1; then systemctl reload nginx; else warn "nginx still rejects its config: check 'nginx -t'"; fi
    die "nginx and php-fpm are back to how they were. The messages above say what went wrong."
}
reload_fpm() {
    "php-fpm$PHPV" -t >/tmp/pagepotter-fpm-test.log 2>&1 || { cat /tmp/pagepotter-fpm-test.log >&2; rollback; }
    systemctl reload "$FPM" || rollback
}
reload_nginx() {
    nginx -t >/tmp/pagepotter-nginx-test.log 2>&1 || { cat /tmp/pagepotter-nginx-test.log >&2; rollback; }
    systemctl reload nginx || rollback
}

# --- uninstall ----------------------------------------------------------------------------
if [ "$MODE" = uninstall ]; then
    step "Removing pagepotter"
    ask_yn "Remove the editor${EDITOR_DOMAIN:+ at https://$EDITOR_DOMAIN}? The site's files stay." N || exit 0
    remove_site="no"
    if [ -e "$NGX_SITE" ] && ask_yn "Also stop serving the site${SITE_DOMAIN:+ https://$SITE_DOMAIN} (its files stay in ${SITE_ROOT:-the site folder})?" N; then
        remove_site="yes"
    fi
    PHPV="$(php_version)"; FPM="php$PHPV-fpm"
    backup_configs
    rm -f "$NGX_ENABLED/pagepotter-editor" "$NGX_EDITOR" "/etc/php/$PHPV/fpm/pool.d/pagepotter-editor.conf"
    if [ "$remove_site" = yes ]; then
        rm -f "$NGX_ENABLED/pagepotter-site" "$NGX_SITE" "/etc/php/$PHPV/fpm/pool.d/pagepotter-site.conf" "$NGX_SSL"
    fi
    [ -n "$PHPV" ] && reload_fpm
    reload_nginx
    rm -rf "$CODE_DIR" "$STATE_DIR" "$EDITOR_TMP" "$UPDATE_CMD"
    [ "$remove_site" = yes ] && rm -rf "$SITE_TMP" "$CONF_DIR" "$RENEW_HOOK"
    if [ "$remove_site" = yes ]; then ok "the editor is removed and the site is no longer served"; else ok "the editor is removed; the site is still served"; fi
    say "Left in place: the site's files, the Let's Encrypt certificates (certbot delete --cert-name <domain>),"
    say "the users $DEFAULT_OWNER / $SITE_PHP_USER if they were created (userdel <name>), and nginx, PHP and certbot themselves."
    exit 0
fi

# =============================================================================
# set up / change
# =============================================================================
echo "${B}pagepotter $VERSION setup${N}"
[ -f "$SRC_DIR/editor/index.php" ] || die "run this from the pagepotter folder (editor/index.php is missing next to setup.sh)"

step "Checking the server"
os_id=""; os_ver=""
if [ -r /etc/os-release ]; then
    os_id="$(sed -n 's/^ID=//p' /etc/os-release | tr -d '"')"
    os_ver="$(sed -n 's/^VERSION_ID=//p' /etc/os-release | tr -d '"')"
fi
case "$os_id $os_ver" in
    "ubuntu 24.04"|"ubuntu 26.04"|"debian 12"|"debian 13") ok "$os_id $os_ver" ;;
    *) warn "this is ${os_id:-an unknown system} ${os_ver}; pagepotter is tested on Ubuntu 24.04/26.04 and Debian 12/13"
       [ "$MODE" = update ] || ask_yn "Try anyway?" N || exit 0 ;;
esac
command -v apt-get >/dev/null || die "apt-get is missing; pagepotter needs a Debian or Ubuntu server"
mem_mb="$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo)"
[ "${mem_mb:-0}" -ge 400 ] || warn "only ${mem_mb} MB of memory; things may be slow"
ok "${mem_mb} MB memory, $(df -h / | awk 'NR==2 {print $4}') free disk"

if [ "$MODE" = update ]; then
    # No questions: the answers from the last run, checked against what is on the server now.
    step "Settings from the last run"
    { [ -n "$SITE_DOMAIN" ] && [ -n "$EDITOR_DOMAIN" ] && [ -n "$SITE_ROOT" ]; } || die "no earlier answers in $CONF_FILE; set up first: sudo bash $0"
    { valid_domain "$SITE_DOMAIN" && valid_domain "$EDITOR_DOMAIN" && valid_root "$SITE_ROOT"; } || die "$CONF_FILE looks damaged; run: sudo bash $0"
    [ -d "$SITE_ROOT" ] || die "the site folder $SITE_ROOT is missing; run: sudo bash $0"
    [ -s "$STATE_DIR/login.json" ] || die "there is no editor login yet; run: sudo bash $0 --password"
    if f="$(other_config_for "$EDITOR_DOMAIN")"; then die "nginx now also serves $EDITOR_DOMAIN in $f; run: sudo bash $0"; fi
    if other_config_for "$SITE_DOMAIN" >/dev/null; then now_existing="yes"; else now_existing="no"; fi
    [ "$now_existing" = "$EXISTING_SITE" ] || die "whether another nginx file serves $SITE_DOMAIN has changed since the last run; run: sudo bash $0"
    domains_needing_certs=("$EDITOR_DOMAIN"); [ "$EXISTING_SITE" = no ] && domains_needing_certs+=("$SITE_DOMAIN")
    for d in "${domains_needing_certs[@]}"; do
        [ -f "$LE_DIR/live/$d/fullchain.pem" ] || die "there is no certificate for $d; run: sudo bash $0"
    done
    le_register=""; NEW_PASS=""
    ok "website https://$SITE_DOMAIN -> $SITE_ROOT$([ "$EXISTING_SITE" = yes ] && echo ' (existing nginx site, left as is)')"
    ok "editor https://$EDITOR_DOMAIN"
else
    step "Questions"
    say "Press Enter to keep the value in [brackets]."
    while :; do
        SITE_DOMAIN="$(ask "Domain for the website (example.com)" "$SITE_DOMAIN")"; SITE_DOMAIN="${SITE_DOMAIN,,}"
        valid_domain "$SITE_DOMAIN" && break; warn "that doesn't look like a domain name"
    done
    while :; do
        EDITOR_DOMAIN="$(ask "Domain for the editor (a different one, e.g. edit.example.com)" "$EDITOR_DOMAIN")"; EDITOR_DOMAIN="${EDITOR_DOMAIN,,}"
        if ! valid_domain "$EDITOR_DOMAIN"; then warn "that doesn't look like a domain name"
        elif [ "$EDITOR_DOMAIN" = "$SITE_DOMAIN" ]; then warn "the editor needs its own domain (a free subdomain from DuckDNS works)"
        else break; fi
    done
    while :; do
        SITE_ROOT="$(ask "Folder for the website's files" "${SITE_ROOT:-/var/www/$SITE_DOMAIN}")"; SITE_ROOT="${SITE_ROOT%/}"
        valid_root "$SITE_ROOT" && break; warn "pick a folder of its own, like /var/www/$SITE_DOMAIN"
    done
    if ask_yn "Run PHP on the site?" "$(yn "$PHP")"; then PHP="yes"; else PHP="no"; fi
    if [ "$PHP" = yes ]; then
        say "Most PHP tutorials expect a few extensions that php-fpm leaves out: ${PHP_EXTRAS_LIST// /, }."
        if ask_yn "Install them?" "$(yn "${PHP_EXTRAS:-yes}")"; then PHP_EXTRAS="yes"; else PHP_EXTRAS="no"; fi
    fi
    if ask_yn "Should search engines be able to find the site?" "$(yn "$INDEXABLE")"; then INDEXABLE="yes"; else INDEXABLE="no"; fi

    if f="$(other_config_for "$EDITOR_DOMAIN")"; then die "nginx already serves $EDITOR_DOMAIN in $f; pick another domain for the editor"; fi
    if f="$(other_config_for "$SITE_DOMAIN")"; then
        EXISTING_SITE="yes"
        warn "nginx already serves $SITE_DOMAIN in $f."
        say "pagepotter will leave that site's nginx settings alone and only add the editor for $SITE_ROOT."
        say "The PHP and search-engine answers then don't apply; docs/setup.md explains what to add by hand."
        ask_yn "Continue that way?" Y || exit 0
    else
        EXISTING_SITE="no"
    fi

    # DNS: certificates only work when both names point here.
    my_ips=" $(hostname -I 2>/dev/null) "
    public_ip=""
    dns_ok() {   # dns_ok DOMAIN
        local ips ip
        ips="$(getent ahostsv4 "$1" 2>/dev/null | awk '{print $1}' | sort -u | tr '\n' ' ')"
        for ip in $ips; do case "$my_ips" in *" $ip "*) return 0 ;; esac; done
        # Behind NAT (some clouds) the public address isn't on any interface: ask once.
        [ -n "$public_ip" ] || public_ip="$(curl -4 -s --max-time 8 https://api.ipify.org 2>/dev/null || true)"
        for ip in $ips; do [ "$ip" = "$public_ip" ] && return 0; done
        warn "$1 points to '${ips% }', not this server (${public_ip:-$(hostname -I | awk '{print $1}')})"
        return 1
    }
    domains_needing_certs=("$EDITOR_DOMAIN"); [ "$EXISTING_SITE" = no ] && domains_needing_certs+=("$SITE_DOMAIN")
    dns_good="yes"
    for d in "${domains_needing_certs[@]}"; do if dns_ok "$d"; then ok "$d points to this server"; else dns_good="no"; fi; done
    if [ "$dns_good" = no ]; then
        say "Set the address of each name at your DNS provider, wait a few minutes, then run this again."
        ask_yn "Continue anyway (getting certificates will fail if DNS is wrong)?" N || exit 0
    fi

    if [ -s "$STATE_DIR/login.json" ] && ask_yn "Keep the existing editor login?" Y; then
        ok "keeping the existing login"
    else
        step "Editor login (what the learner types to open the editor)"
        ask_login
    fi

    # Let's Encrypt wants an account once per server.
    le_register=""
    if ! compgen -G "$LE_DIR/accounts/*/directory/*" >/dev/null 2>&1; then
        step "Let's Encrypt"
        say "Certificates come from Let's Encrypt. Their terms: https://letsencrypt.org/repository/"
        ask_yn "Do you agree to the Let's Encrypt Subscriber Agreement?" Y || die "certificates are needed for the editor's login; stopping here"
        while :; do
            le_email="$(ask "Email for certificate expiry warnings (optional, Enter to skip)" "")"
            [ -z "$le_email" ] || [[ "$le_email" =~ ^[^[:space:]@]+@[^[:space:]@]+\.[^[:space:]@]+$ ]] && break
            warn "that doesn't look like an email address"
        done
        if [ -n "$le_email" ]; then le_register="--email $le_email"; else le_register="--register-unsafely-without-email"; fi
    fi

    echo
    say "${B}Summary${N}"
    say "  website:  https://$SITE_DOMAIN  ->  $SITE_ROOT$([ "$EXISTING_SITE" = yes ] && echo '  (existing nginx site, left as is)')"
    say "  editor:   https://$EDITOR_DOMAIN"
    [ "$EXISTING_SITE" = no ] && say "  PHP: $PHP    search engines: $([ "$INDEXABLE" = yes ] && echo 'may find the site' || echo 'kept out')"
    [ "$PHP" = yes ] && say "  PHP extensions ($PHP_EXTRAS_LIST): $([ "$PHP_EXTRAS" = yes ] && echo 'install' || echo 'skip')"
    ask_yn "Go ahead?" Y || exit 0
fi

# --- packages -------------------------------------------------------------------------------
step "Packages"
need=()
for c in nginx certbot curl openssl; do command -v "$c" >/dev/null || need+=("$c"); done
command -v php >/dev/null || need+=("php-cli")
[ -n "$(php_version)" ] || need+=("php-fpm")
if [ "${#need[@]}" -gt 0 ]; then
    say "installing: ${need[*]}"
    DEBIAN_FRONTEND=noninteractive apt-get update -qq || die "apt-get update failed"
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "${need[@]}" || die "installing ${need[*]} failed"
fi
PHPV="$(php_version)"; [ -n "$PHPV" ] || die "php-fpm is installed but its folder under /etc/php wasn't found"
FPM="php$PHPV-fpm"; POOL_DIR="/etc/php/$PHPV/fpm/pool.d"
systemctl enable --now nginx "$FPM" >/dev/null 2>&1 || die "could not start nginx and $FPM"
ok "nginx $(nginx -v 2>&1 | sed 's|.*/||'), PHP $PHPV, certbot $(certbot --version 2>&1 | awk '{print $2}')"
# Extensions are for every PHP on the server, so a failure here only warns.
if [ "$PHP" = yes ] && [ "$PHP_EXTRAS" = yes ]; then
    ext_need=()
    for e in $PHP_EXTRAS_LIST; do
        dpkg-query -W -f='${Status}' "php$PHPV-$e" 2>/dev/null | grep -q 'ok installed' || ext_need+=("php$PHPV-$e")
    done
    if [ "${#ext_need[@]}" -eq 0 ]; then
        ok "PHP extensions: $PHP_EXTRAS_LIST"
    else
        say "installing PHP extensions: ${ext_need[*]}"
        if { DEBIAN_FRONTEND=noninteractive apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "${ext_need[@]}"; } >/tmp/pagepotter-apt.log 2>&1; then
            ok "PHP extensions: $PHP_EXTRAS_LIST"
        else
            tail -n 5 /tmp/pagepotter-apt.log >&2
            warn "installing ${ext_need[*]} failed; the site works without them (try: apt-get install ${ext_need[*]})"
        fi
    fi
fi

step "Backup"
backup_configs

# --- users and folders ----------------------------------------------------------------------
step "Users and folders"
new_site_folder="no"
if [ -d "$SITE_ROOT" ]; then
    OWNER="$(stat -c %U "$SITE_ROOT")"
    if [ "$OWNER" = root ]; then
        [ "$MODE" = update ] && die "$SITE_ROOT now belongs to root, and the editor must not run as root; run: sudo bash $0"
        say "$SITE_ROOT belongs to root, and the editor must not run as root."
        ask_yn "Hand the folder to a new user '$DEFAULT_OWNER' (chown -R)?" Y || die "stopping; chown the folder to an ordinary user and run this again"
        OWNER="$DEFAULT_OWNER"
    fi
else
    OWNER="$DEFAULT_OWNER"; new_site_folder="yes"
fi
if ! id "$OWNER" >/dev/null 2>&1; then
    useradd --system --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$OWNER" || die "could not create user $OWNER"
    ok "created user $OWNER (no login) to own the site files"
fi
OWNER_GROUP="$(id -gn "$OWNER")"
if [ "$new_site_folder" = yes ]; then
    install -d -o "$OWNER" -g "$OWNER_GROUP" -m 755 "$SITE_ROOT" || die "could not make $SITE_ROOT"
    printf '<!doctype html>\n<html>\n<head>\n<meta charset="utf-8">\n<title>Hello</title>\n</head>\n<body>\n<h1>Hello!</h1>\n<p>Change this page at https://%s</p>\n</body>\n</html>\n' \
        "$EDITOR_DOMAIN" > "$SITE_ROOT/index.html"
    chown "$OWNER:$OWNER_GROUP" "$SITE_ROOT/index.html"; chmod 644 "$SITE_ROOT/index.html"
    ok "made $SITE_ROOT with a first index.html"
elif [ "$(stat -c %U "$SITE_ROOT")" != "$OWNER" ]; then
    chown -R "$OWNER:$OWNER_GROUP" "$SITE_ROOT" || die "could not chown $SITE_ROOT"
    ok "$SITE_ROOT now belongs to $OWNER"
else
    ok "$SITE_ROOT (owner $OWNER, which the editor runs as)"
fi
if [ "$PHP" = yes ] && [ "$EXISTING_SITE" = no ] && ! id "$SITE_PHP_USER" >/dev/null 2>&1; then
    useradd --system --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$SITE_PHP_USER" || die "could not create user $SITE_PHP_USER"
    ok "created user $SITE_PHP_USER (no login) for the site's PHP"
fi
install -d -o "$OWNER" -g "$OWNER_GROUP" -m 700 "$STATE_DIR" "$EDITOR_TMP" || die "could not make $STATE_DIR"
install -d -o root -g root -m 755 "$CODE_DIR" "$ACME_ROOT" "$CONF_DIR" || die "could not make $CODE_DIR"
[ "$PHP" = yes ] && [ "$EXISTING_SITE" = no ] && { install -d -o "$SITE_PHP_USER" -g "$SITE_PHP_USER" -m 700 "$SITE_TMP" || die "could not make $SITE_TMP"; }

# --- the editor -----------------------------------------------------------------------------
step "Editor"
rm -rf "$CODE_DIR/editor.new"
cp -r "$SRC_DIR/editor" "$CODE_DIR/editor.new" || die "could not copy the editor to $CODE_DIR"
chown -R root:root "$CODE_DIR/editor.new"
find "$CODE_DIR/editor.new" -type d -exec chmod 755 {} + ; find "$CODE_DIR/editor.new" -type f -exec chmod 644 {} +
rm -rf "$CODE_DIR/editor.old"; [ -d "$CODE_DIR/editor" ] && mv "$CODE_DIR/editor" "$CODE_DIR/editor.old"
mv "$CODE_DIR/editor.new" "$CODE_DIR/editor" && rm -rf "$CODE_DIR/editor.old"
ok "editor $VERSION installed in $CODE_DIR/editor"
[ -n "$NEW_PASS" ] && write_login

# A git clone can update itself: pagepotter-update pulls, then runs this script with --update.
if [ -d "$SRC_DIR/.git" ]; then
    command -v git >/dev/null || { DEBIAN_FRONTEND=noninteractive apt-get install -y -qq git || die "installing git failed"; }
    cat > "$UPDATE_CMD" <<EOF
#!/bin/sh
# pagepotter-update (written by pagepotter's setup.sh): get the newest pagepotter with
# git and apply it with the answers from the last run. Run it as root.
SRC="$SRC_DIR"
EOF
    cat >> "$UPDATE_CMD" <<'EOF'
[ "$(id -u)" -eq 0 ] || { echo "run it as root: sudo pagepotter-update" >&2; exit 1; }
[ -f "$SRC/setup.sh" ] && [ -d "$SRC/.git" ] || { echo "$SRC is gone; clone pagepotter again and run setup.sh there" >&2; exit 1; }
# Run git as the clone's owner, so root never writes into someone else's folder.
owner="$(stat -c %U "$SRC")"
g() {
    if [ "$owner" = root ]; then git -C "$SRC" "$@"
    else runuser -u "$owner" -- env HOME="$(getent passwd "$owner" | cut -d: -f6)" git -C "$SRC" "$@"; fi
}
before="$(g rev-parse --short HEAD)" || exit 1
g pull --ff-only --quiet || { echo "git pull failed in $SRC (changed files there? see 'git status')" >&2; exit 1; }
after="$(g rev-parse --short HEAD)"
if [ "$before" = "$after" ]; then
    echo "Already the newest version ($after). Applying it again."
else
    echo "Updated $before -> $after:"
    g --no-pager log --oneline --no-decorate "$before..$after"
fi
exec bash "$SRC/setup.sh" --update
EOF
    chmod 755 "$UPDATE_CMD"
    ok "update later with: sudo pagepotter-update"
fi

# --- php-fpm pools ---------------------------------------------------------------------------
step "PHP"
DISABLED="exec,passthru,shell_exec,system,proc_open,popen,pcntl_exec,dl"
for old in "$POOL_DIR"/pagepotter-*.conf; do [ -e "$old" ] && rm -f "$old"; done
NEW_FILES+=("$POOL_DIR/pagepotter-editor.conf")
cat > "$POOL_DIR/pagepotter-editor.conf" <<EOF
; pagepotter editor (written by setup.sh). Runs as $OWNER, the owner of the site files,
; and can only touch the site folder, the editor and its own state.
[pagepotter-editor]
user = $OWNER
group = $OWNER_GROUP
listen = $EDITOR_SOCK
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = ondemand
pm.max_children = 2
pm.process_idle_timeout = 30s
pm.max_requests = 200
request_terminate_timeout = 120s
php_admin_value[open_basedir] = $SITE_ROOT:$CODE_DIR/editor:$STATE_DIR:$EDITOR_TMP
php_admin_value[upload_tmp_dir] = $EDITOR_TMP
php_admin_value[sys_temp_dir] = $EDITOR_TMP
php_admin_value[disable_functions] = $DISABLED
php_admin_value[upload_max_filesize] = 50M
php_admin_value[post_max_size] = 55M
php_admin_value[max_file_uploads] = 50
php_admin_value[memory_limit] = 128M
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = on
EOF
if [ "$PHP" = yes ] && [ "$EXISTING_SITE" = no ]; then
    NEW_FILES+=("$POOL_DIR/pagepotter-site.conf")
    cat > "$POOL_DIR/pagepotter-site.conf" <<EOF
; PHP for https://$SITE_DOMAIN (written by pagepotter setup.sh). Runs as $SITE_PHP_USER,
; which can read the site but not change it, and only inside $SITE_ROOT.
[pagepotter-site]
user = $SITE_PHP_USER
group = $SITE_PHP_USER
listen = $SITE_SOCK
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = ondemand
pm.max_children = 4
pm.process_idle_timeout = 30s
pm.max_requests = 300
request_terminate_timeout = 60s
php_admin_value[open_basedir] = $SITE_ROOT:$SITE_TMP:/var/lib/php/sessions
php_admin_value[upload_tmp_dir] = $SITE_TMP
php_admin_value[sys_temp_dir] = $SITE_TMP
php_admin_value[disable_functions] = $DISABLED
php_admin_value[upload_max_filesize] = 50M
php_admin_value[post_max_size] = 50M
php_admin_value[memory_limit] = 64M
php_admin_value[max_execution_time] = 30
php_admin_flag[allow_url_include] = off
; show mistakes on the page while learning (32767 = E_ALL)
php_flag[display_errors] = on
php_value[error_reporting] = 32767
EOF
fi
reload_fpm
wait_socket "$EDITOR_SOCK" || { warn "php-fpm didn't open $EDITOR_SOCK"; rollback; }
if [ "$PHP" = yes ] && [ "$EXISTING_SITE" = no ]; then wait_socket "$SITE_SOCK" || { warn "php-fpm didn't open $SITE_SOCK"; rollback; }; fi
ok "php-fpm pools running (they start PHP only when it's used)"

# --- nginx ------------------------------------------------------------------------------------
step "nginx and certificates"
http_block() {   # http_block DOMAIN: answers Let's Encrypt, sends everyone else to https
    cat <<EOF
server {
    listen 80;
    listen [::]:80;
    server_name $1;

    location ^~ /.well-known/acme-challenge/ {
        root $ACME_ROOT;
        default_type text/plain;
    }
    location / {
        return 301 https://\$host\$request_uri;
    }
}
EOF
}
tls_lines() {    # tls_lines DOMAIN
    cat <<EOF
    ssl_certificate $LE_DIR/live/$1/fullchain.pem;
    ssl_certificate_key $LE_DIR/live/$1/privkey.pem;
    include $NGX_SSL;
EOF
}
site_https_block() {
    local index="index.html index.htm"; [ "$PHP" = yes ] && index="index.php index.html index.htm"
    cat <<EOF

server {
    listen 443 ssl;
    listen [::]:443 ssl;
    server_name $SITE_DOMAIN;
$(tls_lines "$SITE_DOMAIN")

    root $SITE_ROOT;
    index $index;
    client_max_body_size 50m;

    # Browsers check for a newer copy every time, so a saved change shows on reload.
    add_header Cache-Control "no-cache" always;
EOF
    [ "$INDEXABLE" = yes ] || cat <<EOF
    # Keep search engines out (setup.sh asks; run it again to change this).
    add_header X-Robots-Tag "noindex, nofollow" always;
EOF
    cat <<EOF

    location / {
        try_files \$uri \$uri/ =404;
    }
EOF
    [ "$PHP" = yes ] && cat <<EOF
    location ~ \.php$ {
        try_files \$fastcgi_script_name =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        fastcgi_pass unix:$SITE_SOCK;
        fastcgi_read_timeout 60s;
    }
EOF
    cat <<EOF
    # No dotfiles (.git, .env, ...), except what Let's Encrypt needs.
    location ~ /\.(?!well-known) {
        deny all;
    }
}
EOF
}
editor_https_block() {
    cat <<EOF

server {
    listen 443 ssl;
    listen [::]:443 ssl;
    server_name $EDITOR_DOMAIN;
$(tls_lines "$EDITOR_DOMAIN")

    client_max_body_size 55m;
    gzip_types text/css text/javascript application/javascript application/json;
    gzip_vary on;

    # The editor never shows up in search results.
    location = /robots.txt {
        default_type text/plain;
        add_header X-Robots-Tag "noindex, nofollow" always;
        return 200 "User-agent: *\nDisallow: /\n";
    }
    # The bundled code editor libraries: versioned folders, so browsers keep them for a year.
    location ^~ /assets/ {
        alias $CODE_DIR/editor/assets/;
        add_header Cache-Control "public, max-age=31536000, immutable" always;
        add_header X-Robots-Tag "noindex, nofollow" always;
        access_log off;
    }
    # Everything else is the editor, which shows its login page until the browser is logged in.
    location / {
        add_header Strict-Transport-Security "max-age=15552000" always;
        add_header X-Robots-Tag "noindex, nofollow" always;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $CODE_DIR/editor/index.php;
        fastcgi_pass unix:$EDITOR_SOCK;
        fastcgi_read_timeout 120s;
    }
}
EOF
}

if [ ! -f "$NGX_SSL" ]; then
    NEW_FILES+=("$NGX_SSL")
    cat > "$NGX_SSL" <<EOF
# TLS settings for pagepotter's sites (written by setup.sh).
ssl_protocols TLSv1.2 TLSv1.3;
ssl_prefer_server_ciphers off;
ssl_session_cache shared:pagepotter_tls:10m;
ssl_session_timeout 1d;
ssl_session_tickets off;
EOF
fi

# Step 1: plain http for any name still without a certificate, so Let's Encrypt can check it.
missing=()
for d in "${domains_needing_certs[@]}"; do [ -f "$LE_DIR/live/$d/fullchain.pem" ] || missing+=("$d"); done
if [ "${#missing[@]}" -gt 0 ]; then
    for d in "${missing[@]}"; do
        if [ "$d" = "$EDITOR_DOMAIN" ]; then f="$NGX_EDITOR"; l="$NGX_ENABLED/pagepotter-editor"; else f="$NGX_SITE"; l="$NGX_ENABLED/pagepotter-site"; fi
        NEW_FILES+=("$f" "$l")
        http_block "$d" > "$f"; ln -sf "$f" "$l"
    done
    reload_nginx
    if [ -n "$le_register" ]; then
        # shellcheck disable=SC2086
        certbot register --agree-tos --non-interactive $le_register >/dev/null 2>&1 || { warn "registering with Let's Encrypt failed"; rollback; }
        ok "registered with Let's Encrypt"
    fi
    for d in "${missing[@]}"; do
        say "asking Let's Encrypt for a certificate for $d…"
        if certbot certonly --webroot -w "$ACME_ROOT" -d "$d" --non-interactive --keep-until-expiring >/tmp/pagepotter-certbot.log 2>&1; then
            ok "certificate for $d"
        else
            tail -n 15 /tmp/pagepotter-certbot.log >&2
            warn "certbot couldn't get a certificate for $d (is its DNS right, and port 80 open?)"
            rollback
        fi
    done
fi
mkdir -p "$(dirname "$RENEW_HOOK")"
printf '#!/bin/sh\n# pagepotter: load renewed certificates\nsystemctl reload nginx\n' > "$RENEW_HOOK"; chmod 755 "$RENEW_HOOK"

# Step 2: the full sites.
NEW_FILES+=("$NGX_EDITOR" "$NGX_ENABLED/pagepotter-editor")
{ http_block "$EDITOR_DOMAIN"; editor_https_block; } > "$NGX_EDITOR"
ln -sf "$NGX_EDITOR" "$NGX_ENABLED/pagepotter-editor"
if [ "$EXISTING_SITE" = no ]; then
    NEW_FILES+=("$NGX_SITE" "$NGX_ENABLED/pagepotter-site")
    { http_block "$SITE_DOMAIN"; site_https_block; } > "$NGX_SITE"
    ln -sf "$NGX_SITE" "$NGX_ENABLED/pagepotter-site"
else
    rm -f "$NGX_ENABLED/pagepotter-site" "$NGX_SITE"
fi
reload_nginx
ok "nginx serves the editor$([ "$EXISTING_SITE" = no ] && echo ' and the site')"

# Only now point the editor at the (possibly new) site folder: if anything above failed,
# the rollback left the old settings, and the old config.json still matches them.
printf '{\n    "site_root": "%s",\n    "site_url": "https://%s"\n}\n' "$SITE_ROOT" "$SITE_DOMAIN" > "$STATE_DIR/config.json"
chown "$OWNER:$OWNER_GROUP" "$STATE_DIR/config.json"; chmod 600 "$STATE_DIR/config.json"

cat > "$CONF_FILE" <<EOF
# pagepotter setup answers (written by setup.sh; run it again to change them)
SITE_DOMAIN="$SITE_DOMAIN"
EDITOR_DOMAIN="$EDITOR_DOMAIN"
SITE_ROOT="$SITE_ROOT"
OWNER="$OWNER"
PHP="$PHP"
PHP_EXTRAS="$PHP_EXTRAS"
INDEXABLE="$INDEXABLE"
EXISTING_SITE="$EXISTING_SITE"
EOF

# --- checks ------------------------------------------------------------------------------------
step "Checking it works"
fail=0
https() { curl -sk --max-time 15 --resolve "$1:443:127.0.0.1" "${@:2}"; }
# "systemctl reload nginx" returns before the new workers take over. Until then the old
# ones either don't know the editor's name (curl gives 000) or still answer it with an
# older config (another editor, a password popup). Wait for the editor's own robots.txt.
for _ in $(seq 1 30); do
    case "$(https "$EDITOR_DOMAIN" "https://$EDITOR_DOMAIN/robots.txt")" in *"Disallow: /"*) break ;; esac
    sleep 0.5
done
code="$(https "$EDITOR_DOMAIN" -o /dev/null -w '%{http_code}' -H 'X-Editor: 1' "https://$EDITOR_DOMAIN/?api=tree")"
if [ "$code" = 401 ]; then ok "the editor refuses file access without logging in"; else warn "editor without login gave $code, expected 401"; fail=1; fi
page="$(https "$EDITOR_DOMAIN" "https://$EDITOR_DOMAIN/")"
case "$page" in *'name="pass"'*) ok "login page shows" ;; *) warn "login page didn't show: ${page:0:200}"; fail=1 ;; esac
code="$(https "$EDITOR_DOMAIN" -o /dev/null -w '%{http_code}' "https://$EDITOR_DOMAIN/assets/codemirror-5.65.18/codemirror.min.js")"
if [ "$code" = 200 ]; then ok "editor libraries are served"; else warn "editor libraries gave $code"; fail=1; fi
case "$(https "$EDITOR_DOMAIN" "https://$EDITOR_DOMAIN/robots.txt")" in *"Disallow: /"*) ok "search engines are kept out of the editor" ;; *) warn "the editor's robots.txt is missing"; fail=1 ;; esac

if [ -n "$NEW_PASS" ]; then
    jar="$(mktemp)"; passf="$(mktemp)"; chmod 600 "$jar" "$passf"
    printf '%s' "$NEW_PASS" > "$passf"
    code="$(https "$EDITOR_DOMAIN" -c "$jar" -o /dev/null -w '%{http_code}' --data login=1 \
        --data-urlencode "user=$NEW_USER" --data-urlencode "pass@$passf" "https://$EDITOR_DOMAIN/")"
    rm -f "$passf"
    body="$(https "$EDITOR_DOMAIN" -b "$jar" -H 'X-Editor: 1' "https://$EDITOR_DOMAIN/?api=tree")"
    rm -f "$jar"
    if [ "$code" = 303 ]; then ok "logging in works"; else warn "login answered $code, expected 303"; fail=1; fi
    case "$body" in *'"tree"'*) ok "logged in, the editor lists the site's files" ;; *) warn "editor file list failed: ${body:0:200}"; fail=1 ;; esac
fi

if [ "$EXISTING_SITE" = no ]; then
    code="$(https "$SITE_DOMAIN" -o /dev/null -w '%{http_code}' "https://$SITE_DOMAIN/")"
    case "$code" in 2*|3*|403|404) ok "the site answers ($code)" ;; *) warn "the site gave $code"; fail=1 ;; esac
    headers="$(https "$SITE_DOMAIN" -o /dev/null -D - "https://$SITE_DOMAIN/" | tr -d '\r')"
    if [ "$INDEXABLE" = yes ]; then
        if grep -qi '^x-robots-tag' <<<"$headers"; then warn "the site still tells search engines to stay away"; fail=1; else ok "search engines may find the site"; fi
    else
        if grep -qi '^x-robots-tag: noindex' <<<"$headers"; then ok "search engines are kept out of the site"; else warn "the site has no noindex header"; fail=1; fi
    fi
    if [ "$PHP" = yes ]; then
        probe="pagepotter-check-$RANDOM.php"
        # shellcheck disable=SC2016  # PHP code, not shell: the $ signs stay as they are
        printf '%s\n' '<?php' '$u = function_exists("posix_geteuid") ? (posix_getpwuid(posix_geteuid())["name"] ?? "?") : "?";' \
            'echo "user=$u basedir=" . ini_get("open_basedir"), "\n";' \
            "echo \"missing=\", implode(\",\", array_filter(explode(\" \", \"$PHP_EXTRAS_LIST\"), fn(\$e) => !extension_loaded(\$e)));" \
            > "$SITE_ROOT/$probe"
        chown "$OWNER:$OWNER_GROUP" "$SITE_ROOT/$probe"; chmod 644 "$SITE_ROOT/$probe"
        res="$(https "$SITE_DOMAIN" "https://$SITE_DOMAIN/$probe")"
        rm -f "$SITE_ROOT/$probe"
        case "$res" in
            "user=$SITE_PHP_USER basedir=$SITE_ROOT"*) ok "the site's PHP runs as $SITE_PHP_USER, inside $SITE_ROOT only" ;;
            *) warn "PHP check gave: ${res:0:200}"; fail=1 ;;
        esac
        if [ "$PHP_EXTRAS" = yes ]; then
            ext_missing="$(sed -n 's/^missing=//p' <<<"$res")"
            if [ -z "$ext_missing" ] && [[ "$res" == *missing=* ]]; then ok "the site's PHP has $PHP_EXTRAS_LIST"
            else warn "the site's PHP is missing: ${ext_missing:-?}"; fail=1; fi
        fi
    fi
fi

echo
if [ "$fail" = 0 ]; then
    echo "${G}${B}Done.${N}"
else
    echo "${Y}${B}Set up, but some checks failed (see above).${N}"
    say "The settings from before this run are in $BACKUP."
fi
say "Website:  https://$SITE_DOMAIN"
say "Editor:   https://$EDITOR_DOMAIN"
[ -x "$UPDATE_CMD" ] && say "Update:   sudo pagepotter-update"
say "Change answers: sudo bash $0    New password: sudo bash $0 --password    Remove: sudo bash $0 --uninstall"
[ "$fail" = 0 ] || exit 2
