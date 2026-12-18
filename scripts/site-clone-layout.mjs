import { readFileSync } from 'node:fs';
import { launchBrowser } from './site-clone-browser.mjs';

const input = JSON.parse(readFileSync(0, 'utf8'));

// Only return measured values and plain text. Never include source markup or CSS rules.
function measure() {
    const visible = el => el.getBoundingClientRect().width > 0 && getComputedStyle(el).visibility !== 'hidden';
    const find = (selectors, parent = document) => [...parent.querySelectorAll(selectors)].find(visible);
    const text = (el, max) => el?.innerText?.trim().replace(/\s+/g, ' ').slice(0, max) || '';
    const links = el => [...el.querySelectorAll('a[href]')].slice(0, 24)
        .map(a => ({ label: text(a, 60), href: a.href.split('#')[0] })).filter(a => a.label && a.href.length < 2048);
    const box = el => {
        const s = getComputedStyle(el);
        return { background: s.backgroundColor, color: s.color, align: s.textAlign,
            height: Math.round(el.getBoundingClientRect().height), radius: parseFloat(s.borderTopLeftRadius),
            padding: parseFloat(s.paddingLeft), gap: parseFloat(s.columnGap) };
    };
    const columns = el => {
        const s = getComputedStyle(el);
        if (s.display.includes('grid') && s.gridTemplateColumns !== 'none') {
            return s.gridTemplateColumns.split(' ').filter(track => parseFloat(track) > 0).length;
        }
        const items = [...el.children].filter(visible);
        if (items.length < 2) return null;
        const top = items[0].getBoundingClientRect().top;
        return items.filter(child => Math.abs(child.getBoundingClientRect().top - top) < 3).length;
    };
    const header = find('header, [role=banner], .site-header, #masthead');
    const nav = find('nav, [role=navigation], .main-menu', header || document);
    const hero = find('.hero, .banner, .slideshow, [class*="hero-"], [class*="banner-"], [data-hero], .wp-block-cover');
    const footer = find('footer, [role=contentinfo], .site-footer, #colophon');
    const grid = find('.products, .product-grid, .products-grid, [data-product-grid], .wc-block-grid__products, #product-grid');
    const result = {};
    if (header || nav) {
        const menu = nav && (find('ul', nav) || nav);
        result.header = { ...box(header || nav), links: nav ? links(nav) : [], gap: menu && box(menu).gap,
            justify: menu && getComputedStyle(menu).justifyContent,
            linkColor: nav && find('a', nav) && box(find('a', nav)).color };
    }
    if (hero) {
        const title = find('h1,h2,[role=heading]', hero);
        const img = hero.querySelector('img');
        const bg = getComputedStyle(hero).backgroundImage.match(/url\("([^"]+)"\)/)?.[1];
        const src = img?.dataset.src || img?.dataset.lazySrc || img?.currentSrc || img?.src || bg;
        let image = '';
        try { if (src && src.length < 2048) image = new URL(src, document.baseURI).href; } catch {}
        result.hero = { ...box(hero), image, title: text(title, 120), description: text(find('p', hero), 280),
            size: title && parseFloat(getComputedStyle(title).fontSize), align: box(title || hero).align,
            color: box(title || hero).color, action: text(find('a,button', hero), 48) };
    }
    if (grid) {
        const card = find('.product, .product-card, .grid__item, li, article', grid) || find(':scope > *', grid);
        const img = card?.querySelector('img');
        const rect = img?.getBoundingClientRect();
        result.grid = { columns: columns(grid), gap: box(grid).gap, rowGap: parseFloat(getComputedStyle(grid).rowGap),
            card: card && box(card), ratio: rect?.height && rect.width / rect.height };
    }
    if (footer) {
        const inner = find('.footer-columns,.footer-widgets,.footer-inner, .footer__blocks-wrapper, nav ul', footer) || footer;
        result.footer = { ...box(footer), columns: columns(inner), gap: box(inner).gap, links: links(footer),
            linkColor: find('a', footer) && box(find('a', footer)).color };
    }
    return result;
}

const browser = await launchBrowser(input.path);
try {
    const context = await browser.newContext({ javaScriptEnabled: false, offline: true, serviceWorkers: 'block' });
    const output = {};
    for (const source of input.pages) {
        const page = await context.newPage();
        let initial = true;
        await page.route('**/*', route => {
            const req = route.request();
            if (initial && req.isNavigationRequest()) {
                initial = false;
                return route.fulfill({ contentType: 'text/html; charset=utf-8', body: source.html,
                    headers: { 'Content-Security-Policy': "default-src 'none'; style-src 'unsafe-inline' http: https:; img-src data:; frame-src 'none'" } });
            }
            if (req.resourceType() === 'stylesheet' && Object.hasOwn(input.css, req.url())) {
                return route.fulfill({ contentType: 'text/css', body: input.css[req.url()] });
            }
            return route.abort();
        });
        await page.goto(source.url, { timeout: 8000 });
        for (const width of [1440, 768, 375]) {
            await page.setViewportSize({ width, height: 900 });
            const measured = await page.evaluate(measure);
            output[width] ??= {};
            if (source.type === 'home') Object.assign(output[width], measured);
            else if (measured.grid) output[width].shop = measured.grid;
        }
        await page.close();
    }
    process.stdout.write(JSON.stringify(output));
} finally {
    await browser.close();
}
