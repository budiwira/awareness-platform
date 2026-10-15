import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync } from 'node:fs';

const fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/course.json', 'utf-8'));

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(fixture.password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function assertQuality(page: Page) {
  for (const width of [390, 768, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
    expect(result.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
  }
}

async function setTheme(page: Page, theme: 'light' | 'dark') {
  if (await page.locator('html').getAttribute('data-theme') !== theme) {
    await page.getByRole('button', { name: 'Ganti tema' }).click();
  }
  await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
  await page.waitForTimeout(250);
}

test('Case Study Builder, Preview, and learner flow stay authoritative and accessible', async ({ page, isMobile }) => {
  test.skip(isMobile, 'The focused test explicitly covers the 390/768/1440 viewport matrix.');
  test.setTimeout(180_000);
  const browserErrors: string[] = [];
  page.on('pageerror', error => browserErrors.push(`pageerror: ${error.message}`));
  page.on('response', response => { if (response.status() >= 500) browserErrors.push(`${response.status()} ${response.url()}`); });
  page.on('requestfailed', request => { if (request.failure()?.errorText !== 'net::ERR_ABORTED') browserErrors.push(`failed: ${request.url()}`); });

  await page.goto(`/platform/courses/${fixture.caseBuilderCourseId}/curriculum`);
  const item = page.getByRole('heading', { name: 'Respons Phishing E2E', exact: true }).locator('xpath=ancestor::article[1]');
  await item.getByRole('button', { name: 'Edit', exact: true }).click();
  const editor = page.getByRole('dialog', { name: 'Edit case_study' });
  await expect(editor.getByText('Belum siap terbit')).toBeVisible();
  await editor.getByLabel('Situasi').fill('Email mendesak meminta kata sandi.');
  await editor.getByRole('textbox', { name: 'Opsi 1', exact: true }).fill('Laporkan melalui kanal resmi.');
  await editor.getByRole('textbox', { name: 'Opsi 2', exact: true }).fill('Klik tautan dan kirim kata sandi.');
  await editor.getByRole('textbox', { name: 'Feedback edukatif' }).nth(0).fill('Tindakan paling aman.');
  await editor.getByRole('textbox', { name: 'Feedback edukatif' }).nth(1).fill('Kredensial tidak boleh dibagikan.');
  await editor.getByLabel('Kualitas').selectOption('poor');
  await Promise.all([
    page.waitForResponse(response => response.url().includes('/case-study/scenes') && response.request().method() === 'POST' && response.status() < 400),
    editor.getByRole('button', { name: 'Tambah adegan', exact: true }).click(),
  ]);
  await expect(editor.getByText('Siap terbit')).toBeVisible();
  await expect(editor.getByText('Email mendesak meminta kata sandi.')).toBeVisible();

  const importButton = page.getByRole('button', { name: 'Impor Case Study Legacy' });
  await editor.getByRole('button', { name: 'Simpan case_study' }).click();
  await importButton.click();
  const importDialog = page.getByRole('dialog', { name: 'Impor Case Study Legacy' });
  await expect(importDialog).toContainText('Riwayat submission, keputusan learner, skor, dan completion legacy tidak ikut dipindahkan.');
  await page.keyboard.press('Escape');

  for (const theme of ['light', 'dark'] as const) {
    await setTheme(page, theme);
    await assertQuality(page);
  }

  await page.goto(`/platform/courses/${fixture.caseBuilderCourseId}/versions/${fixture.caseBuilderVersionId}/preview`);
  await page.getByRole('button', { name: 'Respons Phishing E2E', exact: true }).click();
  await expect(page.getByText('Kredensial tidak boleh dibagikan.')).toHaveCount(0);
  const unsafePreview = page.getByRole('radio', { name: 'Klik tautan dan kirim kata sandi.' });
  await unsafePreview.focus();
  await page.keyboard.press('Space');
  await page.getByRole('button', { name: 'Kirim keputusan', exact: true }).click();
  await page.getByRole('dialog', { name: 'Kirim keputusan Case Study?' }).getByRole('button', { name: 'Kirim keputusan', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Review keputusan' })).toBeVisible();
  await expect(page.getByText('Skor pembelajaran')).toContainText('0 / 100');
  await expect(page.getByText('Kredensial tidak boleh dibagikan.')).toBeVisible();
  await expect(page.getByText('tidak ada status lulus atau gagal')).toBeVisible();
  await assertQuality(page);
  await page.getByRole('button', { name: 'Reset Preview' }).click();
  await page.getByRole('dialog', { name: 'Reset progres Preview?' }).getByRole('button', { name: 'Reset progres Preview' }).click();
  await page.getByRole('button', { name: 'Respons Phishing E2E', exact: true }).click();
  await expect(page.getByRole('button', { name: 'Kirim keputusan', exact: true })).toBeDisabled();

  await login(page, fixture.caseLearnerEmail);
  await page.goto(`/me/courses/${fixture.caseAssignmentId}/items/${fixture.caseRuntimeItemId}`);
  await expect(page.getByText('Token yang terekspos harus segera dicabut.')).toHaveCount(0);
  await page.getByRole('radio', { name: 'Biarkan token tetap aktif.' }).check();
  await page.getByRole('button', { name: 'Kirim keputusan', exact: true }).click();
  const confirmation = page.getByRole('dialog', { name: 'Kirim keputusan Case Study?' });
  await expect(confirmation).toContainText('tidak dapat diubah');
  await confirmation.getByRole('button', { name: 'Kirim keputusan', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Review keputusan' })).toBeVisible();
  await expect(page.getByText('Skor pembelajaran')).toContainText('0 / 100');
  await expect(page.getByText('Pilihan Anda')).toBeVisible();
  await expect(page.getByText('Best response')).toBeVisible();
  await assertQuality(page);

  await login(page, fixture.learnerEmail);
  const denied = await page.evaluate(async ({ assignmentId, itemId }) => {
    try {
      await window.axios.get(`/me/courses/${assignmentId}/items/${itemId}/case-study`);
      return 200;
    } catch (error: any) {
      return error.response?.status ?? 0;
    }
  }, { assignmentId: fixture.caseAssignmentId, itemId: fixture.caseRuntimeItemId });
  expect(denied).toBe(403);
  expect(browserErrors).toEqual([]);
});
