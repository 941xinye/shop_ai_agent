const fs = require('node:fs');
const http = require('node:http');
const https = require('node:https');

// Integration tests can run a second, isolated pair of loopback listeners.
const upstreamPort = Number(process.argv[2] ?? 19942);
const listenPort = Number(process.argv[3] ?? 19943);

const credentials = {
    key: fs.readFileSync('key.pem'),
    cert: fs.readFileSync('cert.pem'),
};

https.createServer(credentials, (req, res) => {
    const proxy = http.request({
        host: '127.0.0.1',
        port: upstreamPort,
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
}).listen(listenPort, '127.0.0.1');
