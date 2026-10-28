import { expect, test, type Locator, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

const password = 'password';
const viewports = [
  { width: 390, height: 844 },
  { width: 768, height: 1024 },
  { width: 1440, height: 900 },
] as const;

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function expectNoOverflow(page: Page) {
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
}

async function expectNoSeriousAxeViolations(page: Page) {
  const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(result.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
}

function desktopSidebar(page: Page) {
  return page.locator('.app-shell > aside').first();
}

async function expectActiveContentRoute(page: Page, path: string, label: string) {
  const response = await page.goto(path);
  expect(response?.ok()).toBe(true);
  const sidebar = desktopSidebar(page);
  await expect(sidebar.getByRole('button', { name: 'Content', exact: true })).toHaveAttribute('aria-expanded', 'true');
  await expect(sidebar.getByRole('link', { name: label, exact: true })).toHaveAttribute('aria-current', 'page');
}

test('Platform sidebar exposes semantic hierarchy, keyboard operation, and deep active routes', async ({ page, isMobile }) => {
  test.skip(isMobile, 'Viewport behavior is controlled explicitly by this focused suite.');

  await page.addInitScript(() => localStorage.setItem('theme', 'light'));
  await page.setViewportSize(viewports[2]);
  await page.goto('/platform/dashboard');

  const sidebar = desktopSidebar(page);
  const content = sidebar.getByRole('button', { name: 'Content', exact: true });
  await expect(sidebar.getByText('SecurAware', { exact: true })).toBeVisible();
  await expect(sidebar.getByText('Security Platform', { exact: true })).toBeVisible();
  await expect(sidebar.getByRole('link', { name: 'Dashboard', exact: true })).toHaveAttribute('aria-current', 'page');
  await expect(content).toHaveAttribute('aria-expanded', 'false');
  await expect(content).toHaveAttribute('aria-controls', 'desktop-content-navigation');
  await expect(sidebar.getByRole('link', { name: 'Courses', exact: true })).toBeHidden();

  await sidebar.getByRole('link', { name: 'Dashboard', exact: true }).focus();
  for (let index = 0; index < 6; index += 1) await page.keyboard.press('Tab');
  await expect(content).toBeFocused();
  expect(await content.evaluate(element => getComputedStyle(element).boxShadow)).not.toBe('none');
  await page.keyboard.press('Enter');
  await expect(content).toHaveAttribute('aria-expanded', 'true');

  const children = ['Courses', 'CTF', 'Tabletop Scenarios'];
  for (const label of children) {
    const child = sidebar.getByRole('link', { name: label, exact: true });
    await expect(child).toBeVisible();
    await expect(child).toHaveCSS('min-height', '44px');
  }
  await expect(sidebar.getByRole('link', { name: 'Training Modules', exact: true })).toHaveCount(0);
  await expect(sidebar.getByRole('link', { name: 'Quizzes', exact: true })).toHaveCount(0);
  await expect(sidebar.getByRole('link', { name: 'Case Studies', exact: true })).toHaveCount(0);

  await content.press('Space');
  await expect(content).toHaveAttribute('aria-expanded', 'false');

  await expectActiveContentRoute(page, '/platform/courses', 'Courses');
  await expectActiveContentRoute(page, '/platform/ctf', 'CTF');
  await expectActiveContentRoute(page, '/platform/ttx/scenarios', 'Tabletop Scenarios');
  await expectActiveContentRoute(page, '/platform/courses/1/curriculum', 'Courses');

  const legacyResponse = await page.goto('/platform/cases');
  expect(legacyResponse?.ok()).toBe(true);
  await expect(page.getByText('Referensi Case Study standalone')).toBeVisible();
  await expect(sidebar.getByRole('button', { name: 'Content', exact: true })).toHaveAttribute('aria-expanded', 'false');
  await expect(sidebar.locator('[aria-current="page"]')).toHaveCount(0);
  await expect(sidebar.getByRole('link', { name: 'Case Studies', exact: true })).toHaveCount(0);
});

test('Platform sidebar remains responsive, themed, and accessible at 390, 768, and 1440', async ({ page, isMobile }) => {
  test.skip(isMobile, 'Viewport behavior is controlled explicitly by this focused suite.');
  test.setTimeout(180_000);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.addInitScript(() => localStorage.setItem('theme', 'light'));
  await page.goto('/platform/courses');

  for (const theme of ['light', 'dark'] as const) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) {
      await page.getByRole('button', { name: 'Ganti tema' }).click();
    }
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);

    for (const viewport of viewports) {
      await page.setViewportSize(viewport);
      await expectNoOverflow(page);

      let navigation: Locator;
      if (viewport.width < 1024) {
        await page.getByRole('button', { name: 'Buka menu navigasi' }).click();
        navigation = page.getByRole('dialog', { name: 'SecurAware' });
        await expect(navigation.getByText('Security Platform', { exact: true })).toBeVisible();
      } else {
        navigation = desktopSidebar(page);
      }

      await expect(navigation.getByRole('button', { name: 'Content', exact: true })).toHaveAttribute('aria-expanded', 'true');
      await expect(navigation.getByRole('link', { name: 'Training Modules', exact: true })).toHaveCount(0);
      await expect(navigation.getByRole('link', { name: 'Quizzes', exact: true })).toHaveCount(0);
      await expect(navigation.getByRole('link', { name: 'Case Studies', exact: true })).toHaveCount(0);
      const activeCourse = navigation.getByRole('link', { name: 'Courses', exact: true });
      await expect(activeCourse).toHaveAttribute('aria-current', 'page');
      await expect(activeCourse).toHaveCSS('min-height', '44px');
      if (theme === 'light') {
        await expect(activeCourse).toHaveCSS('background-color', 'rgb(230, 240, 255)');
        await expect(activeCourse).toHaveCSS('color', 'rgb(6, 77, 191)');
      }
      await expectNoSeriousAxeViolations(page);

      if (viewport.width < 1024) await page.keyboard.press('Escape');
    }
  }
});

