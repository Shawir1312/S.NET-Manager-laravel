#!/usr/bin/env bash
# =============================================================================
#  S.NET MANAGER — Pemasang otomatis kebutuhan server (Ubuntu 20.04+ / Debian 11+)
#
#  Jalankan SEKALI sebagai root di VPS:
#      sudo bash /path/snet-manager/scripts/setup-server.sh
#  Setelah itu installer web (install.php) bisa memasang/memperbaiki komponen sendiri
#  lewat /usr/local/sbin/snet-setup (dipasang skrip ini, milik root).
#
#  Pemakaian:  setup-server.sh [all|web|php|composer|mysql|freeradius|wireguard|whatsapp|queue|cron|sudoers|cli|update|aman|check]
#  Update aplikasi cukup:  s up      Pengamanan server dari bruteforce:  s aman
# =============================================================================
set -uo pipefail
export DEBIAN_FRONTEND=noninteractive

SELF="$(readlink -f "${BASH_SOURCE[0]}")"
# Saat dijalankan dari /usr/local/sbin/snet-setup, lokasi aplikasi dibaca dari file ini.
if [ -f /etc/snet-manager.path ] && [ "$SELF" = "/usr/local/sbin/snet-setup" ]; then
    APP_DIR="$(cat /etc/snet-manager.path)"
else
    APP_DIR="$(cd "$(dirname "$SELF")/.." && pwd)"
fi
STEP="${1:-all}"
LOG_PREFIX="[snet-setup]"
ok()   { echo "$LOG_PREFIX ✔ $*"; }
info() { echo "$LOG_PREFIX • $*"; }
warn() { echo "$LOG_PREFIX ! $*"; }
die()  { echo "$LOG_PREFIX ✘ $*"; exit 1; }

[ "$STEP" = "check" ] && { echo "ok"; exit 0; }   # dipakai install.php: cek izin sudo
[ "$(id -u)" -eq 0 ] || die "Jalankan sebagai root: sudo bash $SELF"
[ -f "$APP_DIR/artisan" ] || die "Folder aplikasi tidak valid: $APP_DIR"
command -v apt-get >/dev/null || die "Skrip ini hanya untuk Ubuntu/Debian (apt)."

AAPANEL=0; [ -d /www/server/panel ] && AAPANEL=1
# User web server = pemilik folder aplikasi (www di aaPanel, www-data di Ubuntu).
WEB_USER="$(stat -c %U "$APP_DIR")"
if [ "$WEB_USER" = "root" ]; then
    for u in www www-data nginx; do id "$u" >/dev/null 2>&1 && WEB_USER="$u" && break; done
    chown -R "$WEB_USER":"$WEB_USER" "$APP_DIR"
fi
PHP_BIN="$(command -v php8.3 || command -v php || echo /usr/bin/php)"
# aaPanel: pakai PHP >= 8.3 tertinggi yang terpasang di /www/server/php/<versi>/bin/php.
for v in 85 84 83; do [ -x "/www/server/php/$v/bin/php" ] && PHP_BIN="/www/server/php/$v/bin/php" && break; done
# aaPanel menonaktifkan proc_open/putenv dll. di php.ini (ikut ke CLI); untuk perintah CLI kita aktifkan kembali.
PHP_CLI=("$PHP_BIN" -d disable_functions= -d open_basedir= -d memory_limit=1024M)
php_ok() { "${PHP_CLI[@]}" -r 'exit(version_compare(PHP_VERSION, "8.3.0", ">=") ? 0 : 1);' 2>/dev/null; }
DB_FILE="$APP_DIR/storage/app/setup-db.json"

apt_install() { apt-get install -y -q "$@" >/dev/null 2>&1 || { apt-get update -q >/dev/null 2>&1; apt-get install -y -q "$@" >/dev/null 2>&1; }; }

# Kredensial DB: dari .env (setelah install web) atau dari setup-db.json (dibuat langkah mysql).
read_db() {
    DB_HOST=127.0.0.1; DB_PORT=3306; DB_NAME=""; DB_USER=""; DB_PASS=""
    if [ -f "$APP_DIR/.env" ] && grep -q '^DB_CONNECTION=mysql' "$APP_DIR/.env"; then
        # .env di-parse oleh user web (vendor/ bisa ditulis user web → jangan dimuat sebagai root);
        # root hanya membaca hasil JSON-nya sebagai data, lalu meng-escape tiap nilai.
        local json
        json="$(cd / && sudo -u "$WEB_USER" "$PHP_BIN" -r 'require $argv[1]."/vendor/autoload.php"; echo json_encode(Dotenv\Dotenv::parse(file_get_contents($argv[1]."/.env")));' "$APP_DIR" 2>/dev/null)"
        eval "$(cd / && printf '%s' "$json" | "$PHP_BIN" -r '$e = json_decode(stream_get_contents(STDIN), true) ?: []; foreach (["DB_HOST","DB_PORT","DB_DATABASE","DB_USERNAME","DB_PASSWORD"] as $k) echo $k, "=", escapeshellarg((string) ($e[$k] ?? "")), "\n";')"
        DB_HOST="${DB_HOST:-127.0.0.1}"; DB_NAME="${DB_DATABASE:-}"; DB_USER="${DB_USERNAME:-}"; DB_PASS="${DB_PASSWORD:-}"
    elif [ -f "$DB_FILE" ]; then
        eval "$(cd / && "$PHP_BIN" -r '$d = json_decode(file_get_contents("'"$DB_FILE"'"), true); foreach (["host"=>"DB_HOST","port"=>"DB_PORT","database"=>"DB_NAME","username"=>"DB_USER","password"=>"DB_PASS"] as $k=>$v) echo $v, "=", escapeshellarg((string)($d[$k] ?? "")), "\n";')"
    fi
    [ "$DB_HOST" = "localhost" ] && DB_HOST=127.0.0.1
}

