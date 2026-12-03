#!/usr/bin/env bash
set -Eeuo pipefail

DOMAIN={{domain}}
TEMPLATE_ROOT={{template_root}}
TEMPLATE_DOMAIN={{template_domain}}
TEMPLATE_EXPLICIT={{template_explicit}}
SITE_ROOT="/www/wwwroot/$DOMAIN"
# 自动登记模板站位置；后续建站在配置模板缺失时优先复用该站点
TEMPLATE_STATE_FILE="/www/wwwroot/.shopagent-site-template"
NEW_VHOST=""
TEMPLATE_SOURCE="copy"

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

if [[ -e "$SITE_ROOT" ]]; then
    echo "站点目录已存在：$SITE_ROOT" >&2
    exit 25
fi

# 目录必须存在且包含 wp-config.php 才可作为模板复制
template_is_valid() {
    local root="$1"
    [[ -n "$root" ]] && [[ -d "$root" ]] && [[ -f "$root/wp-config.php" ]]
}

# 读取自动登记的模板站；标记文件只接受 /www/wwwroot 下的安全路径与合法域名
read_template_state() {
    [[ -f "$TEMPLATE_STATE_FILE" ]] || return 1

    local path domain
    path="$(sed -nE 's/^path=(.*)$/\1/p' "$TEMPLATE_STATE_FILE" | head -n1)"
    domain="$(sed -nE 's/^domain=(.*)$/\1/p' "$TEMPLATE_STATE_FILE" | head -n1)"

    if [[ ! "$path" =~ ^/www/wwwroot/[A-Za-z0-9._/-]+$ ]] || [[ "$path" == *..* ]]; then
        return 1
    fi

    if [[ ! "$domain" =~ ^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$ ]] || [[ "$domain" == *..* ]]; then
        return 1
    fi

    if ! template_is_valid "$path"; then
        return 1
    fi

    TEMPLATE_ROOT="$path"
    TEMPLATE_DOMAIN="$domain"

    return 0
}

# 建站时显式选择的模板站必须可用；未显式选择时按默认模板站处理
if [[ "$TEMPLATE_EXPLICIT" == "1" ]]; then
    if ! template_is_valid "$TEMPLATE_ROOT"; then
        echo "所选模板站不存在或不完整：$TEMPLATE_ROOT" >&2
        exit 23
    fi

    TEMPLATE_SOURCE="selected"
else
    # 默认模板站优先使用显式登记（可由「设置模板站」更改），其次使用配置模板，最后从头创建
    if read_template_state; then
        TEMPLATE_SOURCE="marker"
    elif template_is_valid "$TEMPLATE_ROOT"; then
        TEMPLATE_SOURCE="copy"
    else
        TEMPLATE_SOURCE="fresh"
    fi
fi

TEMPLATE_DB=""
TABLE_PREFIX="wp_"

if [[ "$TEMPLATE_SOURCE" != "fresh" ]]; then
    if [[ "$TEMPLATE_ROOT" == "$SITE_ROOT" ]]; then
        echo "新站点目录不能与模板站点相同" >&2
        exit 24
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

# 宝塔安装的 MySQL root 默认带密码：优先复用面板保存的 root 密码连接，
# 面板不可用时回退到无密码连接（auth_socket 等场景）。
MYSQL_CNF=""

bt_mysql_root_password() {
    local panel="/www/server/panel" python password

    [[ -d "$panel" ]] || return 1

    for python in "$panel/pyenv/bin/python" "$panel/pyenv/bin/python3" python3; do
        command -v "$python" >/dev/null 2>&1 || continue

        password="$(
            cd "$panel" 2>/dev/null && "$python" - <<'PY' 2>/dev/null
import sys
sys.path.insert(0, 'class')
try:
    import public
    value = public.M('config').where('id=?', (1,)).getField('mysql_root')
    print('SHOPAGENT_MYSQL_ROOT=' + ('' if value is None else str(value)))
except Exception:
    pass
PY
        )"
        password="$(printf '%s\n' "$password" | sed -n 's/^SHOPAGENT_MYSQL_ROOT=//p' | head -n1)"

        if [[ -n "$password" ]]; then
            printf '%s' "$password"

            return 0
        fi
    done

    return 1
}

