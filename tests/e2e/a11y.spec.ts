import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

const keyPages = [
  { name: 'Dashboard', url: '/platform/dashboard' },
  { name: 'Tenants', url: '/platform/tenants' },
  { name: 'Packages', url: '/platform/packages' },
];

test.describe('Aksesibilitas (WCAG 2.1 AA)', () => {
  for (const page of keyPages) {
    test(`${page.name} bebas pelanggaran kritis`, async ({ page: p }) => {
      await p.goto(page.url);
      const results = await new AxeBuilder({ page: p })
        .withTags(['wcag2a', 'wcag2aa'])
        .analyze();

      const critical = results.violations.filter(v => v.impact === 'critical');
      expect(critical).toEqual([]);
    });
  }
});

test.describe('Responsif (tanpa overflow horizontal)', () => {
  for (const page of keyPages) {
    test(`${page.name} tidak overflow di mobile`, async ({ page: p }) => {
      await p.goto(page.url);
      const overflow = await p.evaluate(
        () => document.documentElement.scrollWidth > window.innerWidth
      );
      expect(overflow).toBe(false);
    });
  }

  test('Dashboard tetap sinkron saat desktop diubah ke mobile tanpa refresh', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/platform/dashboard');

    await expect(page.locator('aside').first()).toBeVisible();

    for (const width of [768, 390]) {
      await page.setViewportSize({ width, height: 844 });
      await expect(page.locator('button[aria-label="Buka menu navigasi"]')).toBeVisible();
      await expect.poll(() => page.evaluate(
        () => document.documentElement.scrollWidth <= window.innerWidth
      )).toBe(true);
    }

    const tableViewport = page.locator('.base-table-scroll');
    await expect(tableViewport).toBeVisible();
    await expect.poll(() => tableViewport.evaluate(
      element => getComputedStyle(element).overflowX
    )).toBe('auto');
  });

  test('Dashboard konsisten dalam tema terang dan gelap', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/platform/dashboard');

    const themeButton = page.locator('button[aria-label="Ganti tema"]');
    for (const theme of ['light', 'dark'] as const) {
      if (await page.locator('html').getAttribute('data-theme') !== theme) await themeButton.click();
      await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
      await expect.poll(() => page.evaluate(
        () => getComputedStyle(document.documentElement).getPropertyValue('--brand').trim()
      )).toBe('#3985FF');
      await expect(page.locator('.metric-icon').nth(1)).toHaveCSS('color', 'rgb(57, 133, 255)');
      await expect.poll(() => page.evaluate(
        () => document.documentElement.scrollWidth <= window.innerWidth
      )).toBe(true);
    }
  });

  for (const width of [390, 768, 1440]) {
    test(`Dashboard stabil pada direct load ${width}px`, async ({ page }) => {
      await page.setViewportSize({ width, height: 900 });
      await page.goto('/platform/dashboard');

      for (const theme of ['light', 'dark'] as const) {
        const themeButton = page.locator('button[aria-label="Ganti tema"]');
        if (await page.locator('html').getAttribute('data-theme') !== theme) await themeButton.click();

        await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
        await expect(page).toHaveTitle(/Dashboard SecurAware/);
        await expect(page.getByRole('heading', { level: 1, name: 'Kesiapan siber seluruh organisasi, dalam satu pandangan' })).toBeVisible();
        await expect(page.getByText('PUSAT KENDALI SECURAWARE', { exact: true })).toBeVisible();
        await expect(page.getByRole('heading', { level: 2, name: 'Ringkasan SecurAware' })).toBeVisible();
        await expect(page.getByText('Pantau kesiapan organisasi, identifikasi area yang membutuhkan perhatian, dan lanjutkan ke tindakan yang tepat.', { exact: true })).toBeVisible();
        await expect.poll(() => page.evaluate(
          () => document.documentElement.scrollWidth <= window.innerWidth
        )).toBe(true);

        const headingFitsViewport = await page.locator('#dashboard-heading').evaluate(element => {
          const bounds = element.getBoundingClientRect();
          return bounds.left >= 0 && bounds.right <= window.innerWidth;
        });
        expect(headingFitsViewport).toBe(true);

        if (width >= 1024) {
          const brand = page.locator('aside').first().getByText('SecurAware', { exact: true });
          await expect(brand).toBeVisible();
          expect(await brand.evaluate(element => element.scrollWidth <= element.clientWidth)).toBe(true);
        } else {
          await page.getByRole('button', { name: 'Buka menu navigasi' }).click();
          const navigation = page.getByRole('dialog', { name: 'SecurAware' });
          await expect(navigation).toBeVisible();
          const brand = navigation.getByText('SecurAware', { exact: true });
          expect(await brand.evaluate(element => element.scrollWidth <= element.clientWidth)).toBe(true);
          await page.keyboard.press('Escape');
        }
      }
    });
  }
});
