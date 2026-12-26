// @ts-check
// Per-album "Show equipment" flag (albums.show_equipment).
//
// Covers:
//  - new albums show the equipment block by default;
//  - switching the flag off removes the block from the public album page at
//    once (page cache invalidated), in every album page template;
//  - the equipment metadata itself is kept: it is still in the edit form and
//    comes back on the public page when the flag is switched on again.
import { test, expect } from '@playwright/test';
import {
    BASE, createAlbum, uploadCover, deleteAlbum, requireServer, requireAdmin,
} from './_helpers.js';

const CAMERA = `QA Rangefinder ${Date.now()}`;
const EQUIPMENT_HEADING_RE = /<(h3|summary)[^>]*>\s*(Equipment|Attrezzatura|Matériel)[^<]*<\/\1>/i;

/** Serialize the album form as the browser would (unchecked boxes omitted). */
async function readAlbumForm(page, id) {
    await page.goto(`${BASE}/admin/albums/${id}/edit`, { waitUntil: 'load' });
    return page.$eval('#album-form', (f) => {
        const out = {};
        for (const [k, v] of new FormData(f).entries()) if (typeof v === 'string') out[k] = v;
        return out;
    });
}
async function saveAlbum(page, id, form) {
    const r = await page.request.post(`${BASE}/admin/albums/${id}`, { form, maxRedirects: 0, failOnStatusCode: false });
    expect(r.status(), `POST /admin/albums/${id}`).toBe(302);
}
async function anonAlbum(browser, slug) {
    const ctx = await browser.newContext();
    try {
        const r = await ctx.request.get(`${BASE}/album/${slug}`);
        return { status: r.status(), body: await r.text() };
    } finally {
        await ctx.close();
    }
}

