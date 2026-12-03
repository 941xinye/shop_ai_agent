#!/usr/bin/env bash
set -Eeuo pipefail

DOMAIN={{domain}}
SITE_ROOT="/www/wwwroot/$DOMAIN"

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

# 从 wp-config.php 读取数据库名与表前缀；只接受安全标识符
DB_NAME=""
TABLE_PREFIX="wp_"
if [[ -f "$SITE_ROOT/wp-config.php" ]]; then
    DB_NAME="$(sed -nE "s/.*define\([[:space:]]*['\"]DB_NAME['\"][[:space:]]*,[[:space:]]*['\"]([A-Za-z0-9_]+)['\"].*/\1/p" "$SITE_ROOT/wp-config.php" | head -n1)"
    PARSED_PREFIX="$(sed -nE "s/.*\\\$table_prefix[[:space:]]*=[[:space:]]*['\"]([A-Za-z0-9_]+)['\"].*/\1/p" "$SITE_ROOT/wp-config.php" | head -n1)"
    if [[ -n "$PARSED_PREFIX" ]]; then
        TABLE_PREFIX="$PARSED_PREFIX"
    fi
fi

if [[ -n "$DB_NAME" ]]; then
    if [[ ! "$DB_NAME" =~ ^[A-Za-z0-9_]+$ ]] || [[ ! "$TABLE_PREFIX" =~ ^[A-Za-z0-9_]+$ ]]; then
        echo "数据库名或表前缀不合法，已停止删除" >&2
        exit 23
    fi

    # 服务器侧再次确认无产品数据（含草稿与待审），接口判断之外的安全兜底
    PRODUCT_COUNT="$(mysql -N -B -e "SELECT COUNT(*) FROM \`$DB_NAME\`.\`${TABLE_PREFIX}posts\` WHERE post_type='product' AND post_status NOT IN ('trash','auto-draft');" 2>/dev/null || true)"
    if [[ -z "$PRODUCT_COUNT" ]]; then
        echo "无法查询站点产品数据，已停止删除" >&2
        exit 24
    fi
    if [[ "$PRODUCT_COUNT" != "0" ]]; then
        echo "站点仍有 $PRODUCT_COUNT 条产品数据，已停止删除" >&2
        exit 24
    fi

    mysql -e "DROP DATABASE IF EXISTS \`$DB_NAME\`;"
fi

# 同时兼容系统 Nginx 与宝塔面板的站点配置位置
rm -f "/etc/nginx/sites-enabled/$DOMAIN.conf" "/etc/nginx/sites-available/$DOMAIN.conf"
rm -f "/www/server/panel/vhost/nginx/$DOMAIN.conf"
rm -rf "$SITE_ROOT"

nginx -t >/dev/null
systemctl reload nginx

printf 'SHOPAGENT_SITE_DELETED=%s\n' "$DOMAIN"