step_base() {
    info "Paket dasar…"
    apt-get update -q >/dev/null 2>&1
    apt_install curl ca-certificates gnupg lsb-release unzip git cron iptables software-properties-common
    systemctl enable --now cron >/dev/null 2>&1 || true
    ok "Paket dasar terpasang."
}

step_php() {
    if [ "$AAPANEL" -eq 1 ]; then
        php_ok && { ok "PHP $("${PHP_CLI[@]}" -r 'echo PHP_VERSION;') aaPanel dipakai: $PHP_BIN"; return; }
        die "PHP 8.3 belum terpasang di aaPanel (yang terdeteksi: $(ls /www/server/php 2>/dev/null | tr '\n' ' ')). Pasang lewat aaPanel → App Store → PHP 8.3, lalu jalankan ulang skrip ini."
    fi
    if "$PHP_BIN" -r 'exit(version_compare(PHP_VERSION, "8.3.0", ">=") ? 0 : 1);' 2>/dev/null; then
        info "PHP $("$PHP_BIN" -r 'echo PHP_VERSION;') sudah ada, melengkapi ekstensi…"
    else
        info "Memasang PHP 8.3…"
        if grep -qi ubuntu /etc/os-release; then
            add-apt-repository -y ppa:ondrej/php >/dev/null 2>&1
        else
            curl -fsSL https://packages.sury.org/php/apt.gpg -o /usr/share/keyrings/sury-php.gpg
            echo "deb [signed-by=/usr/share/keyrings/sury-php.gpg] https://packages.sury.org/php/ $(lsb_release -sc) main" > /etc/apt/sources.list.d/sury-php.list
        fi
        apt-get update -q >/dev/null 2>&1
    fi
    apt_install php8.3-cli php8.3-fpm php8.3-mysql php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip php8.3-bcmath php8.3-intl php8.3-gd
    PHP_BIN="$(command -v php8.3 || command -v php)"
    PHP_CLI=("$PHP_BIN" -d disable_functions= -d open_basedir= -d memory_limit=1024M)
    "$PHP_BIN" -r 'exit(version_compare(PHP_VERSION, "8.3.0", ">=") ? 0 : 1);' && ok "PHP $("$PHP_BIN" -r 'echo PHP_VERSION;') siap." || die "PHP 8.3 gagal dipasang."
}

step_web() {
    if [ "$AAPANEL" -eq 1 ]; then
        ok "aaPanel terdeteksi: pastikan Website → Site directory → Running directory = /public."
        return
    fi
    if ss -ltn 2>/dev/null | grep -qE ':(80|443)\s' && ! systemctl is-active --quiet nginx; then
        ok "Web server lain sudah aktif di port 80 — dilewati (arahkan document root ke $APP_DIR/public)."
        return
    fi
    step_php
    info "Memasang Nginx…"
    apt_install nginx
    FPM_SOCK="$(ls /run/php/php8.3-fpm.sock 2>/dev/null || echo /run/php/php8.3-fpm.sock)"
    cat > /etc/nginx/sites-available/snet-manager <<EOF
server {
    listen 80 default_server;
    server_name _;
    root $APP_DIR/public;
    index index.php;
    client_max_body_size 64M;
    location / { try_files \$uri \$uri/ /index.php?\$query_string; }
    location ~ \.php\$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:$FPM_SOCK;
        fastcgi_read_timeout 600;
    }
    location ~ /\.(?!well-known) { deny all; }
}
EOF
    ln -sf /etc/nginx/sites-available/snet-manager /etc/nginx/sites-enabled/snet-manager
    rm -f /etc/nginx/sites-enabled/default
    # php-fpm berjalan sebagai www-data → samakan pemilik folder aplikasi.
    WEB_USER=www-data; chown -R www-data:www-data "$APP_DIR"
    systemctl enable --now php8.3-fpm >/dev/null 2>&1; systemctl restart php8.3-fpm
    nginx -t >/dev/null 2>&1 && systemctl enable --now nginx >/dev/null 2>&1 && systemctl reload nginx && ok "Nginx + PHP-FPM aktif (root: $APP_DIR/public)." || die "Konfigurasi Nginx gagal (nginx -t)."
}

step_composer() {
    if [ -f "$APP_DIR/vendor/autoload.php" ] && [ "${FORCE_COMPOSER:-0}" != 1 ]; then ok "Dependensi PHP (vendor) sudah ada."; return; fi
    php_ok || die "PHP 8.3 tidak ditemukan ($PHP_BIN). Pasang PHP 8.3 dulu."
    if ! command -v composer >/dev/null; then
        info "Memasang Composer…"
        curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php && "${PHP_CLI[@]}" /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer >/dev/null && rm -f /tmp/composer-setup.php
    fi
    info "composer install (1–5 menit)…"
    mkdir -p "$APP_DIR/storage/app/composer-home" && chown -R "$WEB_USER":"$WEB_USER" "$APP_DIR/storage"
    local out
    if out="$(sudo -u "$WEB_USER" env HOME="$APP_DIR/storage/app/composer-home" COMPOSER_HOME="$APP_DIR/storage/app/composer-home" "${PHP_CLI[@]}" "$(command -v composer)" install --no-dev --optimize-autoloader --no-interaction --no-progress --working-dir="$APP_DIR" 2>&1)"; then
        ok "Dependensi PHP terpasang."
    else
        echo "$out" | tail -25; die "composer install gagal (lihat pesan di atas)."
    fi
}

