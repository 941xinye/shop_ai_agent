// Run against the disposable installation created by SiteClonePackageTest.
const { chromium } = require('playwright-core');
const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const origin = 'http://127.0.0.1:19876';
const output = process.env.SITE_CLONE_SCREENSHOTS;
assert(output && path.isAbsolute(output), 'Use an absolute screenshot directory');
fs.mkdirSync(output, { recursive: true });

async function run() {
    const browser = await chromium.launch({ channel: process.env.SITE_CLONE_BROWSER || 'chrome' });
    try {
        const page = await browser.newPage({ viewport: { width: 375, height: 812 }, serviceWorkers: 'block' });
        page.setDefaultTimeout(60000);
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
        async function capture(name) {
            await page.waitForLoadState('load');
            if (name !== 'checkout') {
                const selector = { home: '.sa-card-media', shop: '.sa-card-media', detail: '.woocommerce-product-gallery', cart: '.wc-block-cart-items__row' }[name];
                const images = page.locator(selector + ' img[src*="/sample-"]');
                await images.first().waitFor({ state: 'attached' });
                await images.evaluateAll(items => Promise.all(items.map(image => {
                    image.loading = 'eager';
                    return image.decode();
                })));
            }
            for (const [width, height] of [[375, 812], [768, 1024], [1440, 900]]) {
                await page.setViewportSize({ width, height });
                await page.evaluate(() => document.fonts.ready);
                if (name === 'home' && await page.locator('.sa-hero h1').innerText() === '春日精选') {
                    const grid = page.locator('#featured ul.products').first();
                    const columns = await grid.evaluate(el => getComputedStyle(el).gridTemplateColumns.split(' ').length);
                    assert.equal(columns, { 375: 1, 768: 3, 1440: 5 }[width]);
                    assert.equal(await grid.evaluate(el => getComputedStyle(el).columnGap), '13px');
                    assert.equal(await page.locator('.sa-primary-nav a').first().innerText(), '关于我们');
                    assert.equal(await page.locator('.sa-footer-nav a').first().innerText(), '工具');
                }
                const file = path.join(output, name + '-' + width + '.png');
                await page.screenshot({ path: file, fullPage: true, animations: 'disabled' });
                const overflow = await page.evaluate(() => document.documentElement.scrollWidth - innerWidth);
                console.log(name, width, 'overflow', overflow);
                if (overflow > 1) errors.push(name + ' overflows at ' + width);
            }
            await page.setViewportSize({ width: 375, height: 812 });
        }
        await page.goto(origin);
        await page.locator('.add_to_cart_button').first().waitFor();
        await capture('home');
        await page.getByText('开始选购', { exact: true }).first().click();
        await page.waitForURL(url => url.href !== origin + '/');
        await page.locator('.add_to_cart_button').first().waitFor();
        await capture('shop');
        await page.locator('a[href*="product=sample-product"]').first().click();
        await page.locator('.single_add_to_cart_button').waitFor();
        const title = (await page.locator('.product_title').first().innerText()).trim();
        assert(title.length > 0);
        await capture('detail');
        await page.locator('.single_add_to_cart_button').click();
        await page.locator('.woocommerce-message').first().waitFor();
        await page.locator('a').filter({ hasText: '购物车' }).first().click();
        await page.locator('.wc-block-cart-items__row').filter({ hasText: title }).waitFor();
        assert.equal(await page.locator('.wc-block-components-quantity-selector__input').first().inputValue(), '1');
        await capture('cart');
        await page.locator('.wc-block-cart__submit-button').first().click();
        await page.locator('.wc-block-checkout__form').waitFor();
        await page.locator('.wc-block-components-order-summary').filter({ hasText: title }).waitFor({ state: 'attached' });
        await capture('checkout');
        assert.deepEqual(errors, []);
        console.log('PASS browser', title);
    } finally {
        await browser.close();
    }
}

run().catch(error => { console.error(error); process.exitCode = 1; });