MYSQL_ROOT_PASSWORD=""

if ! mysql -N -B -e 'SELECT 1' >/dev/null 2>&1; then
    MYSQL_ROOT_PASSWORD="$(bt_mysql_root_password || true)"

    if [[ -z "$MYSQL_ROOT_PASSWORD" ]]; then
        for FILE in /www/server/panel/data/default.pl /www/server/panel/data/mysql_root.pl; do
            if [[ -r "$FILE" ]]; then
                MYSQL_ROOT_PASSWORD="$(head -n1 "$FILE" | tr -d '\r\n')"
                [[ -n "$MYSQL_ROOT_PASSWORD" ]] && break
            fi
        done
    fi

    if [[ -z "$MYSQL_ROOT_PASSWORD" ]]; then
        echo "无法连接 MySQL：未找到宝塔保存的 root 密码，请确认面板可正常管理数据库" >&2
        exit 32
    fi

    # 密码只写入仅 root 可读的临时配置，避免出现在进程参数与输出中
    MYSQL_CNF="$(mktemp)"
    chmod 600 "$MYSQL_CNF"
    printf '[client]\nuser="root"\npassword="%s"\n' "${MYSQL_ROOT_PASSWORD//\"/\\\"}" > "$MYSQL_CNF"

    if ! mysql --defaults-extra-file="$MYSQL_CNF" -N -B -e 'SELECT 1' >/dev/null 2>&1; then
        rm -f "$MYSQL_CNF"
        echo "MySQL root 认证失败：宝塔保存的密码无法连接 MySQL，请在面板核对 root 密码" >&2
        exit 32
    fi
fi

mysql_run() {
    if [[ -n "$MYSQL_CNF" ]]; then
        mysql --defaults-extra-file="$MYSQL_CNF" "$@"
    else
        mysql "$@"
    fi
}

mysqldump_run() {
    if [[ -n "$MYSQL_CNF" ]]; then
        mysqldump --defaults-extra-file="$MYSQL_CNF" "$@"
    else
        mysqldump "$@"
    fi
}

# 仅回滚本次建站真正开始后产生的变更，避免误删已存在的数据库
ROLLBACK=0

# 任一步骤失败都回滚本次创建的目录、数据库与用户，避免留下半成品
cleanup() {
    local status=$?

    if [[ $status -ne 0 && "$ROLLBACK" -eq 1 ]]; then
        mysql_run -e "DROP DATABASE IF EXISTS \`$DB_NAME\`;" >/dev/null 2>&1 || true
        mysql_run -e "DROP USER IF EXISTS '$DB_USER'@'localhost';" >/dev/null 2>&1 || true
        rm -rf "$SITE_ROOT"
        if [[ -n "$NEW_VHOST" ]]; then
            rm -f "$NEW_VHOST"
        fi
        # 本次已登记的模板站随站点一起删除，避免标记指向不存在的目录
        if [[ -f "$TEMPLATE_STATE_FILE" ]]; then
            MARKER_DOMAIN="$(sed -nE 's/^domain=(.*)$/\1/p' "$TEMPLATE_STATE_FILE" | head -n1)"
            if [[ "$MARKER_DOMAIN" == "$DOMAIN" ]]; then
                rm -f "$TEMPLATE_STATE_FILE"
            fi
        fi
        echo "站点创建失败，已回滚服务器变更" >&2
    fi

    # 回滚仍需使用凭据文件，必须最后清理
    if [[ -n "$MYSQL_CNF" ]]; then
        rm -f "$MYSQL_CNF"
    fi
}
trap cleanup EXIT

