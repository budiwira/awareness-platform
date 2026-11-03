import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page } from '@playwright/test';
import { readFileSync } from 'fs';
import { dirname, resolve } from 'path';
import { fileURLToPath } from 'url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = dirname(__filename);
const metadata = JSON.parse(
  readFileSync(resolve(__dirname, '.fixtures/ttx.json'), 'utf-8'),
);

const viewports = [
  { name: 'mobile', width: 390, height: 844 },
  { name: 'tablet', width: 768, height: 1024 },
  { name: 'desktop', width: 1440, height: 900 },
] as const;

const themes = ['light', 'dark'] as const;

async function useTheme(page: Page, theme: 'light' | 'dark') {
  await page.addInitScript((selectedTheme) => {
    window.__ttxXssExecuted = false;
    localStorage.setItem('theme', selectedTheme);
  }, theme);
}

async function expectNoSeriousAxeViolations(page: Page) {
  await page.waitForTimeout(250);
  const results = await new AxeBuilder({ page }).analyze();
  const violations = results.violations.filter(
    (violation) => violation.impact === 'critical' || violation.impact === 'serious',
  );

  expect(violations).toEqual([]);
}

function collectUnexpectedBrowserErrors(page: Page) {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(`pageerror: ${error.message}`));
  page.on('console', (message) => {
    if (message.type() === 'error') errors.push(`console: ${message.text()}`);
  });
  page.on('requestfailed', (request) => {
    errors.push(`requestfailed: ${request.method()} ${request.url()}`);
  });
  page.on('response', (response) => {
    if (response.status() >= 500) errors.push(`response: ${response.status()} ${response.url()}`);
  });

  return errors;
}

async function postWithCsrf(page: Page, url: string, body: Record<string, unknown> = {}) {
  return page.evaluate(async ({ endpoint, payload }) => {
    const token = decodeURIComponent(
      document.cookie
        .split('; ')
        .find((cookie) => cookie.startsWith('XSRF-TOKEN='))
        ?.split('=')
        .slice(1)
        .join('=') ?? '',
    );
    const response = await fetch(endpoint, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-XSRF-TOKEN': token,
      },
      body: JSON.stringify(payload),
    });

    return { status: response.status, body: await response.json() };
  }, { endpoint: url, payload: body });
}

for (const viewport of viewports) {
  for (const theme of themes) {
    test(`historical rich content is safe and accessible at ${viewport.name} in ${theme}`, async ({ page }) => {
      const browserErrors = collectUnexpectedBrowserErrors(page);
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      await useTheme(page, theme);
      await page.goto(`/ttx/sessions/${metadata.securitySessionId}/console`);
      await expect(page.locator('.console-header')).toBeVisible();
      await expect(page.locator('.inject-card')).toBeVisible();

      await expect(page.getByText('Konten historis TTX-1')).toBeVisible();
      await expect(page.locator('.inject-card-body strong')).toHaveText('aman');
      await expect(page.locator('.inject-card-body img, .inject-card-body script')).toHaveCount(0);
      await expect(page.getByText('tautan berbahaya')).not.toHaveAttribute('href', /javascript:/);
      await expect.poll(() => page.evaluate(() => window.__ttxXssExecuted)).toBe(false);
      await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
      await expectNoSeriousAxeViolations(page);

      await page.goto(`/tenant/ttx/exercises/${metadata.legacyExerciseId}`);
      await expect(page.getByText('Exercise lama hanya-baca untuk pelaksanaan')).toBeVisible();
      await expect(page.getByRole('link', { name: 'Buat Session' })).toBeVisible();
      await expect(page.getByRole('button', { name: /Advance Fase/i })).toHaveCount(0);
      await expect(page.getByRole('link', { name: 'Isi Evaluasi' })).toHaveCount(0);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
      await expectNoSeriousAxeViolations(page);

      await page.goto(`/tenant/ttx/exercises/${metadata.legacyExerciseId}/evaluate`);
      await expect(page.getByText('Evaluasi historis hanya-baca')).toBeVisible();
      await expect(page.getByText('88', { exact: true })).toBeVisible();
      await expect(page.getByRole('button', { name: /Simpan Evaluasi/i })).toHaveCount(0);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
      await expectNoSeriousAxeViolations(page);
      expect(browserErrors).toEqual([]);
    });
  }
}

