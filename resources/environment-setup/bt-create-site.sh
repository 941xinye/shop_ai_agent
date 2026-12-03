#!/usr/bin/env bash
set -Eeuo pipefail

DOMAIN={{domain}}
TEMPLATE_ROOT={{template_root}}
TEMPLATE_DOMAIN={{template_domain}}
SITE_ROOT="/www/wwwroot/$DOMAIN"
NEW_VHOST=""

if [[ "$(id -u)" -ne 0 ]]; then
    echo "需要 root 或已配置 NOPASSWD sudo 的部署账号" >&2
    exit 20
fi

# 域名只允许主机名字符，且不能是点号结尾或连续点号，避免拼接出危险路径
if [[ ! "$DOMAIN" =~ ^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$ ]] || [[ "$DOMAIN" == *..* ]]; then
    echo "站点域名不合法" >&2
    exit 21
fi

case "$SITE_ROOT" in
  /www/wwwroot/*) ;;
  *) echo "站点目录不在允许范围内" >&2; exit 22 ;;
esac

if [[ ! -d "$TEMPLATE_ROOT" || ! -f "$TEMPLATE_ROOT/wp-config.php" ]]; then
    echo "站点模板不存在或不完整：$TEMPLATE_ROOT" >&2
    exit 23
fi

if [[ "$TEMPLATE_ROOT" == "$SITE_ROOT" ]]; then
    echo "新站点目录不能与模板站点相同" >&2
    exit 24
fi

if [[ -e "$SITE_ROOT" ]]; then
    echo "站点目录已存在：$SITE_ROOT" >&2
    exit 25
fi

# 从模板 wp-config.php 读取数据库名与表前缀；只接受安全标识符
TEMPLATE_DB="$(sed -nE "s/.*define\([[:space:]]*['\"]DB_NAME['\"][[:space:]]*,[[:space:]]*['\"]([A-Za-z0-9_]+)['\"].*/\1/p" "$TEMPLATE_ROOT/wp-config.php" | head -n1)"
TABLE_PREFIX="$(sed -nE "s/.*\\\$table_prefix[[:space:]]*=[[:space:]]*['\"]([A-Za-z0-9_]+)['\"].*/\1/p" "$TEMPLATE_ROOT/wp-config.php" | head -n1)"

if [[ -z "$TEMPLATE_DB" ]] || [[ ! "$TEMPLATE_DB" =~ ^[A-Za-z0-9_]+$ ]]; then
    echo "无法从模板读取数据库名，已停止创建" >&2
    exit 26
fi

if [[ -z "$TABLE_PREFIX" ]]; then
    TABLE_PREFIX="wp_"
fi

if [[ ! "$TABLE_PREFIX" =~ ^[A-Za-z0-9_]+$ ]]; then
    echo "模板表前缀不合法，已停止创建" >&2
    exit 27
fi

# 数据库名与用户由域名哈希推导，避免超长与特殊字符；密码只在服务器内使用
HASH="$(printf '%s' "$DOMAIN" | sha256sum | cut -c1-20)"
DB_NAME="wp_${HASH}"
DB_USER="wp_${HASH:0:16}"
DB_PASSWORD="$(openssl rand -hex 16)"
NEW_VHOST="/www/server/panel/vhost/nginx/$DOMAIN.conf"

if mysql -N -B -e "SHOW DATABASES LIKE '$DB_NAME';" 2>/dev/null | grep -q .; then
    echo "数据库已存在：$DB_NAME" >&2
    exit 28
fi

# 任一步骤失败都回滚本次创建的目录、数据库与用户，避免留下半成品
cleanup() {
    local status=$?
    if [[ $status -ne 0 ]]; then
        mysql -e "DROP DATABASE IF EXISTS \`$DB_NAME\`;" >/dev/null 2>&1 || true
        mysql -e "DROP USER IF EXISTS '$DB_USER'@'localhost';" >/dev/null 2>&1 || true
        rm -rf "$SITE_ROOT"
        if [[ -n "$NEW_VHOST" ]]; then
            rm -f "$NEW_VHOST"
        fi
        echo "站点创建失败，已回滚服务器变更" >&2
    fi
}
trap cleanup EXIT

cp -a "$TEMPLATE_ROOT" "$SITE_ROOT"