test('mobile Content navigation closes on visit and preserves Escape, focus, and scroll lock', async ({ page, isMobile }) => {
  test.skip(isMobile, 'Viewport behavior is controlled explicitly by this focused suite.');
  await page.setViewportSize(viewports[0]);
  await page.goto('/platform/dashboard');

  const trigger = page.getByRole('button', { name: 'Buka menu navigasi' });
  await trigger.click();
  let dialog = page.getByRole('dialog', { name: 'SecurAware' });
  await expect(dialog.getByRole('button', { name: 'Tutup menu navigasi' })).toBeFocused();
  await expect.poll(() => page.evaluate(() => document.body.style.overflow)).toBe('hidden');
  await dialog.getByRole('button', { name: 'Content', exact: true }).click();
  await dialog.getByRole('link', { name: 'Courses', exact: true }).click();
  await expect(page).toHaveURL(/\/platform\/courses$/);
  await expect(dialog).toHaveCount(0);
  await expect.poll(() => page.evaluate(() => document.body.style.overflow)).toBe('');

  await trigger.click();
  dialog = page.getByRole('dialog', { name: 'SecurAware' });
  await expect(dialog.getByRole('button', { name: 'Content', exact: true })).toHaveAttribute('aria-expanded', 'true');
  await expect(dialog.getByRole('link', { name: 'Courses', exact: true })).toHaveAttribute('aria-current', 'page');
  await expect(dialog.getByRole('link', { name: 'Case Studies', exact: true })).toHaveCount(0);
  await page.keyboard.press('Escape');
  await expect(dialog).toHaveCount(0);
  await expect(trigger).toBeFocused();
});

test('legacy Training Module and Quiz URLs remain authorized but neutral in primary navigation', async ({ page, isMobile }) => {
  test.skip(isMobile, 'Direct-route compatibility is covered once in the explicit desktop project.');
  await page.setViewportSize(viewports[2]);

  let response = await page.goto('/platform/modules');
  expect(response?.ok()).toBe(true);
  await expect(page.getByRole('link', { name: 'Buat modul', exact: true })).toBeVisible();
  let sidebar = desktopSidebar(page);
  await expect(sidebar.getByRole('button', { name: 'Content', exact: true })).toHaveAttribute('aria-expanded', 'false');
  await expect(sidebar.locator('[aria-current="page"]')).toHaveCount(0);
  await expect(sidebar.getByRole('link', { name: 'Training Modules', exact: true })).toHaveCount(0);

  response = await page.goto('/platform/quizzes');
  expect(response?.ok()).toBe(true);
  await expect(page.getByRole('heading', { name: 'Quiz authoring', exact: true })).toBeVisible();
  sidebar = desktopSidebar(page);
  await expect(sidebar.getByRole('button', { name: 'Content', exact: true })).toHaveAttribute('aria-expanded', 'false');
  await expect(sidebar.locator('[aria-current="page"]')).toHaveCount(0);
  await expect(sidebar.getByRole('link', { name: 'Quizzes', exact: true })).toHaveCount(0);

  for (const email of ['admin@e2e.local', 'participant@e2e.local']) {
    await login(page, email);
    expect((await page.goto('/platform/modules'))?.status()).toBe(403);
    expect((await page.goto('/platform/quizzes'))?.status()).toBe(403);
  }
});

test('Tenant Admin and Learner retain their navigation without Platform leakage', async ({ page, isMobile }) => {
  test.skip(isMobile, 'Role regression is covered once with explicit responsive coverage elsewhere.');

  for (const actor of [
    { email: 'admin@e2e.local', path: '/tenant/dashboard', learner: false, expected: ['Pengguna', 'Penugasan Course', 'Laporan', 'Langganan'] },
    { email: 'participant@e2e.local', path: '/me/dashboard', learner: true, expected: ['Pembelajaran Saya', 'Skor Saya', 'Badge', 'Leaderboard'] },
  ]) {
    await login(page, actor.email);
    await page.goto(actor.path);
    if (actor.learner) await page.getByRole('button', { name: 'Buka menu navigasi' }).click();
    const navigation = actor.learner ? page.getByRole('dialog', { name: 'SecurAware' }) : desktopSidebar(page);
    for (const label of actor.expected) await expect(navigation.getByRole('link', { name: label, exact: true })).toBeVisible();
    await expect(navigation.getByRole('button', { name: 'Content', exact: true })).toHaveCount(0);
    await expect(navigation.getByRole('link', { name: 'Platform Users', exact: true })).toHaveCount(0);
    await expect(navigation.getByRole('link', { name: 'Training Modules', exact: true })).toHaveCount(0);
    await expect(navigation.getByRole('link', { name: 'Quizzes', exact: true })).toHaveCount(0);
    if (actor.learner) await navigation.getByRole('button', { name: 'Tutup menu navigasi' }).click();
  }
});
