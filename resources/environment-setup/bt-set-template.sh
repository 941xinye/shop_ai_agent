#!/usr/bin/env bash
set -Eeuo pipefail

DOMAIN={{domain}}
SITE_ROOT="/www/wwwroot/$DOMAIN"
# 一键建站默认模板站标记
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

if [[ ! -f "$SITE_ROOT/wp-config.php" ]]; then
    echo "模板站不存在或不完整：$SITE_ROOT" >&2
    exit 23
fi

# 先写临时文件再原子替换，避免并发建站读到半截标记
TEMPLATE_STATE_TMP="${TEMPLATE_STATE_FILE}.$$"

if ! { printf 'path=%s\ndomain=%s\n' "$SITE_ROOT" "$DOMAIN" > "$TEMPLATE_STATE_TMP" \
    && mv "$TEMPLATE_STATE_TMP" "$TEMPLATE_STATE_FILE"; }; then
    rm -f "$TEMPLATE_STATE_TMP"
    echo "无法写入模板站标记" >&2
    exit 24
fi

printf 'SHOPAGENT_TEMPLATE_SET=%s\n' "$DOMAIN"
