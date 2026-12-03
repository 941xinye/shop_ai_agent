#!/usr/bin/env bash
set -Eeuo pipefail

DOMAIN={{domain}}
DEPLOY_USER={{username}}

if [[ "$(id -u)" -ne 0 ]]; then
    echo "cPanel 安装必须使用 root" >&2
    exit 30
fi
if [[ ! -r /etc/os-release ]]; then
    echo "无法识别操作系统" >&2
    exit 31
fi
. /etc/os-release
case "${ID:-}" in
    almalinux|rocky|rhel|cloudlinux) ;;
    *) echo "此固定模板仅支持 cPanel 官方兼容的 Enterprise Linux" >&2; exit 32 ;;
esac

if [[ ! -x /usr/local/cpanel/scripts/upcp ]]; then
    yum install -y perl curl
    INSTALLER="$(mktemp /root/shopagent-cpanel-install.XXXXXX.sh)"
    curl --fail --proto '=https' --tlsv1.2 --location 'https://securedownloads.cpanel.net/latest' --output "$INSTALLER"
    sh "$INSTALLER"
    rm -f "$INSTALLER"
fi

CPANEL_USER="$(printf '%s' "$DOMAIN" | cut -d. -f1 | tr '[:upper:]' '[:lower:]' | tr -cd 'a-z0-9' | cut -c1-8)"
if [[ -z "$CPANEL_USER" ]]; then
    echo "无法从域名生成合法 cPanel 用户名" >&2
    exit 33
fi
if ACCOUNT_SUMMARY="$(/usr/sbin/whmapi1 accountsummary user="$CPANEL_USER" 2>/dev/null)"; then
    ACTUAL_DOMAIN="$(printf '%s\n' "$ACCOUNT_SUMMARY" | awk '$1 == "domain:" { print $2; exit }')"
    if [[ -z "$ACTUAL_DOMAIN" ]]; then
        echo "无法确认现有 cPanel 账号绑定的域名" >&2
        exit 34
    fi
    if [[ "${ACTUAL_DOMAIN,,}" != "${DOMAIN,,}" ]]; then
        echo "账号名已被其他域名使用：$CPANEL_USER ($ACTUAL_DOMAIN)" >&2
        exit 35
    fi
else
    /usr/sbin/whmapi1 createacct username="$CPANEL_USER" domain="$DOMAIN"
fi
/usr/sbin/whmapi1 php_get_system_default_version >/dev/null
printf 'cPanel 环境校验完成：%s，账号：%s\n' "$DOMAIN" "$CPANEL_USER"
