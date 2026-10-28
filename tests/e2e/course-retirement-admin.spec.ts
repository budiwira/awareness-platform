import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { mkdirSync, readFileSync } from 'node:fs';

const artifacts = 'report_artifacts/course-final-qa';
const fixture = JSON.parse(readFileSync(`${artifacts}/retirement-admin-fixture.json`, 'utf8')) as {
  course_id: number;
  platform_email: string;
  password: string;
  draft_version_id: number;
};

async function assertNoOverflow(page: Page) {
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
}

async function assertNoSeriousAxeViolations(page: Page) {
  await page.waitForFunction(() => document.getAnimations().every((animation) => animation.playState === 'finished'));
  const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(result.violations.filter(({ impact }) => ['serious', 'critical'].includes(impact ?? ''))).toEqual([]);
}

async function setTheme(page: Page, theme: 'light' | 'dark') {
  if (await page.locator('html').getAttribute('data-theme') !== theme) {
    await page.getByRole('button', { name: 'Ganti tema' }).click();
  }
  await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
}

test('Platform Admin retires a Course with accessible confirmation and preserved history', async ({ page }) => {
  test.setTimeout(90_000);
  mkdirSync(artifacts, { recursive: true });

  const browserErrors: string[] = [];
  page.on('console', (message) => { if (message.type() === 'error') browserErrors.push(`console: ${message.text()}`); });
  page.on('pageerror', (error) => browserErrors.push(`pageerror: ${error.message}`));
  page.on('response', (response) => {
    if (response.status() >= 500) browserErrors.push(`${response.status()} ${response.url()}`);
  });
  page.on('requestfailed', (request) => {
    if (request.failure()?.errorText !== 'net::ERR_ABORTED') browserErrors.push(`failed: ${request.url()}`);
  });

  await page.goto('/login');
  const email = page.getByLabel('Work Email');
  if (await email.isVisible()) {
    await email.fill(fixture.platform_email);
    await page.locator('input[type="password"]').fill(fixture.password);
    await page.getByRole('button', { name: 'Sign In', exact: true }).click();
    await page.waitForURL('**/dashboard');
  } else {
    await expect(page).toHaveURL(/\/platform\/dashboard$/);
  }

  const courseUrl = `/platform/courses/${fixture.course_id}`;
  await page.goto(courseUrl);
  await expect(page.getByRole('heading', { name: 'Retirement Course' })).toBeVisible();
  const retireButton = page.getByRole('button', { name: 'Retire Course' });
  await expect(retireButton).toBeVisible();
  await page.screenshot({ path: `${artifacts}/01-active-course-actions.png`, fullPage: true });

  await page.setViewportSize({ width: 390, height: 844 });
  await assertNoOverflow(page);
  await retireButton.click();
  const dialog = page.getByRole('dialog', { name: 'Retire Course secara permanen?' });
  await expect(dialog).toBeVisible();
  await expect(page.getByLabel('Alasan retirement')).toBeFocused();
  await page.waitForFunction(() => document.getAnimations().every((animation) => animation.playState === 'finished'));
  await expect(dialog).toContainText('Penugasan baru dan penambahan Course ke Package dihentikan.');
  await expect(dialog).toContainText('Penugasan learner yang sudah ada tetap berjalan.');
  const mobileDialogBounds = await dialog.boundingBox();
  expect(mobileDialogBounds).not.toBeNull();
  expect(mobileDialogBounds?.width).toBeLessThanOrEqual(390);
  await page.screenshot({ path: `${artifacts}/07-mobile-retire-dialog.png` });
  await page.keyboard.press('Escape');
  await expect(dialog).toBeHidden();
  await expect(retireButton).toBeFocused();

  await retireButton.click();
  const retirementDialog = page.getByRole('dialog', { name: 'Retire Course secara permanen?' });
  const reason = page.getByLabel('Alasan retirement');
  await page.screenshot({ path: `${artifacts}/02-retire-confirmation.png` });
  await assertNoSeriousAxeViolations(page);

  await page.keyboard.press('Shift+Tab');
  await expect(retirementDialog.getByRole('button', { name: 'Konfirmasi Retire Course' })).toBeFocused();
  await page.keyboard.press('Tab');
  await expect(reason).toBeFocused();
  await reason.fill('   ');
  await retirementDialog.getByRole('button', { name: 'Konfirmasi Retire Course' }).click();
  await expect(retirementDialog.getByRole('alert')).toContainText('Alasan retirement wajib diisi.');
  await expect(reason).toHaveValue('   ');
  await page.screenshot({ path: `${artifacts}/03-retire-reason-validation.png` });
  await assertNoSeriousAxeViolations(page);

  await reason.fill('Kurikulum digantikan dengan materi terbaru.');
  await page.route(`**/platform/courses/${fixture.course_id}/retire`, async (route) => {
    await new Promise((resolve) => setTimeout(resolve, 900));
    await route.continue();
  });
  await retirementDialog.getByRole('button', { name: 'Konfirmasi Retire Course' }).click();
  const pendingSubmit = retirementDialog.getByRole('button', { name: 'Menutup Course…' });
  await expect(pendingSubmit).toBeDisabled();
  await page.screenshot({ path: `${artifacts}/04-retirement-pending.png` });
  await page.waitForURL(`**${courseUrl}`);
  await expect(page.getByRole('heading', { name: 'Retired', exact: true })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Retire Course' })).toHaveCount(0);
  await expect(page.getByRole('button', { name: /restore|reactivate|unretire/i })).toHaveCount(0);
  await expect(page.getByRole('link', { name: /restore|reactivate|unretire/i })).toHaveCount(0);
  await expect(page.getByText('Course retired', { exact: true })).toBeVisible();
  await page.getByText('Course berhasil ditutup.').waitFor({ state: 'hidden' });
  await page.setViewportSize({ width: 1440, height: 1400 });
  await page.evaluate(() => window.scrollTo(0, 0));
  await page.waitForFunction(() => document.getAnimations().every((animation) => animation.playState === 'finished'));
  await page.screenshot({ path: `${artifacts}/05-retired-course-state.png` });

  for (const width of [390, 768, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    await assertNoOverflow(page);
    await expect(page.getByRole('heading', { name: 'Retired', exact: true })).toBeVisible();
    await assertNoSeriousAxeViolations(page);
  }

  await page.getByRole('tab', { name: 'Curriculum' }).click();
  await expect(page.getByRole('heading', { name: 'Riwayat Modul' })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Riwayat Artikel' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Add Module' })).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Edit', exact: true })).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Article', exact: true })).toHaveCount(0);
  await page.screenshot({ path: `${artifacts}/06-retired-course-history.png`, fullPage: true });

  await page.getByRole('tab', { name: 'Readiness' }).click();
  await expect(page.getByRole('heading', { name: `Riwayat Draft v1` })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Publish Course' })).toHaveCount(0);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await setTheme(page, 'dark');
  await page.screenshot({ path: `${artifacts}/08-dark-retired-state.png`, fullPage: true });
  await assertNoOverflow(page);
  await assertNoSeriousAxeViolations(page);

  expect(browserErrors).toEqual([]);
});