step_mysql() {
    if (echo > /dev/tcp/127.0.0.1/3306) >/dev/null 2>&1; then
        ok "Server MySQL/MariaDB sudah berjalan di 127.0.0.1:3306."
    elif [ "$AAPANEL" -eq 1 ]; then
        warn "aaPanel: pasang MySQL lewat App Store aaPanel, lalu jalankan ulang skrip ini."; return
    else
        info "Memasang MariaDB…"
        apt_install mariadb-server
        systemctl enable --now mariadb >/dev/null 2>&1
        ok "MariaDB aktif."
    fi
    # Buat database + user khusus aplikasi (hanya bila .env belum ada & root lokal bisa login via socket).
    if [ ! -f "$APP_DIR/.env" ] && [ ! -f "$DB_FILE" ] && mysql -uroot -e 'select 1' >/dev/null 2>&1; then
        local pass; pass="$(openssl rand -base64 18 | tr -dc 'A-Za-z0-9' | head -c 20)"
        mysql -uroot <<SQL
CREATE DATABASE IF NOT EXISTS snet_manager CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'snet'@'127.0.0.1' IDENTIFIED BY '$pass';
CREATE USER IF NOT EXISTS 'snet'@'localhost' IDENTIFIED BY '$pass';
ALTER USER 'snet'@'127.0.0.1' IDENTIFIED BY '$pass';
ALTER USER 'snet'@'localhost' IDENTIFIED BY '$pass';
GRANT ALL PRIVILEGES ON snet_manager.* TO 'snet'@'127.0.0.1';
GRANT ALL PRIVILEGES ON snet_manager.* TO 'snet'@'localhost';
FLUSH PRIVILEGES;
SQL
        mkdir -p "$(dirname "$DB_FILE")"
        printf '{"host":"127.0.0.1","port":"3306","database":"snet_manager","username":"snet","password":"%s"}\n' "$pass" > "$DB_FILE"
        chown "$WEB_USER":"$WEB_USER" "$DB_FILE"; chmod 600 "$DB_FILE"
        ok "Database snet_manager + user snet dibuat (diisi otomatis di install.php)."
    fi
}

step_freeradius() {
    info "Memasang FreeRADIUS + modul MySQL…"
    apt_install freeradius freeradius-mysql freeradius-utils
    read_db
    if [ -z "$DB_NAME" ]; then
        warn "Kredensial database belum ada — FreeRADIUS dipasang, konfigurasi SQL dilakukan otomatis setelah install.php selesai."
        systemctl enable freeradius >/dev/null 2>&1; return
    fi
    # Nilai berasal dari .env (bisa diubah user web) → tolak yang bisa menyisipkan baris konfigurasi.
    [[ "$DB_PORT" =~ ^[0-9]{1,5}$ ]] || die "DB_PORT tidak valid."
    for v in "$DB_HOST" "$DB_NAME" "$DB_USER"; do [[ "$v" =~ ^[A-Za-z0-9._:-]+$ ]] || die "Nilai DB tidak valid untuk konfigurasi FreeRADIUS: $v"; done
    [[ "$DB_PASS" == *$'\n'* ]] && die "Password database tidak boleh berisi baris baru."
    local conf=/etc/freeradius/3.0/mods-available/sql
    [ -f "$conf" ] && [ ! -f "$conf.orig" ] && cp "$conf" "$conf.orig"
    local pass_esc
    pass_esc="$(printf '%s' "$DB_PASS" | sed -e 's/\\/\\\\/g' -e 's/"/\\"/g')"
    cat > "$conf" <<EOF
sql {
    driver = "rlm_sql_mysql"
    dialect = "mysql"
    server = "${DB_HOST}"
    port = ${DB_PORT}
    login = "${DB_USER}"
    password = "${pass_esc}"
    radius_db = "${DB_NAME}"
    acct_table1 = "radacct"
    acct_table2 = "radacct"
    postauth_table = "radpostauth"
    authcheck_table = "radcheck"
    authreply_table = "radreply"
    groupcheck_table = "radgroupcheck"
    groupreply_table = "radgroupreply"
    usergroup_table = "radusergroup"
    nas_table = "nas"
    sql_user_name = "%{%{Stripped-User-Name}:-%{%{User-Name}:-DEFAULT}}"
    simul_count_query = "SELECT COUNT(*) FROM \${acct_table1} WHERE username = '%{SQL-User-Name}' AND acctstoptime IS NULL"
    simul_verify_query = "SELECT radacctid, acctsessionid, username, nasipaddress, nasportid, framedipaddress, callingstationid, framedprotocol FROM \${acct_table1} WHERE username = '%{SQL-User-Name}' AND acctstoptime IS NULL"
    read_clients = yes
    client_table = "nas"
    group_attribute = "SQL-Group"
    \$INCLUDE \${modconfdir}/\${.:name}/main/\${dialect}/queries.conf
}
EOF
    chgrp -h freerad "$conf" 2>/dev/null; chmod 640 "$conf"
    ln -sf "$conf" /etc/freeradius/3.0/mods-enabled/sql
    for site in default inner-tunnel; do
        f=/etc/freeradius/3.0/sites-available/$site
        [ -f "$f" ] || continue
        sed -i 's/^[[:space:]]*sqlippool/#    sqlippool/g; s/^[[:space:]]*-sql\([[:space:]]*\)$/    sql\1/g; s/^[[:space:]]*#[[:space:]]*sql\([[:space:]]*\)$/    sql\1/g' "$f"
    done
    iptables -C INPUT -p udp --dport 1812:1813 -j ACCEPT 2>/dev/null || iptables -I INPUT -p udp --dport 1812:1813 -j ACCEPT
    command -v ufw >/dev/null && ufw allow 1812:1813/udp >/dev/null 2>&1
    systemctl enable freeradius >/dev/null 2>&1
    systemctl restart freeradius
    sleep 2
    systemctl is-active --quiet freeradius && ok "FreeRADIUS aktif & terhubung ke database $DB_NAME." \
        || warn "FreeRADIUS belum aktif (tabel radius dibuat saat install.php). Akan dicoba lagi otomatis setelah instalasi."
}

