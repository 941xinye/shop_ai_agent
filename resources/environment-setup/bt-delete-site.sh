#!/usr/bin/env bash
set -Eeuo pipefail

DOMAIN={{domain}}
SITE_ROOT="/www/wwwroot/$DOMAIN"
# 一键建站自动登记的模板站标记；删除模板站时同步清理
TEMPLATE_STATE_FILE="/www/wwwroot/.shopagent-site-template"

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

# 从 wp-config.php 读取数据库名、表前缀与站点数据库账号。
# 宝塔环境的 MySQL root 通常需要密码，改用站点自身的数据库账号执行查询与删库。
DB_NAME=""
TABLE_PREFIX="wp_"
DB_USER=""
DB_PASSWORD=""
DB_HOST="localhost"
DB_PORT=""
if [[ -f "$SITE_ROOT/wp-config.php" ]]; then
    DB_NAME="$(sed -nE "s/.*define\([[:space:]]*['\"]DB_NAME['\"][[:space:]]*,[[:space:]]*['\"]([A-Za-z0-9_]+)['\"].*/\1/p" "$SITE_ROOT/wp-config.php" | head -n1)"
    PARSED_PREFIX="$(sed -nE "s/.*\\\$table_prefix[[:space:]]*=[[:space:]]*['\"]([A-Za-z0-9_]+)['\"].*/\1/p" "$SITE_ROOT/wp-config.php" | head -n1)"
    if [[ -n "$PARSED_PREFIX" ]]; then
        TABLE_PREFIX="$PARSED_PREFIX"
    fi
    DB_USER="$(sed -nE "s/.*define\([[:space:]]*['\"]DB_USER['\"][[:space:]]*,[[:space:]]*['\"]([^'\"]+)['\"].*/\1/p" "$SITE_ROOT/wp-config.php" | head -n1)"
    DB_PASSWORD="$(sed -nE "s/.*define\([[:space:]]*['\"]DB_PASSWORD['\"][[:space:]]*,[[:space:]]*['\"]([^'\"]*)['\"].*/\1/p" "$SITE_ROOT/wp-config.php" | head -n1)"
    PARSED_HOST="$(sed -nE "s/.*define\([[:space:]]*['\"]DB_HOST['\"][[:space:]]*,[[:space:]]*['\"]([^'\"]+)['\"].*/\1/p" "$SITE_ROOT/wp-config.php" | head -n1)"
    if [[ -n "$PARSED_HOST" ]]; then
        DB_HOST="${PARSED_HOST%%:*}"
        PARSED_PORT="${PARSED_HOST#*:}"
        if [[ -n "$DB_HOST" && "$PARSED_PORT" != "$PARSED_HOST" && "$PARSED_PORT" =~ ^[0-9]+$ ]]; then
            DB_PORT="$PARSED_PORT"
        fi
    fi
fi

# 数据库密码只写入仅 root 可读的临时配置文件，不出现在进程参数中
MYSQL_CNF=""
cleanup_mysql_cnf() {
    if [[ -n "$MYSQL_CNF" ]]; then
        rm -f "$MYSQL_CNF"
    fi
}
trap cleanup_mysql_cnf EXIT

if [[ -n "$DB_USER" ]]; then
    MYSQL_CNF="$(mktemp)"
    chmod 600 "$MYSQL_CNF"
    ESCAPED_USER="${DB_USER//\\/\\\\}"
    ESCAPED_USER="${ESCAPED_USER//\"/\\\"}"
    ESCAPED_PASSWORD="${DB_PASSWORD//\\/\\\\}"
    ESCAPED_PASSWORD="${ESCAPED_PASSWORD//\"/\\\"}"
    ESCAPED_HOST="${DB_HOST//\\/\\\\}"
    ESCAPED_HOST="${ESCAPED_HOST//\"/\\\"}"
    {
        printf '[client]\n'
        printf 'user="%s"\n' "$ESCAPED_USER"
        printf 'password="%s"\n' "$ESCAPED_PASSWORD"
        printf 'host="%s"\n' "$ESCAPED_HOST"
        if [[ -n "$DB_PORT" ]]; then
            printf 'port="%s"\n' "$DB_PORT"
        fi
    } > "$MYSQL_CNF"
fi

mysql_run() {
    if [[ -n "$MYSQL_CNF" ]]; then
        mysql --defaults-extra-file="$MYSQL_CNF" "$@"
    else
        mysql "$@"
    fi
}

if [[ -n "$DB_NAME" ]]; then
    if [[ ! "$DB_NAME" =~ ^[A-Za-z0-9_]+$ ]] || [[ ! "$TABLE_PREFIX" =~ ^[A-Za-z0-9_]+$ ]]; then
        echo "数据库名或表前缀不合法，已停止删除" >&2
        exit 23
    fi

    # 服务器侧再次确认无产品数据（含草稿与待审），接口判断之外的安全兜底
    PRODUCT_COUNT="$(mysql_run -N -B -e "SELECT COUNT(*) FROM \`$DB_NAME\`.\`${TABLE_PREFIX}posts\` WHERE post_type='product' AND post_status NOT IN ('trash','auto-draft');" 2>/dev/null || true)"
    if [[ -z "$PRODUCT_COUNT" ]]; then
        echo "无法查询站点产品数据，已停止删除" >&2
        exit 24
    fi
    if [[ "$PRODUCT_COUNT" != "0" ]]; then
        echo "站点仍有 $PRODUCT_COUNT 条产品数据，已停止删除" >&2
        exit 24
    fi

    mysql_run -e "DROP DATABASE IF EXISTS \`$DB_NAME\`;"
fi

# 同时兼容系统 Nginx 与宝塔面板的站点配置位置
rm -f "/etc/nginx/sites-enabled/$DOMAIN.conf" "/etc/nginx/sites-available/$DOMAIN.conf"
rm -f "/www/server/panel/vhost/nginx/$DOMAIN.conf"
rm -rf "$SITE_ROOT"

# 删除的站点若为自动登记的模板站，同时清除标记，后续建站会重新创建模板
if [[ -f "$TEMPLATE_STATE_FILE" ]]; then
    MARKER_DOMAIN="$(sed -nE 's/^domain=(.*)$/\1/p' "$TEMPLATE_STATE_FILE" | head -n1)"
    if [[ "$MARKER_DOMAIN" == "$DOMAIN" ]]; then
        rm -f "$TEMPLATE_STATE_FILE"
    fi
fi

nginx -t >/dev/null
systemctl reload nginx

printf 'SHOPAGENT_SITE_DELETED=%s\n' "$DOMAIN"
