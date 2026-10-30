import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync } from 'node:fs';

const fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/course.json', 'utf8'));

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(fixture.password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/me/dashboard');
}

function observeBrowserHealth(page: Page) {
  const consoleErrors: string[] = [];
  const pageErrors: string[] = [];
  const serverErrors: string[] = [];
  page.on('console', message => { if (message.type() === 'error') consoleErrors.push(message.text()); });
  page.on('pageerror', error => pageErrors.push(error.message));
  page.on('response', response => { if (response.status() >= 500) serverErrors.push(`${response.status()} ${response.url()}`); });
  return { consoleErrors, pageErrors, serverErrors };
}

async function expectHealthyLayout(page: Page) {
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  const axe = await new AxeBuilder({ page }).include('main').withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(axe.violations.filter(violation => violation.impact === 'serious')).toEqual([]);
  expect(axe.violations.filter(violation => violation.impact === 'critical')).toEqual([]);
}

test('action-first learner Dashboard is responsive, themed, keyboard usable, and healthy', async ({ page }) => {
  test.setTimeout(180_000);
  const health = observeBrowserHealth(page);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await login(page, fixture.dashboardActiveLearnerEmail);

  for (const theme of ['light', 'dark'] as const) {
    await page.evaluate(value => localStorage.setItem('theme', value), theme);
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await page.reload();
      await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
      await expect(page.getByRole('heading', { name: 'Selamat datang, Ayu.' })).toBeVisible();
      await expect(page.getByText('Course', { exact: true }).first()).toBeVisible();
      await expect(page.getByRole('heading', { name: 'Course Keamanan E2E' })).toBeVisible();
      await expect(page.getByText('Langkah saat ini:')).toContainText('Respons Aman');
      await expect(page.getByRole('progressbar', { name: 'Progres Course Keamanan E2E' })).toHaveAttribute('aria-valuenow', '33');
      await expect(page.getByRole('progressbar', { name: 'Progres Course Keamanan E2E' })).toHaveAttribute('aria-valuetext', '1 dari 3 materi wajib selesai, 33 persen');
      await expect(page.getByText(`${fixture.dashboardProgramName}`, { exact: false }).first()).toBeVisible();
      await expect(page.getByText(`${fixture.dashboardPathName}`, { exact: false }).first()).toBeVisible();
      await expect(page.getByRole('heading', { name: 'Perkembangan Course' })).toBeVisible();
      await expect(page.getByRole('heading', { name: 'Tinjau hasil Anda' })).toBeVisible();
      await expect(page.getByRole('heading', { name: 'Awareness Score' })).toHaveCount(0);
      const primaryTop = (await page.getByTestId('primary-action').boundingBox())?.y ?? Number.MAX_SAFE_INTEGER;
      const evidenceTop = (await page.getByRole('heading', { name: 'Tinjau hasil Anda' }).boundingBox())?.y ?? 0;
      expect(primaryTop).toBeLessThan(evidenceTop);
      await expectHealthyLayout(page);
      await page.screenshot({ path: test.info().outputPath(`learner-dashboard-${theme}-${width}.png`), fullPage: true });
    }
  }

  const primaryAction = page.getByRole('link', { name: 'Lanjutkan video untuk Course Keamanan E2E' });
  await primaryAction.focus();
  await expect(primaryAction).toBeFocused();
  await primaryAction.press('Enter');
  await page.waitForURL(/\/me\/courses\/\d+\/items\/\d+$/);

  expect(health.consoleErrors).toEqual([]);
  expect(health.pageErrors).toEqual([]);
  expect(health.serverErrors).toEqual([]);
});

test('learner Dashboard renders calm empty, safe Needs Attention, and paused states', async ({ page }) => {
  const health = observeBrowserHealth(page);
  await page.setViewportSize({ width: 390, height: 900 });

  await login(page, fixture.dashboardEmptyLearnerEmail);
  await expect(page.getByRole('heading', { name: 'Belum ada aktivitas yang perlu dikerjakan' })).toBeVisible();
  await expect(page.getByTestId('needs-attention')).toHaveCount(0);
  await expect(page.getByRole('progressbar')).toHaveCount(0);
  await expect(page.getByText('100%')).toHaveCount(0);
  await expectHealthyLayout(page);

  await login(page, fixture.dashboardAttentionLearnerEmail);
  await expect(page.getByRole('heading', { name: 'Kesadaran Tautan Mencurigakan E3' })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Tinjau status pembelajaran' })).toBeVisible();
  await expect(page.getByText('Assessment wajib memerlukan perhatian sebelum Course dapat dilanjutkan. Progres Anda tetap tersimpan.')).toBeVisible();
  await expect(page.getByTestId('needs-attention').getByRole('link', { name: 'Lihat status assessment untuk Kesadaran Tautan Mencurigakan E3' })).toHaveCount(1);
  await expect(page.getByRole('link', { name: /Coba lagi Posttest|Retry/i })).toHaveCount(0);
  await expect(page.getByText(/Catatan internal|correct_index|blocked_reason|remediation/i)).toHaveCount(0);
  await expectHealthyLayout(page);

  await login(page, fixture.dashboardPausedLearnerEmail);
  await expect(page.getByText('Akses dijeda', { exact: true })).toBeVisible();
  await expect(page.getByText('Progres Anda tersimpan. Akses belajar tersedia kembali setelah langganan organisasi aktif.')).toBeVisible();
  await expect(page.getByText('0 materi selesai dan tersimpan', { exact: true })).toBeVisible();
  await expect(page.getByRole('link', { name: /Lanjutkan belajar|Mulai belajar/ })).toHaveCount(0);
  await expect(page.getByRole('progressbar')).toHaveCount(0);
  await expectHealthyLayout(page);

  expect(health.consoleErrors).toEqual([]);
  expect(health.pageErrors).toEqual([]);
  expect(health.serverErrors).toEqual([]);
});

test('learner Program keeps organizational context and enters the canonical Course experience', async ({ page }) => {
  const health = observeBrowserHealth(page);
  await login(page, fixture.dashboardActiveLearnerEmail);
  await page.goto('/me/programs');

  await expect(page.getByRole('heading', { name: 'Program Saya', exact: true })).toBeVisible();
  await expect(page.getByText(fixture.dashboardProgramName, { exact: true })).toBeVisible();
  await page.getByRole('link', { name: new RegExp(fixture.dashboardProgramName) }).click();
  await expect(page.getByRole('heading', { name: fixture.dashboardProgramName, exact: true })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Course dalam Program' })).toBeVisible();
  await expect(page.getByText(/wajib|opsional/i)).toHaveCount(0);
  await expectHealthyLayout(page);

  const courseAction = page.getByRole('link', { name: /Lanjutkan Course|Mulai Course|Lihat Course/ }).first();
  await expect(courseAction).toBeVisible();
  await courseAction.click();
  await expect(page).toHaveURL(/\/me\/courses\/\d+(?:\/items\/\d+)?$/);
  await expect(page.getByText('Course Keamanan E2E', { exact: true }).first()).toBeVisible();

  expect(health.consoleErrors).toEqual([]);
  expect(health.pageErrors).toEqual([]);
  expect(health.serverErrors).toEqual([]);
});