step_wireguard() {
    info "Memasang WireGuard…"
    apt_install wireguard wireguard-tools iptables
    mkdir -p /etc/wireguard && chmod 700 /etc/wireguard
    [ -f /etc/wireguard/server_private.key ] || (umask 077; wg genkey > /etc/wireguard/server_private.key)
    wg pubkey < /etc/wireguard/server_private.key > /etc/wireguard/server_public.key
    local port=51820 prefix=10.66.66 wan
    wan="$(ip route get 8.8.8.8 2>/dev/null | awk '{for(i=1;i<=NF;i++) if ($i=="dev") print $(i+1)}' | head -1)"; wan="${wan:-eth0}"
    if [ ! -f /etc/wireguard/wg0.conf ]; then
        cat > /etc/wireguard/wg0.conf <<EOF
[Interface]
Address = ${prefix}.1/24
ListenPort = ${port}
PrivateKey = $(cat /etc/wireguard/server_private.key)
PostUp = iptables -I INPUT 1 -p udp --dport ${port} -j ACCEPT; iptables -I INPUT 1 -i wg0 -j ACCEPT; iptables -I FORWARD 1 -i wg0 -j ACCEPT; iptables -I FORWARD 1 -o wg0 -j ACCEPT; iptables -t nat -A POSTROUTING -o ${wan} -j MASQUERADE; iptables -t nat -A POSTROUTING -o wg0 -j MASQUERADE
PostDown = iptables -D INPUT -p udp --dport ${port} -j ACCEPT; iptables -D INPUT -i wg0 -j ACCEPT; iptables -D FORWARD -i wg0 -j ACCEPT; iptables -D FORWARD -o wg0 -j ACCEPT; iptables -t nat -D POSTROUTING -o ${wan} -j MASQUERADE; iptables -t nat -D POSTROUTING -o wg0 -j MASQUERADE
EOF
        chmod 600 /etc/wireguard/wg0.conf
    else
        info "wg0.conf sudah ada — dipakai apa adanya (subnet & port dibaca dari file)."
    fi
    # Baca konfigurasi wg0 yang berlaku (bisa dari instalasi lama) → diberikan ke installer web:
    # kunci publik diturunkan dari PrivateKey wg0.conf, subnet dari Address pertama, port dari ListenPort.
    local conf_priv conf_addr conf_port pub
    conf_priv="$(awk '/^PrivateKey *=/{sub(/^PrivateKey *= */, ""); print; exit}' /etc/wireguard/wg0.conf | tr -d ' ')"
    conf_addr="$(awk '/^Address *=/{sub(/^Address *= */, ""); print; exit}' /etc/wireguard/wg0.conf | cut -d, -f1 | tr -d ' ')"
    conf_port="$(awk '/^ListenPort *=/{sub(/^ListenPort *= */, ""); print; exit}' /etc/wireguard/wg0.conf | tr -d ' ')"
    pub="$(printf '%s' "$conf_priv" | wg pubkey 2>/dev/null)"
    [[ "$conf_addr" =~ ^([0-9]+\.[0-9]+\.[0-9]+)\.[0-9]+/ ]] && prefix="${BASH_REMATCH[1]}"
    [[ "$conf_port" =~ ^[0-9]{2,5}$ ]] && port="$conf_port"
    if [ -n "$pub" ]; then
        printf '{"pubkey":"%s","subnet_prefix":"%s.","listen_port":"%s"}\n' "$pub" "$prefix" "$port" > "$APP_DIR/storage/app/wg_server.json"
        printf '%s\n' "$pub" > "$APP_DIR/storage/app/wg_server_public.key"
        chown "$WEB_USER":"$WEB_USER" "$APP_DIR/storage/app/wg_server.json" "$APP_DIR/storage/app/wg_server_public.key"
        ok "WireGuard server: subnet ${prefix}.0/24, port ${port} (diisi otomatis ke aplikasi)."
    fi
    grep -q '^net.ipv4.ip_forward=1' /etc/sysctl.conf || echo 'net.ipv4.ip_forward=1' >> /etc/sysctl.conf
    sysctl -w net.ipv4.ip_forward=1 >/dev/null
    command -v ufw >/dev/null && ufw allow ${port}/udp >/dev/null 2>&1
    systemctl enable wg-quick@wg0 >/dev/null 2>&1
    systemctl restart wg-quick@wg0
    systemctl is-active --quiet wg-quick@wg0 && ok "WireGuard wg0 aktif (UDP ${port})." || warn "wg-quick@wg0 gagal start — cek: journalctl -u wg-quick@wg0"
}

wa_deps_stale() {
    local dir="$APP_DIR/wa-service"
    [ ! -d "$dir/node_modules/@whiskeysockets" ] || [ ! -f "$dir/node_modules/.package-lock.json" ] || [ "$dir/package.json" -nt "$dir/node_modules/.package-lock.json" ]
}

app_env() { grep -E "^$1=" "$APP_DIR/.env" 2>/dev/null | cut -d= -f2- | tr -d '"'"'"; }

# Token webhook = sha256(APP_KEY + "wa-webhook"), sama dengan WaInboxWebhookController::token().
wa_token() { printf '%s' "$(app_env APP_KEY)wa-webhook" | sha256sum | cut -d' ' -f1; }

# Alamat webhook untuk wa-service: "URL HOST". Aplikasinya di server yang sama, jadi lewat 127.0.0.1 supaya pesan tidak memutar
# (dan bisa tertahan) di Cloudflare. Hanya bila aplikasi ini memang yang menjawab di sana (422 = isi kosong ditolak webhook).
wa_webhook() {
    local url host; url="$(app_env APP_URL)"; url="${url%/}"
    host="${url#*://}"; host="${host%%/*}"
    if [ -n "$host" ] && [ "$(curl -s -o /dev/null -m 5 -w '%{http_code}' -X POST -H "Host: $host" -H 'Accept: application/json' -H "X-Webhook-Token: $(wa_token)" http://127.0.0.1/webhooks/wa-inbox)" = 422 ]; then
        echo "http://127.0.0.1/webhooks/wa-inbox $host"
    else
        echo "${url:-http://127.0.0.1}/webhooks/wa-inbox"
    fi
}

