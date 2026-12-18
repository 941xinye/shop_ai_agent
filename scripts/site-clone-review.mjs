import { readFileSync, writeFileSync } from 'node:fs';
import { PNG } from 'pngjs';
import { launchBrowser } from './site-clone-browser.mjs';

const { source, target, path, verify } = JSON.parse(readFileSync(0, 'utf8'));
const browser = await launchBrowser(path);
const widths = [375, 768, 1440];
const mime = { css: 'text/css', png: 'image/png', jpg: 'image/jpeg', jpeg: 'image/jpeg',
    webp: 'image/webp', gif: 'image/gif', svg: 'image/svg+xml' };

// Render both snapshots without network, source JavaScript, cookies or live transactions.
async function open(site) {
    const context = await browser.newContext({ offline: true, javaScriptEnabled: false, serviceWorkers: 'block' });
    const page = await context.newPage();
    let initial = true;
    await page.route('**/*', route => {
        const req = route.request();
        if (initial && req.isNavigationRequest()) {
            initial = false;
            return route.fulfill({ body: site.html, contentType: 'text/html; charset=utf-8',
                headers: { 'Content-Security-Policy': "default-src 'none'; style-src 'unsafe-inline' http: https:; img-src data: http: https:" } });
        }
        const url = new URL(req.url());
        const key = site.local ? url.pathname : req.url();
        if (!['stylesheet', 'image'].includes(req.resourceType()) || !Object.hasOwn(site.assets, key)) return route.abort();
        const type = req.resourceType() === 'stylesheet' ? 'text/css' : mime[url.pathname.split('.').pop()] || 'application/octet-stream';
        return route.fulfill({ body: Buffer.from(site.assets[key], 'base64'), contentType: type });
    });
    await page.goto(site.url, { timeout: 12000 });
    await addStyle(page, '*,*::before,*::after{animation:none!important;transition:none!important;scroll-behavior:auto!important}');
    return page;
}

function addStyle(page, css) {
    return page.evaluateHandle(text => {
        const style = document.createElement('style');
        style.textContent = text;
        document.head.append(style);
        return style;
    }, css);
}

function measure() {
    function box(selector) {
        const el = document.querySelector(selector);
        if (!el || !el.offsetHeight) return null;
        const style = getComputedStyle(el);
        return { height: el.offsetHeight, color: style.color, background: style.backgroundColor,
            size: parseFloat(style.fontSize), align: style.textAlign };
    }
    const hero = '.sa-hero,.hero,.banner,.slideshow,[data-hero],.wp-block-cover';
    const grid = document.querySelector('#featured ul.products') ||
        document.querySelector('.product-grid,.products-grid,[data-product-grid],.products:not(.sa-categories *)');
    const style = grid && getComputedStyle(grid);
    return { overflow: Math.max(0, document.documentElement.scrollWidth - innerWidth),
        grid: style?.display === 'grid' ? {
            columns: style.gridTemplateColumns.split(' ').filter(t => parseFloat(t) > 0).length,
            gap: parseFloat(style.columnGap), top: grid.getBoundingClientRect().top + window.scrollY,
        } : null,
        header: box('header,[role=banner],.site-header,#masthead'), hero: box(hero),
        title: box(':is(' + hero + ') :is(h1,h2)'), footer: box('footer,[role=contentinfo],.site-footer,#colophon') };
}