test.describe.serial('Album equipment visibility', () => {
    let page;
    let album = { id: null, slug: null };
    let base;

    test.beforeAll(async ({ browser }) => {
        page = await browser.newPage();
        await requireServer(test, page);
        await requireAdmin(test, page);
        album = await createAlbum(page, `EQV ${Date.now()}`);
        if (album.id) {
            await uploadCover(page, album.id, 'EQV', '#7c3aed');
            base = await readAlbumForm(page, album.id);
        }
    });

    test.afterAll(async () => {
        try {
            if (album.id) await deleteAlbum(page, album.id);
        } finally {
            await page.close();
        }
    });

    test('EQV-01: a new album has the flag on by default', async () => {
        test.skip(!album.id, 'album fixture unavailable');
        expect(base.show_equipment, 'checkbox checked on a fresh album').toBeDefined();
    });

    for (const template of ['classic', 'hero', 'magazine']) {
        test(`EQV-02 (${template}): block shown when ON, gone when OFF, back when ON again`, async ({ browser }) => {
            test.skip(!album.slug, 'album fixture unavailable');
            const on = { ...base, album_page_template: template, custom_cameras: CAMERA, is_published: 'on', show_equipment: 'on' };
            const off = { ...on };
            delete off.show_equipment;

            await saveAlbum(page, album.id, on);
            let r = await anonAlbum(browser, album.slug);
            expect(r.status).toBe(200);
            expect(r.body).toContain(CAMERA);
            expect(r.body).toMatch(EQUIPMENT_HEADING_RE);

            await saveAlbum(page, album.id, off);
            r = await anonAlbum(browser, album.slug);
            expect(r.status).toBe(200);
            expect(r.body).not.toMatch(EQUIPMENT_HEADING_RE);
            expect(r.body).not.toContain('fa-camera fa-xs');

            await saveAlbum(page, album.id, on);
            r = await anonAlbum(browser, album.slug);
            expect(r.body).toContain(CAMERA);
        });
    }

    test('EQV-03: hiding the block keeps the metadata and the unchecked state', async () => {
        test.skip(!album.id, 'album fixture unavailable');
        // A camera from the catalogue, so the selection can be read back from
        // the edit form after the block has been hidden.
        await page.goto(`${BASE}/admin/albums/${album.id}/edit`, { waitUntil: 'load' });
        const option = page.locator('#album-cameras option').first();
        const cameraId = (await option.count()) ? await option.getAttribute('value') : null;
        test.skip(!cameraId, 'no cameras in the catalogue');

        const off = { ...base, 'cameras[]': cameraId, is_published: 'on' };
        delete off.show_equipment;
        await saveAlbum(page, album.id, off);

        const saved = await readAlbumForm(page, album.id);
        expect(saved.show_equipment).toBeUndefined();
        await expect(page.locator('input[name="show_equipment"]')).not.toBeChecked();
        expect(saved['cameras[]'], 'camera still attached to the album').toBe(cameraId);
    });

    test('EQV-04: equipment stays aligned at tablet and phone widths', async ({ page: visitor }) => {
        expect(album.slug).toBeTruthy();
        await saveAlbum(page, album.id, {
            ...base, album_page_template: 'classic', is_published: 'on', show_equipment: 'on',
            custom_cameras: CAMERA, custom_lenses: 'Leica Summicron 35mm f/2',
            custom_films: 'Portra 400', custom_developers: 'C-41', custom_labs: 'Carmencita Film Lab',
        });
        await visitor.goto(`${BASE}/album/${album.slug}`);
        const rows = visitor.locator('[data-gsap="equipment"] table tr');
        await expect(rows).toHaveCount(5);
        for (const width of [844, 390, 320]) {
            await visitor.setViewportSize({ width, height: 900 });
            const cells = await rows.evaluateAll(items => items.map(row =>
                Array.from(row.cells, cell => {
                    const { x, y, right } = cell.getBoundingClientRect();
                    return { x, y, right };
                })
            ));
            for (const [label, value] of cells) {
                expect(value.right).toBeLessThanOrEqual(width);
                if (width === 844) {
                    expect(label.y).toBeCloseTo(cells[0][0].y);
                    expect(value.y).toBeCloseTo(cells[0][1].y);
                    expect(value.x).toBeCloseTo(label.x);
                } else {
                    expect(label.x).toBeCloseTo(cells[0][0].x);
                    expect(value.x).toBeCloseTo(cells[0][1].x);
                    expect(label.y).toBeCloseTo(value.y);
                }
            }
        }
    });

    test('EQV-05: equipment, toolbar and photos share their edges, with no rules in the table', async ({ page: visitor }) => {
        const edges = () => visitor.evaluate(() => ['.folio-kit table', '.edition-work', '.folio-toolbar', '.series-sheet'].map(s => {
            const { left, right } = document.querySelector(s).getBoundingClientRect();
            return [Math.round(left), Math.round(right)];
        }));
        // Visitors can choose a layout only when there is something to lay out.
        await uploadCover(page, album.id, 'EQV-2', '#0f766e');
        await saveAlbum(page, album.id, {
            ...base, album_page_template: 'classic', is_published: 'on', show_equipment: 'on',
            allow_template_switch: 'on', custom_cameras: CAMERA, custom_films: 'Portra 400',
        });
        await visitor.setViewportSize({ width: 1920, height: 1000 });
        await visitor.goto(`${BASE}/album/${album.slug}`);
        const rules = await visitor.locator('.folio-kit :is(table,tbody,tr,th,td)').evaluateAll(all => all.map(e => {
            const s = getComputedStyle(e);
            return ['Top', 'Right', 'Bottom', 'Left'].reduce((n, side) => n + parseFloat(s[`border${side}Width`]), 0);
        }));
        expect(Math.max(...rules)).toBe(0);
        // Every layout but the ones that bleed to the edges of the window. They
        // are told apart by what they show, for their names can be changed.
        const seen = new Set(), buttons = visitor.locator('.tpl-switch'), total = await buttons.count();
        expect(total).toBeGreaterThan(1);
        for (let i = 0; i < total; i++) {
            const swapped = visitor.locator('#images-gallery[data-before]');
            await visitor.locator('#images-gallery').evaluate(e => { e.dataset.before = '1'; });
            await visitor.locator('.layout-trigger').click();
            const current = await buttons.nth(i).getAttribute('aria-pressed') === 'true';
            await buttons.nth(i).click();
            if (current) await visitor.keyboard.press('Escape');
            else await expect(swapped).toHaveCount(0);
            const view = await visitor.locator('.series-sheet').getAttribute('data-view');
            seen.add(view);
            if (['gallery_wall', 'masonry', 'edge-tiles'].includes(view)) continue;
            await expect.poll(async () => new Set((await edges()).map(String)).size, { message: view }).toBe(1);
        }
        expect(seen).toContain('dense_grid');
    });
});