wa_domain_changed() {
    local unit=/etc/systemd/system/snet-wa.service url host; read -r url host <<<"$(wa_webhook)"
    ! grep -qxF "Environment=WEBHOOK_URL=$url" "$unit" || ! grep -qxF "Environment=WEBHOOK_HOST=$host" "$unit"
}

step_whatsapp() {
    if ! command -v node >/dev/null || [ "$(node -v | tr -dc 0-9 | cut -c1-2)" -lt 18 ]; then
        info "Memasang Node.js 20…"
        curl -fsSL https://deb.nodesource.com/setup_20.x | bash - >/dev/null 2>&1
        apt_install nodejs
    fi
    local dir="$APP_DIR/wa-service" url host
    [ -f "$dir/server.js" ] || die "Folder wa-service tidak ditemukan."
    # Pasang ulang paket bila belum ada atau package.json lebih baru dari instalasi terakhir (paket baru, mis. zxing-wasm).
    if wa_deps_stale; then
        info "npm install layanan WhatsApp…"
        chown -R "$WEB_USER":"$WEB_USER" "$dir"
        mkdir -p "$APP_DIR/storage/app/npm-home" && chown "$WEB_USER":"$WEB_USER" "$APP_DIR/storage/app/npm-home"
        (cd "$dir" && sudo -u "$WEB_USER" env HOME="$APP_DIR/storage/app/npm-home" npm install --omit=dev --no-audit --no-fund >/dev/null 2>&1 && touch node_modules/.package-lock.json) || die "npm install gagal di $dir"
    fi
    read -r url host <<<"$(wa_webhook)"
    cat > /etc/systemd/system/snet-wa.service <<EOF
[Unit]
Description=S.NET WhatsApp Gateway (Baileys)
After=network.target
[Service]
Type=simple
User=$WEB_USER
Group=$WEB_USER
WorkingDirectory=$dir
ExecStart=$(command -v node) $dir/server.js
Restart=always
RestartSec=5
Environment=PORT=3000
Environment=NODE_ENV=production
Environment=WEBHOOK_URL=$url
Environment=WEBHOOK_HOST=$host
Environment=WEBHOOK_TOKEN=$(wa_token)
[Install]
WantedBy=multi-user.target
EOF
    systemctl daemon-reload; systemctl enable snet-wa >/dev/null 2>&1; systemctl restart snet-wa
    sleep 2
    systemctl is-active --quiet snet-wa && ok "Layanan WhatsApp aktif (127.0.0.1:3000)." || warn "snet-wa gagal start — cek: journalctl -u snet-wa"
}

step_queue() {
    cat > /etc/systemd/system/snet-queue.service <<EOF
[Unit]
Description=S.NET MANAGER queue worker (config ONT)
After=network.target mariadb.service mysql.service
[Service]
User=$WEB_USER
Group=$WEB_USER
WorkingDirectory=$APP_DIR
ExecStart=${PHP_CLI[*]} $APP_DIR/artisan queue:work --queue=provisioning,default --sleep=3 --tries=1 --timeout=960 --max-time=3600
Restart=always
RestartSec=5
[Install]
WantedBy=multi-user.target
EOF
    systemctl daemon-reload; systemctl enable snet-queue >/dev/null 2>&1
    if [ -f "$APP_DIR/.env" ]; then systemctl restart snet-queue; ok "Queue worker aktif."; else ok "Queue worker terpasang (aktif otomatis setelah install.php)."; fi
}

step_cron() {
    echo "* * * * * $WEB_USER cd $APP_DIR && ${PHP_CLI[*]} artisan schedule:run >> /dev/null 2>&1" > /etc/cron.d/snet-manager
    chmod 644 /etc/cron.d/snet-manager
    ok "Cron scheduler terpasang (/etc/cron.d/snet-manager)."
}

step_sudoers() {
    # Salinan milik root: user web hanya boleh menjalankan skrip ini (bukan file di folder aplikasi yang bisa ia ubah).
    install -o root -g root -m 755 "$SELF" /usr/local/sbin/snet-setup
    echo "$APP_DIR" > /etc/snet-manager.path; chmod 644 /etc/snet-manager.path
    local wg ipt ip sc
    wg="$(command -v wg || echo /usr/bin/wg)"; ipt="$(command -v iptables || echo /usr/sbin/iptables)"; ip="$(command -v ip || echo /usr/sbin/ip)"; sc="$(command -v systemctl || echo /usr/bin/systemctl)"
    cat > /etc/sudoers.d/snet-manager <<EOF
# S.NET MANAGER — perintah yang boleh dijalankan aplikasi tanpa password
$WEB_USER ALL=(root) NOPASSWD: /usr/local/sbin/snet-setup, $wg, $(dirname "$wg")/wg-quick, $ipt, $ip, $sc restart freeradius, $sc restart wg-quick@*, $sc restart snet-wa, $sc restart snet-queue
EOF
    chmod 440 /etc/sudoers.d/snet-manager
    visudo -cf /etc/sudoers.d/snet-manager >/dev/null && ok "Izin sudo aplikasi dipasang (user $WEB_USER)." || { rm -f /etc/sudoers.d/snet-manager; die "sudoers tidak valid, dibatalkan."; }
}