test('legacy execution endpoints return the canonical read-only contract without mutation', async ({ page }) => {
  await page.goto(`/tenant/ttx/exercises/${metadata.legacyExerciseId}`);

  const advance = await postWithCsrf(
    page,
    `/tenant/ttx/exercises/${metadata.legacyExerciseId}/advance`,
  );
  expect(advance.status).toBe(409);
  expect(advance.body.code).toBe('legacy_ttx_runtime_read_only');

  const evaluate = await postWithCsrf(
    page,
    `/tenant/ttx/exercises/${metadata.legacyExerciseId}/evaluate`,
    { aar_notes: 'Browser mutation must be rejected', scores: { 1: 1 } },
  );
  expect(evaluate.status).toBe(409);
  expect(evaluate.body.code).toBe('legacy_ttx_runtime_read_only');

  await page.reload();
  await expect(page.getByText('Koordinasi historis terdokumentasi.')).toBeVisible();
  await page.goto(`/tenant/ttx/exercises/${metadata.legacyExerciseId}/evaluate`);
  await expect(page.getByText('88', { exact: true })).toBeVisible();
});

test('Sessions is the primary Tabletop navigation and CTAs are keyboard reachable', async ({ page }) => {
  await page.goto('/tenant/ttx/sessions');
  await expect(page.getByRole('heading', { name: 'Sessions', exact: true })).toBeVisible();

  await page.goto(`/tenant/ttx/exercises/${metadata.legacyExerciseId}`);
  const sessionsLink = page.getByRole('link', { name: 'Buat Session' });
  await sessionsLink.focus();
  await expect(sessionsLink).toBeFocused();
  expect(await sessionsLink.evaluate((element) => element.matches(':focus-visible'))).toBe(true);

  await page.goto(`/tenant/ttx/exercises/${metadata.legacyExerciseId}/evaluate`);
  const evaluationSessionsLink = page.getByRole('link', { name: 'Buka Tabletop Sessions' });
  await evaluationSessionsLink.focus();
  await expect(evaluationSessionsLink).toBeFocused();
  expect(await evaluationSessionsLink.evaluate((element) => element.matches(':focus-visible'))).toBe(true);
});

test('Session filters distinguish active data from no matching results across responsive themes', async ({ page }) => {
  const browserErrors = collectUnexpectedBrowserErrors(page);

  for (const theme of themes) {
    await page.goto('/tenant/ttx/sessions');
    await page.evaluate((selectedTheme) => localStorage.setItem('theme', selectedTheme), theme);
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);

    const search = page.getByRole('searchbox', { name: 'Cari Session atau Exercise' });
    const status = page.getByRole('combobox', { name: 'Status' });
    const facilitator = page.getByRole('combobox', { name: 'Fasilitator' });
    await expect(search).toBeVisible();
    await expect(status).toBeVisible();
    await expect(facilitator).toBeVisible();

    for (const viewport of viewports) {
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      await search.fill(`tidak-ada-session-${viewport.name}`);
      await expect(page.getByRole('heading', { name: 'Tidak ada Session yang cocok' })).toBeVisible();
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
      await page.getByRole('region', { name: 'Temukan Session' }).getByRole('button', { name: 'Hapus filter' }).click();
      await expect(page.locator('.runtime-session-card').first()).toBeVisible();
    }

    await page.setViewportSize({ width: 1440, height: 900 });
    await search.focus();
    await expect(search).toBeFocused();
    expect(await search.evaluate((element) => element.matches(':focus-visible'))).toBe(true);
    await expectNoSeriousAxeViolations(page);
  }

  expect(browserErrors).toEqual([]);
});

test('completed facilitator result print retains deterministic report content and hides application controls', async ({ page }) => {
  const browserErrors = collectUnexpectedBrowserErrors(page);
  await page.goto(`/ttx/sessions/${metadata.completedSessionId}/result`);
  await expect(page.getByRole('heading', { name: 'E2E Completed History' })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Evaluasi Kualitatif & Findings' })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Action Items' })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'After-Action Summary' })).toBeVisible();

  await page.emulateMedia({ media: 'print' });
  await expect(page.locator('.app-shell > aside')).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Buka menu navigasi' })).toBeVisible();
  await expect(page.locator('.app-shell-topbar')).toBeHidden();
  await expect(page.getByRole('button', { name: 'Cetak Hasil / AAR' })).toBeHidden();
  await expect(page.getByRole('button', { name: 'Segarkan' })).toBeHidden();
  await expect(page.getByRole('heading', { name: 'E2E Completed History' })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Evaluasi Kualitatif & Findings' })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Action Items' })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'After-Action Summary' })).toBeVisible();
  expect(browserErrors).toEqual([]);
});

declare global {
  interface Window {
    __ttxXssExecuted: boolean;
  }
}
