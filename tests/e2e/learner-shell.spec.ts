import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync } from 'node:fs';

const fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/course.json', 'utf8'));

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill('password');
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL(/dashboard/);
}

function observeRuntimeFailures(page: Page) {
  const consoleErrors: string[] = [];
  const pageErrors: string[] = [];
  const serverErrors: string[] = [];
  page.on('console', message => { if (message.type() === 'error') consoleErrors.push(message.text()); });
  page.on('pageerror', error => pageErrors.push(error.message));
  page.on('response', response => { if (response.status() >= 500) serverErrors.push(`${response.status()} ${response.url()}`); });
  return { consoleErrors, pageErrors, serverErrors };
}

async function assertNoSeriousAxeViolations(page: Page) {
  const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(result.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
}

test('learner shell uses one accessible drawer across supported widths and themes', async ({ page }) => {
  test.setTimeout(180_000);
  const failures = observeRuntimeFailures(page);
  await login(page, fixture.learnerEmail);
  await page.emulateMedia({ reducedMotion: 'reduce' });

  for (const theme of ['light', 'dark'] as const) {
    await page.evaluate(value => localStorage.setItem('theme', value), theme);

    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await page.reload();
      await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
      await expect(page.getByRole('button', { name: 'Buka menu navigasi' })).toBeVisible();
      await expect(page.locator('.app-shell > aside')).toHaveCount(0);
      await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

      const trigger = page.getByRole('button', { name: 'Buka menu navigasi' });
      await trigger.click();
      const drawer = page.getByRole('dialog', { name: 'SecurAware' });
      await expect(drawer).toBeVisible();
      await expect(drawer.getByRole('button', { name: 'Tutup menu navigasi' })).toBeFocused();
      await expect(page.locator('body')).toHaveCSS('overflow', 'hidden');
      await expect(drawer).toHaveCSS('position', 'absolute');
      expect((await drawer.boundingBox())?.width).toBeLessThanOrEqual(320);
      await expect(drawer.getByText('Pembelajaran', { exact: true })).toBeVisible();
      await expect(drawer.getByText('Latihan', { exact: true })).toBeVisible();
      await expect(drawer.getByText('Progres', { exact: true })).toBeVisible();
      await expect(drawer.getByRole('link', { name: 'Security Labs (CTF)' })).toBeVisible();
      await expect(drawer.getByRole('link', { name: 'Hasil & Progres' })).toBeVisible();
      await expect(drawer.getByRole('link', { name: 'Program Saya' })).toHaveCount(0);
      await expect(drawer.getByRole('link', { name: 'Studi Kasus' })).toHaveCount(0);
      await expect(drawer.getByRole('link', { name: 'CTF Events Saya' })).toHaveCount(0);
      await expect(drawer.getByRole('link', { name: 'Skor Saya' })).toHaveCount(0);
      await expect(drawer.getByRole('link', { name: 'Leaderboard' })).toHaveCount(0);
      await expect(drawer.getByRole('link', { name: 'Learning Paths' })).toHaveCount(0);
      await expect(drawer.getByRole('link', { name: 'Riwayat Training Legacy' })).toHaveCount(0);
      await expect(drawer.getByRole('link', { name: 'Dashboard', exact: true })).toHaveAttribute('aria-current', 'page');

      await drawer.getByRole('link', { name: 'Badge' }).focus();
      await page.keyboard.press('Tab');
      await expect(drawer.getByRole('link', { name: 'Kembali ke dashboard' })).toBeFocused();

      if (theme === 'light' && width === 390) {
        await page.mouse.click(width - 4, 120);
        await expect(drawer).toBeHidden();
        await expect(page.locator('body')).not.toHaveCSS('overflow', 'hidden');
        await expect(trigger).toBeFocused();
        await trigger.click();
        await expect(drawer.getByRole('button', { name: 'Tutup menu navigasi' })).toBeFocused();
      }

      await page.keyboard.press('Escape');
      await expect(drawer).toBeHidden();
      await expect(page.locator('body')).not.toHaveCSS('overflow', 'hidden');
      await expect(trigger).toBeFocused();
      await page.screenshot({ path: test.info().outputPath(`learner-shell-${theme}-${width}.png`), fullPage: true });
    }

    await page.setViewportSize({ width: 1440, height: 900 });
    await page.getByRole('button', { name: 'Buka menu navigasi' }).click();
    await assertNoSeriousAxeViolations(page);
    await page.keyboard.press('Escape');
  }

  await page.emulateMedia({ reducedMotion: 'no-preference' });
  for (const theme of ['light', 'dark'] as const) {
    await page.evaluate(value => localStorage.setItem('theme', value), theme);
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    await page.getByRole('button', { name: 'Buka menu akun' }).click();
    const accountMenu = page.getByRole('menu', { name: 'Menu akun' });
    await expect(accountMenu.getByRole('menuitem', { name: 'Profil' })).toBeVisible();
    await expect(accountMenu.getByRole('menuitem', { name: /Gunakan tema/ })).toBeVisible();
    await expect(accountMenu.getByRole('menuitem', { name: 'Keluar' })).toBeVisible();
    await assertNoSeriousAxeViolations(page);
    await page.keyboard.press('Escape');
    await expect(page.getByRole('button', { name: 'Buka menu akun' })).toBeFocused();
  }

  await page.getByRole('button', { name: 'Buka menu navigasi' }).click();
  await page.getByRole('dialog', { name: 'SecurAware' }).getByRole('link', { name: 'Pembelajaran Saya' }).click();
  await page.waitForURL('**/me/courses');
  await expect(page.getByTestId('navigation-drawer')).toHaveCount(0);
  await page.getByRole('button', { name: 'Buka menu navigasi' }).click();
  await expect(page.getByRole('dialog', { name: 'SecurAware' }).getByRole('link', { name: 'Pembelajaran Saya' })).toHaveAttribute('aria-current', 'page');
  await page.keyboard.press('Escape');

  expect(failures.consoleErrors).toEqual([]);
  expect(failures.pageErrors).toEqual([]);
  expect(failures.serverErrors).toEqual([]);
});