step_permissions() {
    mkdir -p "$APP_DIR"/storage/{app,logs} "$APP_DIR"/storage/framework/{cache,sessions,views} "$APP_DIR/bootstrap/cache"
    chown -R "$WEB_USER":"$WEB_USER" "$APP_DIR/storage" "$APP_DIR/bootstrap/cache" "$APP_DIR/wa-service"
    chown "$WEB_USER":"$WEB_USER" "$APP_DIR"
    # Upload lewat file manager sering membuat semua file 777 — rapikan ke 755/644 (storage & cache tetap bisa ditulis).
    find "$APP_DIR" -path "$APP_DIR/vendor" -prune -o -path "$APP_DIR/wa-service/node_modules" -prune -o -type d -exec chmod 755 {} + 2>/dev/null
    find "$APP_DIR" -path "$APP_DIR/vendor" -prune -o -path "$APP_DIR/wa-service/node_modules" -prune -o -type f -exec chmod 644 {} + 2>/dev/null
    chmod 755 "$APP_DIR/artisan" "$APP_DIR/scripts/setup-server.sh"
    chmod -R ug+rwX "$APP_DIR/storage" "$APP_DIR/bootstrap/cache"
    [ -f "$APP_DIR/.env" ] && chmod 640 "$APP_DIR/.env"
    ok "Hak akses folder dirapikan (755/644; storage & bootstrap/cache bisa ditulis $WEB_USER)."
}

# Perintah singkat `s` di terminal: `s up` = update aplikasi dari GitHub.
step_cli() {
    cat > /usr/local/bin/s <<'EOS'
#!/usr/bin/env bash
# S.NET MANAGER — perintah singkat. Dipasang oleh scripts/setup-server.sh (langkah cli).
APP="$(cat /etc/snet-manager.path 2>/dev/null)"
[ -f "$APP/artisan" ] || { echo "Folder aplikasi tidak ditemukan (/etc/snet-manager.path)."; exit 1; }
case "${1:-}" in
    up|update)
        [ "$(id -u)" -eq 0 ] || exec sudo "$0" "$@"
        exec bash "$APP/scripts/setup-server.sh" update ;;
    aman)
        [ "$(id -u)" -eq 0 ] || exec sudo "$0" "$@"
        exec bash "$APP/scripts/setup-server.sh" aman ;;
    *)
        echo "Pemakaian:"
        echo "  s up    Update S.NET MANAGER dari GitHub (git pull, composer, migrasi, cache, restart service)"
        echo "  s aman  Pasang pengaman bruteforce SSH, tutup port database, lalu tampilkan laporan keamanan"
        exit 1 ;;
esac
EOS
    chmod 755 /usr/local/bin/s
    echo "$APP_DIR" > /etc/snet-manager.path; chmod 644 /etc/snet-manager.path
    ok "Perintah 's up' terpasang (/usr/local/bin/s)."
}

# ---------------------------------------------------------------- Pengamanan (s aman)
# Port yang tidak pernah perlu dibuka ke internet: database, Redis, Memcached, MongoDB, API GenieACS.
PRIVATE_PORTS="3306 33060 6379 11211 27017 7557 7567"

step_aman() {
    [ "${SUDO_USER:-}" = "$WEB_USER" ] && die "Pengamanan hanya boleh dijalankan root dari terminal: s aman"
    aman_sshd; aman_fail2ban; aman_ports; aman_report
}

# Batasi percobaan login SSH. Login password TIDAK dimatikan agar pemilik tidak terkunci di luar.
aman_sshd() {
    local sshd dir=/etc/ssh/sshd_config.d f
    mkdir -p /run/sshd   # sshd -t butuh folder ini
    sshd="$(command -v sshd || echo /usr/sbin/sshd)"; f="$dir/00-snet.conf"
    if [ ! -d "$dir" ] || ! grep -qiE '^[[:space:]]*Include[[:space:]]+/etc/ssh/sshd_config\.d/' /etc/ssh/sshd_config; then
        warn "sshd_config tidak memuat $dir, batas SSH dilewati (fail2ban tetap dipasang)."; return 0
    fi
    # Slot bot cepat dibebaskan dan dibatasi per IP, supaya SSH pemilik tidak kehabisan giliran.
    printf 'MaxAuthTries 4\nLoginGraceTime 20\nMaxStartups 30:50:100\nPerSourceMaxStartups 5\n' > "$f"
    "$sshd" -t 2>/dev/null || sed -i.tmp '/PerSourceMaxStartups/d' "$f"   # OpenSSH < 8.5
    rm -f "$f.tmp"
    if "$sshd" -t 2>/dev/null; then
        { systemctl reload ssh || systemctl reload sshd; } >/dev/null 2>&1 && ok "Batas login SSH dipasang." || warn "Batas SSH ditulis, tetapi sshd belum memuatnya ulang."
    else
        rm -f "$f"; warn "Setelan SSH ditolak, dikembalikan seperti semula."
    fi
}

aman_fail2ban() {
    command -v fail2ban-server >/dev/null || { info "Memasang fail2ban…"; apt_install fail2ban python3-systemd; }
    command -v fail2ban-server >/dev/null || { warn "fail2ban gagal dipasang, jalankan ulang: s aman"; return 0; }
    local ports me
    ports="$( { sshd -T 2>/dev/null || /usr/sbin/sshd -T 2>/dev/null; } | awk '$1=="port"{print $2}' | paste -sd, -)"
    me="${SSH_CLIENT%% *}"   # IP yang sedang dipakai pemilik tidak ikut diblokir
    mkdir -p /etc/fail2ban/jail.d
    cat > /etc/fail2ban/jail.d/snet.local <<EOF
# Dipasang oleh S.NET MANAGER (s aman). Buka blokir: fail2ban-client unban <IP>
[DEFAULT]
ignoreip = 127.0.0.1/8 ::1 10.0.0.0/8 172.16.0.0/12 192.168.0.0/16 ${me}
bantime = 1h
bantime.increment = true
bantime.maxtime = 1w
findtime = 10m
maxretry = 5

[sshd]
enabled = true
backend = systemd
port = ${ports:-22}
EOF
    systemctl enable fail2ban >/dev/null 2>&1; systemctl restart fail2ban >/dev/null 2>&1
    for _ in 1 2 3 4 5; do fail2ban-client status sshd >/dev/null 2>&1 && { ok "fail2ban aktif: IP yang 5 kali gagal login SSH diblokir 1 jam, makin lama bila mengulang."; return 0; }; sleep 1; done
    warn "fail2ban belum berjalan, cek: journalctl -u fail2ban -n 20"
}

