<?php

/**
 * 测试用伪 sidecar：分片写出 NDJSON 请求，并把 stdin 收到的响应落盘。
 *
 * argv[1] JSON 请求数组
 * argv[2] 响应落盘文件
 * argv[3] 收到多少条响应后退出
 */
$requests = json_decode($argv[1] ?? '[]', true, 512, JSON_THROW_ON_ERROR);
$sink = (string) ($argv[2] ?? '');
$expected = (int) ($argv[3] ?? 1);
$handle = fopen($sink, 'ab');
$start = hrtime(true);

foreach ($requests as $request) {
    $line = json_encode($request, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $cut = intdiv(strlen($line), 2);

    // 故意拆成两次写出，覆盖半个 JSON 行的缓冲重组
    fwrite(STDOUT, substr($line, 0, $cut));
    fflush(STDOUT);
    usleep(2000);
    fwrite(STDOUT, substr($line, $cut)."\n");
    fflush(STDOUT);
}

$received = 0;

while ($received < $expected && ($line = fgets(STDIN)) !== false) {
    fwrite($handle, sprintf("%.3f\t%s\n", (hrtime(true) - $start) / 1e9, rtrim($line, "\r\n")));
    fflush($handle);
    $received++;
}

fclose($handle);
exit(0);
