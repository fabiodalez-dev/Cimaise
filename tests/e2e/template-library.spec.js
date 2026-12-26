import { test, expect } from '@playwright/test';
import { adminLogin, BASE } from './_helpers.js';

test.beforeEach(async ({ page }) => {
    await adminLogin(page);
});

test('one switch per template, correct plugin IDs and rollback on failure', async ({ page }) => {
    await page.goto(BASE + '/admin/templates');
    const cards = page.locator('.catalog-item');
    const ids = await cards.evaluateAll(nodes => nodes.map(n => n.dataset.templateId));
    expect(ids.length).toBeGreaterThan(0);
    expect(new Set(ids).size).toBe(ids.length);
    for (const id of ids) {
        const card = page.locator('.catalog-item[data-template-id="' + id + '"]');
        const custom = Number(id) >= 1000;
        const toggle = card.locator('.switcher-toggle');
        await expect(toggle).toHaveAttribute('data-type', custom ? 'custom' : 'template');
        await expect(toggle).toHaveAttribute('data-id', String(custom ? Number(id) - 1000 : id));
        await expect(card.locator('footer a')).toHaveAttribute('href', custom ? /\/admin\/custom-templates$/ : new RegExp('/templates/' + id + '/edit$'));
    }
    const search = page.locator('#template-library input[type=search]');
    await search.fill('no-matching-template-79154');
    await expect(page.locator('#catalog-empty')).toBeVisible();
    await search.clear();
    const first = cards.first().locator('.switcher-toggle');
    const initial = await first.isChecked();
    await page.route('**/admin/templates/toggle-switcher', route => route.fulfill({ status: 500, json: { success: false } }));
    await cards.first().locator('label').click();
    await expect(page.locator('.catalog-status')).not.toBeEmpty();
    await expect(first).toBeChecked({ checked: initial });
    await expect(first).toBeEnabled();
});

test('layout preview follows unsaved selections on narrow screens', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 800 });
    await page.goto(BASE + '/admin/pages/home');
    for (const name of ['masonry', 'split', 'classic']) {
        await page.locator('.home-template-option[data-template="' + name + '"]').click();
        await expect(page.locator('.open-layout')).toHaveAttribute('href', new RegExp('template=' + name + '$'));
        await expect(page.locator('.home-sample')).toHaveAttribute('data-layout', name);
        expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBe(0);
    }
    await page.goto(BASE + '/admin/templates/4/edit');
    const selected = page.locator('[name=layout]:checked');
    await expect(selected).toHaveCount(1);
    await page.locator('[data-device=mobile]').click();
    await expect(page.locator('.layout-print')).toHaveAttribute('data-view', 'mobile');
    await expect(page.locator('.layout-print')).toHaveAttribute('data-pattern', await selected.inputValue());
});