# Hanya dari internet (kartu jaringan utama); lewat WireGuard dan dari server sendiri tetap bisa.
aman_ports() {
    local wan src p
    src="$(ip route get 8.8.8.8 2>/dev/null | awk '{for(i=1;i<=NF;i++) if ($i=="src") {print $(i+1); exit}}')"
    case "$src" in
        10.*|192.168.*|172.1[6-9].*|172.2[0-9].*|172.3[01].*) info "Server di belakang router (IP lokal $src): port tidak ditutup supaya akses dari jaringan lokal tetap jalan."; return 0 ;;
    esac
    wan="$(ip route get 8.8.8.8 2>/dev/null | awk '{for(i=1;i<=NF;i++) if ($i=="dev") {print $(i+1); exit}}')"
    [ -n "$wan" ] || { warn "Kartu jaringan utama tidak ditemukan, port dilewati."; return 0; }
    if ! command -v ufw >/dev/null || ! ufw status 2>/dev/null | grep -q '^Status: active'; then
        # Tidak diaktifkan otomatis: port panel/MikroTik yang belum diizinkan bisa ikut tertutup.
        warn "Firewall UFW tidak aktif, port database belum ditutup. Kirim laporan di bawah sebelum mengaktifkannya."; return 0
    fi
    for p in $PRIVATE_PORTS; do
        ufw status | grep -qE "^$p/tcp on $wan +DENY" && continue
        # Perintah pertama gagal bila belum ada aturan sama sekali.
        ufw insert 1 deny in on "$wan" to any port "$p" proto tcp >/dev/null 2>&1 || ufw deny in on "$wan" to any port "$p" proto tcp >/dev/null 2>&1 || warn "Port $p gagal ditutup."
    done
    ok "Port database & layanan dalam ditutup dari internet: $PRIVATE_PORTS"
}

aman_report() {
    local log
    echo; echo "===== LAPORAN KEAMANAN $(date '+%F %T') ====="
    echo "--- Riwayat hidup/mati server"; last -x -F reboot shutdown 2>/dev/null | head -8
    echo "--- Akhir log sebelum mati terakhir"; journalctl -b -1 -n 8 --no-pager -o short-iso 2>/dev/null | cut -c1-180
    echo "--- Proses dimatikan karena RAM habis (7 hari)"; journalctl -k --since '7 days ago' --no-pager 2>/dev/null | grep -ciE 'out of memory|oom-kill'
    echo "--- RAM, disk, beban"; free -m; df -h / | tail -1; uptime
    echo "--- 5 proses terbesar (RAM)"; ps -eo pmem,pcpu,rss,user,comm --sort=-rss | head -6
    log="$(journalctl _COMM=sshd _COMM=sshd-session --since '24 hours ago' --no-pager -o cat 2>/dev/null | grep -E 'Failed password|Invalid user')"
    echo "--- Login SSH gagal 24 jam: $(grep -c . <<<"$log"), IP terbanyak:"; grep -oE 'from [0-9a-f.:]+' <<<"$log" | sort | uniq -c | sort -rn | head -5
    echo "--- Login SSH berhasil terakhir (pastikan semuanya Anda)"; last -i -n 10 2>/dev/null | grep -v -e '^reboot' -e '^wtmp' -e '^$'
    echo "--- Cara login SSH"; { sshd -T 2>/dev/null || /usr/sbin/sshd -T 2>/dev/null; } | grep -E '^(port|permitrootlogin|passwordauthentication) '; echo "kunci SSH root: $(grep -cE '^(ssh|ecdsa|sk-)' /root/.ssh/authorized_keys 2>/dev/null || true)"
    echo "--- Port yang mendengarkan dari luar"; ss -Hlntu 2>/dev/null | awk '$5 !~ /^(127\.|\[::1\]|10\.|192\.168\.)/ {print $1, $5}' | sort -u | paste -sd'|' - | sed 's/|/ | /g'
    echo "--- User setara root (harusnya hanya root)"; awk -F: '$3==0{print $1}' /etc/passwd
    echo "--- IP yang sedang diblokir"; fail2ban-client status sshd 2>/dev/null | grep -E 'Currently banned|Total banned'
    echo "===== SELESAI. Salin laporan ini. ====="
}

# Tarik versi terbaru lalu jalankan sisa langkah dengan skrip versi BARU (bila skrip ikut berubah).
step_update() {
    # Salinan root (snet-setup) boleh dipanggil user web lewat sudo; update menjalankan kode dari folder
    # aplikasi sebagai root, jadi hanya boleh dari root/admin, bukan dari aplikasi web.
    [ "${SUDO_USER:-}" = "$WEB_USER" ] && die "Update hanya boleh dijalankan root dari terminal: s up"
    cd "$APP_DIR" || die "Folder aplikasi tidak ditemukan."
    git config --global --get-all safe.directory 2>/dev/null | grep -qx "$APP_DIR" || git config --global --add safe.directory "$APP_DIR"
    git config core.fileMode false
    local old branch
    old="$(git rev-parse HEAD)"; branch="$(git rev-parse --abbrev-ref HEAD)"
    if ! git diff --quiet || ! git diff --cached --quiet; then
        git stash push -q -m "s-up-$(date +%Y%m%d-%H%M%S)" && warn "Perubahan lokal di server disimpan ke 'git stash' (lihat: git stash list)."
    fi
    info "Menarik versi terbaru ($branch) dari GitHub…"
    git pull --ff-only -q origin "$branch" || die "git pull gagal. Cek koneksi/akses repo GitHub."
    if [ "$old" = "$(git rev-parse HEAD)" ]; then
        ok "Sudah versi terbaru: $(git log -1 --format='%h %s')"
        # Domain (APP_URL) bisa diganti tanpa ada kode baru.
        if [ -f /etc/systemd/system/snet-wa.service ] && wa_domain_changed; then
            step_whatsapp
            systemctl is-enabled --quiet snet-queue 2>/dev/null && systemctl restart snet-queue && ok "Queue worker direstart."
        fi
        exit 0
    fi
    exec bash "$APP_DIR/scripts/setup-server.sh" post-update "$old"
}

