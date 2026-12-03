<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>环境搭建安全凭证</title>
</head>
<body>
<main>
    <h1>一次性安全凭证表单</h1>
    <p>平台：{{ $run->platform }}。链接仅在有效期内可使用，成功提交后立即失效。</p>
    <form method="post" action="{{ $action }}">
        @csrf
        @if (in_array($run->platform, ['bt', 'cpanel'], true))
            <label for="host_public_key">SSH 主机公钥（用于严格校验目标主机）</label><br>
            <textarea id="host_public_key" name="host_public_key" rows="4" required autocomplete="off"></textarea><br>
            <label for="private_key">部署账号 SSH 私钥</label><br>
            <textarea id="private_key" name="private_key" rows="12" required autocomplete="off"></textarea><br>
        @elseif ($run->platform === 'windows')
            <label for="password">WinRM 部署账号密码</label><br>
            <input id="password" name="password" type="password" required autocomplete="new-password"><br>
            <p>WinRM 仅使用 HTTPS，并执行系统默认证书链和主机名校验。</p>
        @endif
        <button type="submit">加密暂存并返回飞书确认</button>
    </form>
</main>
</body>
</html>
