<?php

// The loopback fixture serves only predefined responses, never arbitrary paths.
if (PHP_SAPI !== 'cli-server') {
    exit(1);
}
foreach (json_decode(file_get_contents('pages.json'), true, flags: JSON_THROW_ON_ERROR) as $url => $page) {
    if ($_SERVER['REQUEST_URI'] === '/'.hash('sha256', $url)) {
        http_response_code($page['status']);
        header('Content-Type: '.$page['headers']['content-type']);
        echo $page['body'];
        exit;
    }
}
http_response_code(404);
