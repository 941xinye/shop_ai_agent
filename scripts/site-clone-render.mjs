import { launchBrowser } from './site-clone-browser.mjs';
import { readFileSync } from 'node:fs';
const { url, html, assets, limit, executablePath } = JSON.parse(readFileSync(0, 'utf8'));
const browser = await launchBrowser(executablePath);
try {
    const context = await browser.newContext({
        offline: true, serviceWorkers: 'block', acceptDownloads: false,
    });
    const missing = new Set();
    const page = await context.newPage();
    const origin = new URL(url).origin;
    let initial = true;
    await context.routeWebSocket('**/*', socket => socket.close());
    await context.route('**/*', async route => {
        const req = route.request();
        if (initial && req.isNavigationRequest()) {
            initial = false;
            return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html });
        }
        if (req.method() !== 'GET' || !['script', 'fetch', 'xhr'].includes(req.resourceType())
            || new URL(req.url()).origin !== origin || req.url().length > 2048) {
            return route.abort();
        }
        const asset = assets[req.url()];
        if (asset) {
            return route.fulfill({ contentType: asset.type, body: Buffer.from(asset.data, 'base64') });
        }
        if (missing.size < 12) missing.add(req.url());
        return route.abort();
    });
    await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 6000 });
    await page.waitForTimeout(missing.size ? 150 : 1200);
    const body = await page.content();
    if (Buffer.byteLength(body) > limit) throw Error('DOM size limit');
    process.stdout.write(JSON.stringify({ body, missing: [...missing] }));
} finally {
    await browser.close();
}
