const fs = require('node:fs');
const http = require('node:http');
const https = require('node:https');

const credentials = {
    key: fs.readFileSync('key.pem'),
    cert: fs.readFileSync('cert.pem'),
};

https.createServer(credentials, (req, res) => {
    const proxy = http.request({
        host: '127.0.0.1',
        port: 19942,
        path: req.url,
        method: req.method,
        headers: req.headers,
    }, (upstream) => {
        res.writeHead(upstream.statusCode, upstream.headers);
        upstream.pipe(res);
    });
    proxy.on('error', () => {
        if (!res.headersSent) res.writeHead(502);
        res.end();
    });
    req.pipe(proxy);
}).listen(19943, '127.0.0.1');