# 用新库信息替换 wp-config.php 中的数据库常量；密码不输出到日志
WP_CONFIG_PATH="$SITE_ROOT/wp-config.php" \
NEW_DB_NAME="$DB_NAME" \
NEW_DB_USER="$DB_USER" \
NEW_DB_PASSWORD="$DB_PASSWORD" \
php <<'PHP'
<?php
$file = (string) getenv('WP_CONFIG_PATH');
$values = [
    'DB_NAME' => (string) getenv('NEW_DB_NAME'),
    'DB_USER' => (string) getenv('NEW_DB_USER'),
    'DB_PASSWORD' => (string) getenv('NEW_DB_PASSWORD'),
];
$config = file_get_contents($file);

if ($config === false) {
    fwrite(STDERR, "无法读取 wp-config.php\n");
    exit(10);
}

foreach ($values as $key => $value) {
    $pattern = '/define\(\s*([\'"])'.preg_quote($key, '/').'\1\s*,\s*([\'"])(?:\\\\.|(?!\2).)*\2\s*\);/s';
    $escaped = addcslashes($value, "\\'\"");
    $config = preg_replace_callback(
        $pattern,
        static fn (array $matches): string => 'define('.$matches[1].$key.$matches[1].', '.$matches[2].$escaped.$matches[2].');',
        $config,
        1,
        $count,
    );

    if ($config === null || $count !== 1) {
        fwrite(STDERR, "无法更新数据库配置：{$key}\n");
        exit(11);
    }
}

if (file_put_contents($file, $config) === false) {
    fwrite(STDERR, "无法写入 wp-config.php\n");
    exit(12);
}
PHP

# SQL 经 stdin 传给 mysql，避免数据库密码出现在进程参数中
mysql <<SQL
CREATE DATABASE \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASSWORD';
ALTER USER '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASSWORD';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
FLUSH PRIVILEGES;
SQL

# 复制模板数据后把站点地址切到新域名，保证首页与后台不再指向模板站
mysqldump --single-transaction "$TEMPLATE_DB" | mysql "$DB_NAME"

if mysql -N -B -e "SHOW TABLES LIKE '${TABLE_PREFIX}options';" "$DB_NAME" | grep -q .; then
    mysql "$DB_NAME" -e "UPDATE \`${TABLE_PREFIX}options\` SET option_value='http://$DOMAIN' WHERE option_name IN ('siteurl','home');"
fi

# 以站点标识作为后台管理员用户名，密码统一重置，保证新站后台可直接登录
SITE_ROOT="$SITE_ROOT" \
SITE_DOMAIN="$DOMAIN" \
SITE_ADMIN_USER={{site_name}} \
SITE_ADMIN_PASSWORD=123123 \
php <<'PHP'
<?php
$root = (string) getenv('SITE_ROOT');
$domain = (string) getenv('SITE_DOMAIN');
$login = (string) getenv('SITE_ADMIN_USER');
$password = (string) getenv('SITE_ADMIN_PASSWORD');

require $root.'/wp-load.php';

$user = get_user_by('login', $login);

if ($user !== false) {
    wp_set_password($password, (int) $user->get('ID'));
    (new WP_User((int) $user->get('ID')))->set_role('administrator');
} else {
    $userId = wp_create_user($login, $password, $login.'@'.$domain);

    if (is_wp_error($userId)) {
        fwrite(STDERR, '设置后台管理员失败：'.$userId->get_error_message()."\n");
        exit(31);
    }

    (new WP_User((int) $userId))->set_role('administrator');
}
PHP

# 优先复制模板站点的宝塔 Nginx 配置；缺失时按最小可用配置生成
TEMPLATE_VHOST="/www/server/panel/vhost/nginx/$TEMPLATE_DOMAIN.conf"

if [[ -f "$TEMPLATE_VHOST" ]]; then
    sed "s/$TEMPLATE_DOMAIN/$DOMAIN/g" "$TEMPLATE_VHOST" > "$NEW_VHOST"
else
    PHP_SOCK="$(ls -1 /tmp/php-cgi-*.sock 2>/dev/null | head -n1 || true)"
    if [[ -z "$PHP_SOCK" ]]; then
        PHP_SOCK="/run/php/php-fpm.sock"
    fi

    cat > "$NEW_VHOST" <<NGINX
server {
    listen 80;
    server_name $DOMAIN;
    root $SITE_ROOT;
    index index.php index.html;

    location / {
        try_files \$uri \$uri/ /index.php?\$args;
    }

    location ~ \.php\$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        fastcgi_pass unix:$PHP_SOCK;
    }
}
NGINX
fi

if id www >/dev/null 2>&1; then
    chown -R www:www "$SITE_ROOT"
fi

nginx -t >/dev/null
systemctl reload nginx

printf 'SHOPAGENT_SITE_CREATED=%s\n' "$DOMAIN"
