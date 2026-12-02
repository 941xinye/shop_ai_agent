<?php

/**
 * 测试用伪消息 worker：读取 NDJSON 请求，延迟后回写响应。
 *
 * argv[1] 每条请求的延迟毫秒数
 * argv[2] 收到的请求落盘文件
 */
$delayMs = (int) ($argv[1] ?? 0);
$sink = (string) ($argv[2] ?? '');
$handle = $sink !== '' ? fopen($sink, 'ab') : null;

while (($line = fgets(STDIN)) !== false) {
    $line = rtrim($line, "\r\n");

    if ($line === '') {
        continue;
    }

    if ($handle !== null) {
        fwrite($handle, $line."\n");
        fflush($handle);
    }

    if ($delayMs > 0) {
        usleep($delayMs * 1000);
    }

    $request = json_decode($line, true, 512, JSON_THROW_ON_ERROR);

    fwrite(STDOUT, json_encode([
        'id' => $request['id'],
        'ok' => true,
        'result' => null,
    ], JSON_THROW_ON_ERROR)."\n");
    fflush(STDOUT);
}

exit(0);
