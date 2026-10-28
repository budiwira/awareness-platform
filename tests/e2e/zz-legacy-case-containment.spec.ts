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

async function assertResponsiveThemesAndAxe(page: Page) {
  for (const theme of ['light', 'dark'] as const) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) {
      const directThemeToggle = page.getByRole('button', { name: 'Ganti tema' });
      if (await directThemeToggle.count()) {
        await directThemeToggle.click();
      } else {
        await page.getByRole('button', { name: 'Buka menu akun' }).click();
        await page.getByRole('menuitem', { name: /Gunakan tema/ }).dispatchEvent('click');
      }
    }
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await page.waitForFunction(() => document.getAnimations().every(animation => animation.playState === 'finished'));
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
      const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
      expect(result.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
    }
  }
}

test('legacy standalone Case Study is contained while existing progress and history remain usable', async ({ page }) => {
  test.setTimeout(240_000);
  const runtimeErrors: string[] = [];
  page.on('pageerror', error => runtimeErrors.push(`pageerror: ${error.message}`));
  page.on('requestfailed', request => {
    if (request.failure()?.errorText !== 'net::ERR_ABORTED') runtimeErrors.push(`failed: ${request.url()}`);
  });
  page.on('response', response => {
    if (response.status() >= 500) runtimeErrors.push(`${response.status()} ${response.url()}`);
  });

  await page.goto('/platform/cases');
  await expect(page.getByText('Referensi Case Study standalone')).toBeVisible();
  await expect(page.getByRole('button', { name: /Buat Case Study/ })).toHaveCount(0);
  await expect(page.getByRole('link', { name: 'Lihat arsip' }).first()).toBeVisible();
  const mutationStatuses = await page.evaluate(async ({ caseId }) => {
    const status = async (request: Promise<unknown>) => {
      try { await request; return 200; } catch (error: any) { return error.response?.status ?? 0; }
    };
    return Promise.all([
      status(window.axios.post('/platform/cases', { title: 'Tidak boleh dibuat' })),
      status(window.axios.post(`/platform/cases/${caseId}/publish`)),
      status(window.axios.post(`/platform/cases/${caseId}/archive`)),
      status(window.axios.post(`/platform/cases/${caseId}/scenes`, { situation: 'Tidak boleh ditambah' })),
    ]);
  }, { caseId: fixture.validLegacyCaseStudyId });
  expect(mutationStatuses).toEqual([409, 409, 409, 409]);
  await page.getByRole('link', { name: 'Lihat arsip' }).first().click();
  await expect(page.getByText('Konten legacy tidak dapat diubah')).toBeVisible();
  await expect(page.getByText('Tambah Scene')).toHaveCount(0);
  await assertResponsiveThemesAndAxe(page);

  await login(page, fixture.learnerEmail);
  await page.goto('/me/cases');
  await expect(page.getByText('Belum ada riwayat legacy')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Mulai' })).toHaveCount(0);
  const startStatus = await page.evaluate(async ({ caseId }) => {
    try { await window.axios.post(`/me/cases/${caseId}/start`); return 200; }
    catch (error: any) { return error.response?.status ?? 0; }
  }, { caseId: fixture.validLegacyCaseStudyId });
  expect(startStatus).toBe(409);

  await login(page, fixture.legacyInProgressLearnerEmail);
  await page.goto('/me/cases');
  await expect(page.getByText('Sedang dikerjakan')).toBeVisible();
  await page.getByRole('link', { name: 'Lanjutkan' }).focus();
  await page.keyboard.press('Enter');
  await expect(page.getByText('Lanjutkan partisipasi legacy')).toBeVisible();
  await page.getByRole('radio', { name: /Laporkan melalui kanal resmi/ }).check();
  await page.getByRole('button', { name: 'Kumpulkan Keputusan' }).click();
  await expect(page).toHaveURL(new RegExp(`/me/cases/result/${fixture.legacyInProgressParticipationId}$`));
  await expect(page.getByText('Histori Case Study legacy')).toBeVisible();
  await expect(page.getByText('Skor keputusan Anda')).toBeVisible();
  await assertResponsiveThemesAndAxe(page);

  await login(page, fixture.legacyHistoryLearnerEmail);
  await page.goto('/me/cases');
  await expect(page.getByText('Selesai · Skor 100')).toBeVisible();
  await page.getByRole('link', { name: 'Lihat Hasil' }).click();
  await expect(page.getByText('Histori Case Study legacy')).toBeVisible();
  await expect(page.getByText('Verifikasi melalui kanal resmi membatasi risiko.')).toBeVisible();
  await assertResponsiveThemesAndAxe(page);

  await login(page, fixture.learnerEmail);
  const foreignHistory = await page.goto(`/me/cases/result/${fixture.legacyHistoryParticipationId}`);
  expect([403, 404]).toContain(foreignHistory?.status());

  await login(page, fixture.caseLearnerEmail);
  await page.goto('/me/courses');
  await expect(page.getByText('Case Study Learner E2E')).toBeVisible();
  expect(runtimeErrors).toEqual([]);
});