# PHP aaPanel terpasang tanpa OPcache aktif: tiap halaman mengompilasi ulang semua file PHP (ratusan milidetik).
step_opcache() {
    [ "$AAPANEL" -eq 1 ] || return 0
    local root="${PHP_BIN%/bin/php}" ini so svc out
    ini="$root/etc/php.ini"; svc="/etc/init.d/php-fpm-${root##*/}"
    so="$(ls "$root"/lib/php/extensions/*/opcache.so 2>/dev/null | head -1)"
    [ -f "$ini" ] && [ -n "$so" ] && [ -x "$svc" ] || return 0
    grep -qE '^[[:space:]]*zend_extension[[:space:]]*=.*opcache' "$ini" && return 0
    cp -p "$ini" "$ini.snet-bak" || return 0
    # validate_timestamps tetap aktif: kode baru dari 's up' terbaca sendiri.
    printf '\n[Zend Opcache]\nzend_extension=%s\nopcache.enable=1\nopcache.memory_consumption=128\nopcache.interned_strings_buffer=16\nopcache.max_accelerated_files=20000\nopcache.validate_timestamps=1\nopcache.revalidate_freq=2\n' "$so" >> "$ini"
    if out="$("$root/sbin/php-fpm" -t 2>&1)" && ! grep -qi 'failed loading' <<<"$out" && "$svc" reload >/dev/null 2>&1; then
        ok "OPcache PHP aktif (cadangan setelan lama: $ini.snet-bak)."
    else
        cp -p "$ini.snet-bak" "$ini"; "$svc" reload >/dev/null 2>&1
        warn "OPcache gagal diaktifkan, setelan PHP dikembalikan seperti semula."
    fi
}

step_post_update() {
    local old="${1:-}"
    changed() { [ -z "$old" ] || git -C "$APP_DIR" diff --name-only "$old" HEAD -- "$@" | grep -q .; }
    step_permissions
    if changed composer.json composer.lock || [ ! -f "$APP_DIR/vendor/autoload.php" ]; then FORCE_COMPOSER=1 step_composer; fi
    local art=(sudo -u "$WEB_USER" "${PHP_CLI[@]}" "$APP_DIR/artisan")
    if [ -f "$APP_DIR/.env" ]; then
        "${art[@]}" migrate --force --no-interaction >/dev/null 2>&1 && ok "Migrasi database selesai." || warn "Migrasi gagal — cek: cd $APP_DIR && php artisan migrate --force"
        "${art[@]}" optimize:clear >/dev/null 2>&1 && ok "Cache Laravel dibersihkan."
        # Halaman lebih cepat dibuka. config:cache sengaja tidak dipakai karena .env sering diubah langsung.
        "${art[@]}" route:cache >/dev/null 2>&1 && "${art[@]}" view:cache >/dev/null 2>&1 && "${art[@]}" event:cache >/dev/null 2>&1 \
            && ok "Rute & tampilan disiapkan (halaman lebih cepat)." || { "${art[@]}" optimize:clear >/dev/null 2>&1; warn "Cache rute gagal dibuat, aplikasi tetap berjalan tanpa cache."; }
    fi
    step_opcache
    if [ -f /etc/systemd/system/snet-wa.service ]; then
        # Unit lama tanpa WEBHOOK_TOKEN, atau domain (APP_URL) berganti -> tulis ulang lewat step_whatsapp.
        if changed wa-service/package.json wa-service/package-lock.json || ! grep -q WEBHOOK_TOKEN /etc/systemd/system/snet-wa.service \
            || wa_domain_changed || wa_deps_stale; then step_whatsapp
        elif changed wa-service; then systemctl restart snet-wa && ok "Layanan WhatsApp direstart."; fi
    fi
    if changed scripts/setup-server.sh || [ ! -x /usr/local/bin/s ]; then
        step_cli
        [ -f /usr/local/sbin/snet-setup ] && install -o root -g root -m 755 "$APP_DIR/scripts/setup-server.sh" /usr/local/sbin/snet-setup && ok "Skrip snet-setup diperbarui."
    fi
    if changed scripts/setup-server.sh && [ -f /etc/systemd/system/snet-queue.service ]; then step_queue; fi
    systemctl is-enabled --quiet snet-queue 2>/dev/null && systemctl restart snet-queue && ok "Queue worker direstart."
    echo
    [ -n "$old" ] && { info "Perubahan yang masuk:"; git -C "$APP_DIR" log --oneline "$old"..HEAD | sed 's/^/    /'; }
    ok "Update selesai: $(git -C "$APP_DIR" log -1 --format='%h %s')"
}

case "$STEP" in
    all)
        info "Folder aplikasi: $APP_DIR (user web: $WEB_USER, aaPanel: $([ "$AAPANEL" -eq 1 ] && echo ya || echo tidak))"
        step_base; step_web; step_php; step_composer; step_mysql; step_freeradius; step_wireguard; step_whatsapp
        step_queue; step_cron; step_permissions; step_sudoers; step_cli
        echo; ok "Selesai. Buka http://$(hostname -I 2>/dev/null | awk '{print $1}')/install.php (atau domain Anda) untuk melanjutkan."
        ;;
    web|php|composer|mysql|freeradius|wireguard|whatsapp|queue|cron|sudoers|permissions|cli|opcache|update|aman) "step_$STEP" ;;
    post-update) step_post_update "${2:-}" ;;
    post-install)   # dipanggil install.php setelah database siap
        step_freeradius; step_queue; [ -f /etc/systemd/system/snet-wa.service ] && step_whatsapp; step_permissions ;;
    *) die "Langkah tidak dikenal: $STEP" ;;
esac