if mysql_run -N -B -e "SHOW DATABASES LIKE '$DB_NAME';" 2>/dev/null | grep -q .; then
    echo "数据库已存在：$DB_NAME" >&2
    exit 28
fi

ROLLBACK=1

# SQL 经 stdin 传给 mysql，避免数据库密码出现在进程参数中
mysql_run <<SQL
CREATE DATABASE \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASSWORD';
ALTER USER '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASSWORD';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
FLUSH PRIVILEGES;
SQL

if [[ "$TEMPLATE_SOURCE" == "fresh" ]]; then
    # 无站点模板：下载官方 WordPress 并安装到新站点目录，随后登记为模板站
    if ! command -v curl >/dev/null 2>&1; then
        echo "服务器缺少 curl，无法从头创建 WordPress" >&2
        exit 29
    fi

    WORDPRESS_DOWNLOADED=0
    for WORDPRESS_URL in "https://cn.wordpress.org/latest-zh_CN.tar.gz" "https://wordpress.org/latest.tar.gz"; do
        # 上一次下载可能留下半成品，重试前先清理
        rm -rf "$SITE_ROOT"
        mkdir -p "$SITE_ROOT"

        if curl --fail --proto '=https' --tlsv1.2 --location --silent --show-error --retry 2 --retry-delay 2 "$WORDPRESS_URL" \
            | tar -xz -C "$SITE_ROOT" --strip-components=1; then
            WORDPRESS_DOWNLOADED=1
            break
        fi
    done

    if [[ "$WORDPRESS_DOWNLOADED" -ne 1 ]] || [[ ! -f "$SITE_ROOT/wp-load.php" ]]; then
        echo "无法下载或解压 WordPress 安装包，请检查服务器网络后重试" >&2
        exit 29
    fi

    # 生成最小可用的 wp-config.php；数据库密码与安全密钥只写入服务器
    SITE_ROOT="$SITE_ROOT" DB_NAME="$DB_NAME" DB_USER="$DB_USER" DB_PASSWORD="$DB_PASSWORD" php <<'PHP'
<?php
$root = (string) getenv('SITE_ROOT');
$escape = static fn (string $value): string => addcslashes($value, "\\'");
$chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!@#$%^&*()-_ []{}<>~`+=,.;:/?|';
$random = static function (int $length) use ($chars): string {
    $max = strlen($chars) - 1;
    $value = '';

    for ($i = 0; $i < $length; $i++) {
        $value .= $chars[random_int(0, $max)];
    }

    return $value;
};

$config = "<?php\n";
$config .= "define('DB_NAME', '".$escape((string) getenv('DB_NAME'))."');\n";
$config .= "define('DB_USER', '".$escape((string) getenv('DB_USER'))."');\n";
$config .= "define('DB_PASSWORD', '".$escape((string) getenv('DB_PASSWORD'))."');\n";
$config .= "define('DB_HOST', 'localhost');\n";
$config .= "define('DB_CHARSET', 'utf8mb4');\n";
$config .= "define('DB_COLLATE', '');\n\n";

foreach (['AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT'] as $key) {
    $config .= "define('$key', '".$escape($random(64))."');\n";
}

$config .= "\n\$table_prefix = 'wp_';\n\n";
$config .= "define('WP_DEBUG', false);\n\n";
$config .= "if (! defined('ABSPATH')) {\n    define('ABSPATH', __DIR__ . '/');\n}\n\n";
$config .= "require_once ABSPATH . 'wp-settings.php';\n";

if (file_put_contents($root.'/wp-config.php', $config) === false) {
    fwrite(STDERR, "无法写入 wp-config.php\n");
    exit(12);
}
PHP

    # 通过 WordPress 自带安装流程创建数据表、默认内容与管理员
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

define('WP_INSTALLING', true);
$_SERVER['HTTP_HOST'] = $domain;
$_SERVER['SERVER_NAME'] = $domain;
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['HTTPS'] = '';

require $root.'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/upgrade.php';

$result = wp_install($domain, $login, $login.'@'.$domain, true, '', $password);

