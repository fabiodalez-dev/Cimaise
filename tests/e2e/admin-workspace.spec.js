import { test, expect } from '@playwright/test';
import { adminLogin, BASE } from './_helpers.js';

test.beforeEach(async ({ page }) => {
  await adminLogin(page);
});

test('dashboard, panel finder and compact navigation survive AJAX transitions', async ({ page }) => {
  await expect(page.locator('#admin-section-navigation')).toBeHidden();
  const dashboardTitle = await page.title();
  const recent = page.locator('[aria-controls="albums-recent"]');
  if (await recent.count()) {
    await recent.click();
    await expect(page.locator('#albums-recent')).toBeVisible();
    await expect(page.locator('#albums-largest')).toBeHidden();
  }
  await page.locator('#nav-collapse').click();
  await expect(page.locator('#nav-collapse')).toHaveAttribute('aria-expanded', 'false');
  await page.keyboard.press('Control+k');
  const search = page.locator('#page-finder input');
  await expect(search).toBeFocused();
  await search.fill('zzzz-test-none');
  await expect(page.locator('#page-finder [role=status]')).toBeVisible();
  await search.fill('SEO');
  await search.press('Enter');
  await expect(page.locator('#seo-form')).toBeVisible();
  await expect(page).not.toHaveTitle(dashboardTitle);
  await expect(page.locator('#page-finder')).toBeHidden();
  await page.locator('[data-settings-target="schema"]').click();
  await expect(page.locator('[data-settings-panel="schema"]')).toBeVisible();
  await page.locator('#admin-section-tabs a[href$="/privacy"]').click();
  await page.locator('[data-settings-target="marketing"]').click();
  await expect(page.locator('[name="custom_js_marketing"]')).toBeVisible();
  await page.locator('[data-nav-group="dashboard"]').click();
  await expect(page.locator('.overview')).toBeVisible();
  await expect(page).toHaveTitle(dashboardTitle);
  await expect(page.locator('#nav-collapse')).toHaveAttribute('aria-expanded', 'false');
  await page.locator('#admin-theme-toggle').click();
  await expect(page.locator('html')).toHaveClass(/dark/);
  await page.locator('#account-toggle').click();
  await page.locator('[data-action="open-profile-modal"]').click();
  await expect(page.locator('#profileModal')).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(page.locator('#profileModal')).toBeHidden();
});

test('settings preserve edits across sections and reveal an invalid field before saving', async ({ page }) => {
  await page.goto(BASE + '/admin/settings');
  const title = page.locator('#site-title');
  await title.fill('Unsaved local draft');
  await expect(page.locator('#preferences-pending')).toBeVisible();
  await page.locator('[data-settings-target="images"]').click();
  const quality = page.locator('[name="q_avif"]');
  await quality.fill('101');
  await page.locator('[data-settings-target="general"]').click();
  await expect(title).toHaveValue('Unsaved local draft');
  await page.locator('button[form="settings-form"]').click();
  await expect(quality).toBeVisible();
  await expect(quality).toBeFocused();
  await page.locator('#preferences-query').fill('webp');
  await expect(page.locator('[name="fmt_webp"]')).toBeVisible();
  await expect(title).toBeHidden();
  await page.locator('[data-settings-target="images"]').click();
  await expect(page.locator('#preferences-query')).toHaveValue('');
  await expect(quality).toHaveValue('101');
});

test('mobile menu, media selection and filters remain usable', async ({ page }) => {
  await page.setViewportSize({width: 390, height: 844});
  await page.locator('#sidebar-toggle').click();
  await page.locator('[data-nav-group="gallery"]').click();
  await expect(page.locator('#sidebar-overlay')).toBeHidden();
  await page.locator('#media-filter-toggle').click();
  await expect(page.locator('#media-filter-panel')).toBeVisible();
  await page.locator('#media-filter-toggle').click();
  if (await page.locator('[data-select-id]').count()) {
    await page.locator('[data-select-id]').first().check();
    await expect(page.locator('#media-attach-btn')).toBeEnabled();
    await page.locator('[data-select-id]').first().uncheck();
    await expect(page.locator('#media-attach-btn')).toBeHidden();
    await page.locator('[data-media-id]').first().press('Enter');
    await expect(page.locator('#media-sidebar')).toBeVisible();
    await page.locator('#media-sidebar-close').click();
    await expect(page.locator('#media-sidebar')).toBeHidden();
  }
  await expect.poll(() => page.locator('.admin-workspace').evaluate(el => el.scrollWidth - el.clientWidth)).toBe(0);
  await page.setViewportSize({width: 320, height: 568});
  await page.goto(BASE + '/admin/albums');
  await expect(page.locator('#albums-table')).toBeVisible();
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBe(0);
});
