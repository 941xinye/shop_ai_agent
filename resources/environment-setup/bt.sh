#!/usr/bin/env bash
set -Eeuo pipefail

DOMAIN={{domain}}
DEPLOY_USER={{username}}

if [[ "$(id -u)" -ne 0 ]]; then
    echo "需要 root 或具备 sudo 的部署账号" >&2
    exit 20
fi

if [[ ! -r /etc/os-release ]]; then
    echo "无法识别操作系统" >&2
    exit 21
fi
. /etc/os-release
if [[ "${ID:-}" != "ubuntu" && "${ID:-}" != "debian" ]]; then
    echo "此固定模板仅支持 Ubuntu/Debian" >&2
    exit 22
fi

export DEBIAN_FRONTEND=noninteractive
apt-get update
apt-get install -y nginx mysql-server php-fpm php-cli php-mysql php-curl php-gd php-mbstring php-xml php-zip curl

if [[ ! -d /www/server/panel ]]; then
    INSTALLER="$(mktemp /root/shopagent-bt-install.XXXXXX.sh)"
    curl --fail --proto '=https' --tlsv1.2 --location 'https://download.bt.cn/install/install_panel.sh' --output "$INSTALLER"
    bash "$INSTALLER"
    rm -f "$INSTALLER"
fi

PHP_FPM_SOCKETS=()
for SOCKET in /run/php/php*-fpm.sock; do
    if [[ -S "$SOCKET" ]]; then
        PHP_FPM_SOCKETS+=("$SOCKET")
    fi
done
if [[ "${#PHP_FPM_SOCKETS[@]}" -ne 1 ]]; then
    echo "必须且只能检测到一个有效的 PHP-FPM Socket" >&2
    exit 23
fi
PHP_FPM_SOCK="${PHP_FPM_SOCKETS[0]}"

install -d -m 0755 "/www/wwwroot/$DOMAIN"
if [[ ! -f "/www/wwwroot/$DOMAIN/index.html" ]]; then
    printf 'Environment ready for %s\n' "$DOMAIN" > "/www/wwwroot/$DOMAIN/index.html"
fi

cat > "/etc/nginx/sites-available/$DOMAIN.conf" <<NGINX
server {
    listen 80;
    server_name $DOMAIN;
    root /www/wwwroot/$DOMAIN;
    index index.php index.html;
    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }
    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        fastcgi_pass unix:$PHP_FPM_SOCK;
    }
}
NGINX
ln -sfn "/etc/nginx/sites-available/$DOMAIN.conf" "/etc/nginx/sites-enabled/$DOMAIN.conf"
nginx -t
systemctl enable --now nginx mysql
systemctl reload nginx

PROBE_PATH="/www/wwwroot/$DOMAIN/shopagent-probe.php"
printf '%s\n' '<?php echo "php-http-ok";' > "$PROBE_PATH"
chmod 0644 "$PROBE_PATH"
trap 'rm -f "$PROBE_PATH"' EXIT
PHP_RESPONSE="$(curl --fail --silent --show-error --max-time 15 --header "Host: $DOMAIN" 'http://127.0.0.1/shopagent-probe.php')"
if [[ "$PHP_RESPONSE" != "php-http-ok" ]]; then
    echo "Nginx/PHP HTTP 探针校验失败" >&2
    exit 24
fi
rm -f "$PROBE_PATH"
trap - EXIT

printf '宝塔环境校验完成：%s\n' "$DOMAIN"