if (! is_array($result) || empty($result['user_id'])) {
    fwrite(STDERR, "WordPress 安装未完成\n");
    exit(40);
}
PHP
else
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

    # 复制模板数据后把站点地址切到新域名，保证首页与后台不再指向模板站
    mysqldump_run --single-transaction "$TEMPLATE_DB" | mysql_run "$DB_NAME"
fi

if mysql_run -N -B -e "SHOW TABLES LIKE '${TABLE_PREFIX}options';" "$DB_NAME" | grep -q .; then
    mysql_run "$DB_NAME" -e "UPDATE \`${TABLE_PREFIX}options\` SET option_value='http://$DOMAIN' WHERE option_name IN ('siteurl','home');"
fi

if [[ "$TEMPLATE_SOURCE" == "fresh" ]]; then
    # 模板站需要可复用的 WooCommerce 能力，安装并启用官方插件
    WOOCOMMERCE_ZIP="$(mktemp /tmp/shopagent-woocommerce.XXXXXX)"

    if ! curl --fail --proto '=https' --tlsv1.2 --location --silent --show-error --retry 2 --retry-delay 2 \
        "https://downloads.wordpress.org/plugin/woocommerce.latest-stable.zip" --output "$WOOCOMMERCE_ZIP"; then
        rm -f "$WOOCOMMERCE_ZIP"
        echo "无法下载 WooCommerce 插件，请检查服务器网络后重试" >&2
        exit 30
    fi

    if ! php -r '
$zip = $argv[1];
$destination = $argv[2];
if (! class_exists("ZipArchive")) {
    fwrite(STDERR, "PHP 缺少 zip 扩展\n");
    exit(1);
}
$archive = new ZipArchive();
if ($archive->open($zip) !== true) {
    fwrite(STDERR, "无法打开 WooCommerce 安装包\n");
    exit(2);
}
if (! $archive->extractTo($destination)) {
    fwrite(STDERR, "无法解压 WooCommerce 安装包\n");
    exit(3);
}
$archive->close();
' "$WOOCOMMERCE_ZIP" "$SITE_ROOT/wp-content/plugins"; then
        rm -f "$WOOCOMMERCE_ZIP"
        echo "无法解压 WooCommerce 插件，已停止创建" >&2
        exit 30
    fi

    rm -f "$WOOCOMMERCE_ZIP"

    SITE_ROOT="$SITE_ROOT" php <<'PHP'
<?php
$root = (string) getenv('SITE_ROOT');

require $root.'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/plugin.php';

$result = activate_plugin('woocommerce/woocommerce.php');

if (is_wp_error($result)) {
    fwrite(STDERR, '启用 WooCommerce 失败：'.$result->get_error_message()."\n");
    exit(41);
}
PHP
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

if [[ "$TEMPLATE_SOURCE" == "fresh" ]]; then
    # 登记本次从头创建的站点为模板站，后续建站直接复用
    TEMPLATE_ROOT="$SITE_ROOT"
    TEMPLATE_DOMAIN="$DOMAIN"
    TEMPLATE_STATE_TMP="${TEMPLATE_STATE_FILE}.$$"

    if printf 'path=%s\ndomain=%s\n' "$TEMPLATE_ROOT" "$TEMPLATE_DOMAIN" > "$TEMPLATE_STATE_TMP" \
        && mv "$TEMPLATE_STATE_TMP" "$TEMPLATE_STATE_FILE"; then
        :
    else
        rm -f "$TEMPLATE_STATE_TMP"
        echo "警告：无法登记站点模板，后续建站将重新创建模板" >&2
    fi
fi

printf 'SHOPAGENT_SITE_TEMPLATE_SOURCE=%s\n' "$TEMPLATE_SOURCE"
printf 'SHOPAGENT_SITE_TEMPLATE=%s\n' "$TEMPLATE_DOMAIN"
printf 'SHOPAGENT_SITE_CREATED=%s\n' "$DOMAIN"
