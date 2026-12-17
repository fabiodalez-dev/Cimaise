// @ts-check
// Admin pages reached through the AJAX navigation must work like a full load.
// Every write is answered by the test, nothing reaches the database.
import { test, expect } from '@playwright/test';
import { BASE, adminLogin } from './_helpers.js';

async function go(page, path) {
    await page.evaluate((href) => {
        history.pushState(null, '', href);
        dispatchEvent(new PopStateEvent('popstate'));
    }, `${BASE}${path}`);
    await page.waitForFunction(() => !document.getElementById('loading-indicator').classList.contains('hidden')).catch(() => {});
    await page.waitForFunction(() => document.getElementById('loading-indicator').classList.contains('hidden')
        && document.getElementById('page-content').style.opacity === '1');
}

const json = (body, status = 200) => ({ status, contentType: 'application/json', body: JSON.stringify(body) });
const photo = (name) => ({ name, mimeType: 'image/jpeg', buffer: Buffer.from(name) });

/** @type {string[]} */
let errors;

test.beforeEach(async ({ page }) => {
    errors = [];
    await adminLogin(page);
    page.on('pageerror', (e) => errors.push(e.message));
    await page.evaluate(() => { window.__sameDocument = true; });
});

test.afterEach(async ({ page }) => {
    expect(errors).toEqual([]);
    expect(await page.evaluate(() => window.__sameDocument === true), 'no full reload').toBe(true);
});

test('pages sharing top-level names can be visited one after the other, twice', async ({ page }) => {
    for (let round = 0; round < 2; round++) {
        for (const path of ['/admin/commands', '/admin/albums/create', '/admin/analytics', '/admin/pages/galleries', '/admin/updates']) {
            await go(page, path);
        }
    }
});

test('a full load of a page with the text editor raises no error', async ({ page }) => {
    // TinyMCE removes its own load handlers: they must not run a second time.
    await page.goto(`${BASE}/admin/pages/home`, { waitUntil: 'load' });
    await page.evaluate(() => { window.__sameDocument = true; });
    await expect(page.locator('.tox-tinymce').first()).toBeVisible();
});

test('what a page starts on document or on a timer ends with the page', async ({ page }) => {
    await go(page, '/admin/analytics/realtime');
    await go(page, '/admin/tags');
    let polls = 0;
    page.on('request', (r) => { if (r.url().includes('realtime')) polls++; });
    await page.waitForTimeout(6000);
    expect(polls).toBe(0);
});

test('album creation counts failed uploads and takes the first good photo as cover', async ({ page }) => {
    let cover = '';
    await page.route('**/admin/albums', (r) => (r.request().method() === 'POST' ? r.fulfill(json({ ok: true, id: 999999 })) : r.fallback()));
    await page.route('**/admin/albums/999999/upload', (r) => {
        const body = r.request().postData() || '';
        if (body.includes('filename="bad')) return r.fulfill(json({ ok: false, error: 'refused' }, 400));
        return r.fulfill(json({ ok: true, id: body.includes('filename="a.jpg"') ? 11 : 12 }));
    });
    await page.route('**/admin/albums/999999/cover/*', (r) => { cover = r.request().url(); return r.fulfill(json({ ok: true })); });

    for (const [files, text] of [
        [['bad.jpg', 'a.jpg', 'b.jpg'], /2\D+1/],
        [['bad.jpg'], /0\D+1/],
        [['a.jpg', 'b.jpg'], /^2\D+$/],
    ]) {
        cover = '';
        await go(page, '/admin/commands');
        await go(page, '/admin/albums/create');
        await page.evaluate(() => { document.getElementById('toast-inner').textContent = ''; });
        await page.locator('#page-content input[type="file"][accept^="image"]').first().setInputFiles(/** @type {string[]} */ (files).map(photo));
        await expect(page.locator('#toast-inner')).toHaveText(/** @type {RegExp} */ (text));
        expect(cover.endsWith('/cover/11')).toBe(/** @type {string[]} */ (files).includes('a.jpg'));
    }
});

test('a refused photo order is reported', async ({ page }) => {
    const id = await page.evaluate(async (base) => {
        const html = await (await fetch(`${base}/admin/albums`)).text();
        return (html.match(/\/admin\/albums\/(\d+)\/edit/) || [])[1];
    }, BASE);
    test.skip(!id, 'needs an album');
    await go(page, `/admin/albums/${id}/edit`);
    const grid = page.locator('#images-grid');
    test.skip(!(await grid.count()), 'needs an album with photos');
    const save = () => page.evaluate(async () => {
        document.getElementById('toast-inner').textContent = '';
        await document.getElementById('images-grid')._sortableInstance.options.onEnd({});
        return document.getElementById('toast-inner').textContent;
    });
    const strings = await page.evaluate(() => [window.adminT('admin.common.order_saved'), window.adminT('admin.common.order_save_error')]);
    for (const [response, expected] of [
        [json({ ok: true }), strings[0]],
        [json({ ok: false, error: 'x' }, 400), strings[1]],
        [{ status: 200, contentType: 'text/html', body: '<html>login</html>' }, strings[1]],
    ]) {
        await page.unroute('**/reorder*');
        await page.route('**/reorder*', (r) => r.fulfill(/** @type {any} */ (response)));
        expect(await save()).toBe(expected);
    }
});