function propose(from, to, width) {
    const rules = [];
    const emit = (selector, prop, value) => rules.push(selector + '{' + prop + ':' + value + '!important}');
    const regions = { header: '.sa-site-header', hero: '.sa-hero', title: '.sa-hero h1', footer: '.sa-site-footer' };
    for (const [name, selector] of Object.entries(regions)) {
        const a = from[name], b = to[name];
        if (!a || !b) continue;
        for (const prop of ['color', 'background']) {
            if (a[prop] !== b[prop] && /^rgb\(\d+, \d+, \d+\)$/.test(a[prop])) {
                emit(selector, prop === 'background' ? 'background-color' : prop, a[prop]);
            }
        }
        if (name === 'title') {
            if (a.size !== b.size && a.size >= 18 && a.size <= 96) emit(selector, 'font-size', a.size + 'px');
            if (a.align !== b.align && ['center','left','right'].includes(a.align)) emit(selector, 'text-align', a.align);
        } else if (Math.abs(a.height - b.height) > 3 && a.height >= 40 && a.height <= 900) {
            const inner = { header: '.sa-header-inner', hero: '.sa-hero-inner', footer: '.sa-site-footer' }[name];
            emit(inner, 'min-height', a.height + 'px');
        }
    }
    if (from.grid && to.grid) {
        const grid = '.sa-home-sections #featured ul.products';
        const { columns, gap } = from.grid;
        if (columns !== to.grid.columns && columns >= 1 && columns <= (width === 375 ? 3 : 6)) {
            emit(grid, 'grid-template-columns', 'repeat(' + columns + ',minmax(0,1fr))');
        }
        if (Number.isFinite(gap) && gap !== to.grid.gap && gap >= 0 && gap <= 64) emit(grid, 'column-gap', gap + 'px');
    }
    if (to.overflow > 1) {
        emit('.sa-container,.sa-header-inner,.sa-hero-copy,.sa-footer-inner', 'max-width', '100%');
        emit('.sa-site-main,.sa-site-header,.sa-site-footer', 'overflow-wrap', 'anywhere');
    }
    const query = width === 375 ? '(max-width:600px)' : width === 768 ? '(min-width:601px) and (max-width:1024px)' : '(min-width:1025px)';
    return rules.length ? '@media ' + query + '{' + rules.join('') + '}' : '';
}

async function capture(page) {
    await page.evaluate(() => window.scrollTo(0, 0));
    const metrics = await page.evaluate(measure);
    const top = PNG.sync.read(await page.screenshot());
    await page.evaluate(y => window.scrollTo(0, y ?? (document.documentElement.scrollHeight - innerHeight) / 2), metrics.grid?.top ?? null);
    const middle = PNG.sync.read(await page.screenshot());
    await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
    const bottom = PNG.sync.read(await page.screenshot());
    const image = new PNG({ width: top.width, height: top.height + 720 });
    PNG.bitblt(top, image, 0, 0, top.width, top.height, 0, 0);
    PNG.bitblt(middle, image, 0, 0, middle.width, 460, 0, top.height);
    PNG.bitblt(bottom, image, 0, bottom.height - 260, bottom.width, 260, 0, top.height + 460);
    return { image, metrics };
}

function compare(a, b, file) {
    const diff = new PNG({ width: a.width, height: a.height });
    let error = 0;
    for (let i = 0; i < a.data.length; i += 4) {
        const delta = Math.abs(a.data[i] - b.data[i]) + Math.abs(a.data[i+1] - b.data[i+1]) + Math.abs(a.data[i+2] - b.data[i+2]);
        error += delta;
        diff.data[i] = Math.min(255, delta);
        diff.data[i+3] = 255;
    }
    if (file) writeFileSync(file, PNG.sync.write(diff));
    return Number((100 * error / (765 * a.width * a.height)).toFixed(3));
}

try {
    const original = await open(source);
    const generated = await open(target);
    const views = [];
    let css = '';
    for (const width of widths) {
        const size = { width, height: width === 375 ? 812 : 900 };
        await original.setViewportSize(size);
        await generated.setViewportSize(size);
        const a = await capture(original);
        const b = await capture(generated);
        if (!b.metrics.hero || !b.metrics.header) throw Error('Target theme not visible');
        const before = compare(a.image, b.image);
        const rule = verify ? '' : propose(a.metrics, b.metrics, width);
        let final = b;
        if (rule) {
            const tag = await addStyle(generated, rule);
            const trial = await capture(generated);
            if (compare(a.image, trial.image) < before && trial.metrics.overflow <= b.metrics.overflow) {
                css += rule + '\n';
                final = trial;
            } else {
                await tag.evaluate(el => el.remove());
            }
        }
        for (const [name, pic] of Object.entries({ source: a, before: b, after: final })) {
            if (verify && name === 'before') continue;
            writeFileSync(name + '-' + width + '.png', PNG.sync.write(pic.image));
        }
        const after = compare(a.image, final.image, 'diff-' + width + '.png');
        const missing = ['header','hero','title','footer'].filter(key => !a.metrics[key] || !final.metrics[key]);
        if (a.metrics.grid && !final.metrics.grid) missing.push('grid');
        views.push({ width, before, after, overflow: final.metrics.overflow, missing,
            review: missing.length > 0 || after > 8 || final.metrics.overflow > 1 });
    }
    process.stdout.write(JSON.stringify({ views, css }));
} finally {
    await browser.close();
}