test('theme fallback follows the system and saved preference wins', async ({ page }) => {
  await page.emulateMedia({ colorScheme: 'dark' });
  await page.goto('/login');
  await page.evaluate(() => localStorage.removeItem('theme'));
  await login(page, fixture.learnerEmail);
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');

  await page.evaluate(() => localStorage.setItem('theme', 'light'));
  await page.reload();
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');
});

test('platform and tenant admins use the shared drawer with role-safe destinations', async ({ page }) => {
  test.setTimeout(120_000);
  const failures = observeRuntimeFailures(page);
  await page.setViewportSize({ width: 1440, height: 900 });

  const actors = [
    {
      email: fixture.adminEmail,
      dashboard: '/tenant/dashboard',
      audit: '/tenant/audit-logs',
      expectedSections: ['Pembelajaran', 'Latihan', 'Pengaturan'],
      expectedLinks: ['Laporan', 'Audit Log', 'Training Legacy'],
    },
    {
      email: 'superadmin@platform.local',
      dashboard: '/platform/dashboard',
      audit: '/platform/audit-logs',
      expectedSections: ['Content'],
      expectedLinks: ['Reports', 'Audit Log'],
    },
  ];

  for (const actor of actors) {
    await login(page, actor.email);
    await expect(page.locator('.app-shell > aside')).toHaveCount(0);
    const trigger = page.getByRole('button', { name: 'Buka menu navigasi' });
    await expect(trigger).toBeVisible();
    await trigger.click();
    const drawer = page.getByRole('dialog', { name: 'SecurAware' });
    await expect(drawer).toBeVisible();
    await expect(drawer.getByRole('link', { name: 'Dashboard', exact: true })).toHaveAttribute('aria-current', 'page');
    await expect(drawer.getByRole('link', { name: 'Kembali ke dashboard' })).toHaveAttribute('href', new RegExp(`${actor.dashboard}$`));
    for (const section of actor.expectedSections) await expect(drawer.getByRole('button', { name: section, exact: true })).toBeVisible();
    for (const label of actor.expectedLinks) await expect(drawer.getByRole('link', { name: label, exact: true })).toBeVisible();

    await drawer.getByRole('link', { name: 'Audit Log', exact: true }).click();
    await page.waitForURL(`**${actor.audit}`);
    await expect(page.getByRole('heading', { name: 'Audit Log', exact: true })).toBeVisible();
    await expect(page).toHaveTitle(/Audit Log - SecurAware$/);
    await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await assertNoSeriousAxeViolations(page);

    const profileLink = page.getByRole('link', { name: 'Buka profil' });
    await expect(profileLink).toBeVisible();
    await expect(profileLink).toHaveAttribute('href', /\/profile$/);

    if (actor.dashboard.startsWith('/platform')) {
      await page.goto('/platform/reports');
      await expect(page.getByRole('heading', { level: 1, name: 'Adopsi Course dan riwayat legacy' })).toBeVisible();
      await expect(page.getByText('Current learning adoption', { exact: true })).toBeVisible();
      await expect(page.getByText(/Risk Score|Tenant Berisiko/i)).toHaveCount(0);
    } else {
      await page.goto('/tenant/dashboard');
      await expect(page.getByRole('heading', { name: 'Status pembelajaran Course' })).toBeVisible();
      await expect(page.getByText('Distribusi state Course', { exact: true })).toBeVisible();
      await expect(page.getByText(/Awareness Score|Tier Risiko/i)).toHaveCount(0);
    }
    await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await assertNoSeriousAxeViolations(page);
  }

  expect(failures.consoleErrors).toEqual([]);
  expect(failures.pageErrors).toEqual([]);
  expect(failures.serverErrors).toEqual([]);
});
