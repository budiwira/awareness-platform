import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Browser, type BrowserContext, type Page } from '@playwright/test';
import { execSync } from 'child_process';
import { readFileSync } from 'fs';
import { dirname, resolve } from 'path';
import { fileURLToPath } from 'url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = dirname(__filename);
const metadata = JSON.parse(readFileSync(resolve(__dirname, '.fixtures/ttx.json'), 'utf-8'));
const e2eEnv = { ...process.env, APP_ENV: 'e2e', DB_DATABASE: 'awareness_e2e', DB_OWNER_DATABASE: 'awareness_e2e' };
test.setTimeout(60_000);

const viewports = [
  { name: '390', width: 390, height: 844 },
  { name: '768', width: 768, height: 1024 },
  { name: '1440', width: 1440, height: 900 },
] as const;
const themes = ['light', 'dark'] as const;

function setEntitlement(state: 'entitled' | 'removed' | 'restored') {
  execSync(`php artisan ttx:e2e-entitlement ${state}`, {
    cwd: resolve(__dirname, '../..'),
    env: e2eEnv,
    stdio: 'pipe',
    timeout: 15_000,
  });
}

async function loginAs(browser: Browser, email: string): Promise<{ context: BrowserContext; page: Page }> {
  const context = await browser.newContext({
    baseURL: 'http://127.0.0.1:8001',
    storageState: { cookies: [], origins: [] },
  });
  const page = await context.newPage();
  await page.goto('/login');
  await page.getByLabel('Email').fill(email);
  await page.locator('input[type="password"]').fill('password');
  await page.locator('button[type="submit"]').click();
  await page.waitForURL('**/dashboard');

  return { context, page };
}

function collectUnexpectedBrowserErrors(page: Page) {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(`pageerror: ${error.message}`));
  page.on('console', (message) => {
    if (message.type() === 'error') errors.push(`console: ${message.text()}`);
  });
  page.on('requestfailed', (request) => errors.push(`requestfailed: ${request.method()} ${request.url()}`));
  page.on('response', (response) => {
    if (response.status() >= 500) errors.push(`response: ${response.status()} ${response.url()}`);
  });

  return errors;
}

async function expectNoSeriousAxeViolations(page: Page) {
  const results = await new AxeBuilder({ page }).analyze();
  expect(results.violations.filter(({ impact }) => impact === 'serious' || impact === 'critical')).toEqual([]);
}

async function expectDenied(page: Page, path: string) {
  const response = await page.goto(path);
  expect([403, 404]).toContain(response?.status());
}

test.describe.serial('TTX-2 runtime authority and entitlement browser contract', () => {
  test.beforeEach(() => setEntitlement('restored'));
  test.afterAll(() => setEntitlement('restored'));

  test('facilitator loses explicit nonterminal access and resumes the same session after restoration', async ({ page }) => {
    const errors = collectUnexpectedBrowserErrors(page);
    const path = `/ttx/sessions/${metadata.securitySessionId}/console`;

    await page.goto(path);
    await expect(page.locator('.console-header')).toBeVisible();
    await expect(page.getByText('Konten historis TTX-1')).toBeVisible();
    await page.getByRole('button', { name: 'Jeda Session' }).click();
    await page.getByRole('button', { name: 'Jeda Session' }).last().click();
    await expect(page.getByText('Session sedang dijeda')).toBeVisible();

    setEntitlement('removed');
    await page.goto(path);
    await expect(page.getByRole('heading', { name: 'Akses Tabletop tidak tersedia' })).toBeVisible();
    await expect(page.getByText(/Data session tetap tersimpan/)).toBeVisible();
    await expect(page.getByText('Konten historis TTX-1')).toHaveCount(0);

    setEntitlement('restored');
    await page.goto(path);
    await expect(page.locator('.console-header')).toBeVisible();
    await expect(page.getByText('Konten historis TTX-1')).toBeVisible();
    await expect(page.getByRole('button', { name: /Lanjutkan Session/ })).toBeVisible();
    await page.getByRole('button', { name: /Lanjutkan Session/ }).click();
    await expect(page.locator('.console-header-meta').getByText('Berlangsung')).toBeVisible();
    expect(errors).toEqual([]);
  });

  test('assigned participant is blocked after removal while completed safe history remains available', async ({ browser }) => {
    const { context, page } = await loginAs(browser, metadata.actors.participant);
    const errors = collectUnexpectedBrowserErrors(page);

    await page.goto(`/ttx/sessions/${metadata.conflictSessionId}/workspace`);
    await expect(page.getByRole('heading', { name: 'E2E Conflict Session' })).toBeVisible();

    setEntitlement('removed');
    await page.goto(`/ttx/sessions/${metadata.conflictSessionId}/workspace`);
    await expect(page.getByRole('heading', { name: 'Akses Tabletop tidak tersedia' })).toBeVisible();
    await expect(page.getByText('Contain the phishing email immediately.')).toHaveCount(0);

    await page.goto(`/ttx/sessions/${metadata.completedSessionId}/participant-result`);
    await expect(page.getByRole('heading', { name: 'E2E Completed History' })).toBeVisible();
    await expect(page.getByText('Tim menyelesaikan exercise dan mempertahankan koordinasi yang aman.')).toBeVisible();
    await expect(page.getByText('E2E PRIVATE FACILITATOR EVIDENCE')).toHaveCount(0);
    expect(errors).toEqual([]);
    await context.close();
  });

  test('unrelated learner noncreator admin foreign tenant and platform admin are denied direct evidence URLs', async ({ browser }) => {
    for (const [email, path] of [
      [metadata.actors.unrelatedLearner, `/ttx/sessions/${metadata.conflictSessionId}/workspace`],
      [metadata.actors.noncreatorAdmin, `/ttx/sessions/${metadata.securitySessionId}/console`],
      [metadata.actors.foreignUser, `/ttx/sessions/${metadata.conflictSessionId}/workspace`],
      [metadata.actors.platformAdmin, `/ttx/sessions/${metadata.securitySessionId}/console`],
    ]) {
      const { context, page } = await loginAs(browser, email);
      await expectDenied(page, path);
      await context.close();
    }
  });

  for (const viewport of viewports) {
    for (const theme of themes) {
      test(`access-loss and completed-history surfaces are responsive and accessible at ${viewport.name} in ${theme}`, async ({ browser }) => {
        setEntitlement('removed');
        const facilitator = await loginAs(browser, metadata.actors.facilitator);
        const participant = await loginAs(browser, metadata.actors.participant);
        const facilitatorErrors = collectUnexpectedBrowserErrors(facilitator.page);
        const participantErrors = collectUnexpectedBrowserErrors(participant.page);

        for (const page of [facilitator.page, participant.page]) {
          await page.setViewportSize({ width: viewport.width, height: viewport.height });
          await page.evaluate((selectedTheme) => localStorage.setItem('theme', selectedTheme), theme);
        }

        await facilitator.page.goto(`/ttx/sessions/${metadata.securitySessionId}/console`);
        await expect(facilitator.page.locator('html')).toHaveAttribute('data-theme', theme);
        await expect(facilitator.page.getByRole('heading', { name: 'Akses Tabletop tidak tersedia' })).toBeVisible();
        const backLink = facilitator.page.getByRole('link', { name: 'Kembali ke daftar session' });
        await backLink.focus();
        await expect(backLink).toBeFocused();
        expect(await backLink.evaluate((element) => element.matches(':focus-visible'))).toBe(true);
        expect(await facilitator.page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
        await expectNoSeriousAxeViolations(facilitator.page);

        await participant.page.goto('/me/tabletop');
        await expect(participant.page.locator('html')).toHaveAttribute('data-theme', theme);
        await expect(participant.page.getByRole('heading', { name: 'Session Tabletop Saya' })).toBeVisible();
        await expect(participant.page.getByRole('heading', { name: 'E2E Completed History' })).toBeVisible();
        await expect(participant.page.getByText(/Jadwal informatif:/).first()).toBeVisible();
        expect(await participant.page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
        await expectNoSeriousAxeViolations(participant.page);

        await participant.page.goto(`/ttx/sessions/${metadata.completedSessionId}/participant-result`);
        await expect(participant.page.locator('html')).toHaveAttribute('data-theme', theme);
        await expect(participant.page.getByRole('heading', { name: 'E2E Completed History' })).toBeVisible();
        expect(await participant.page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
        await expectNoSeriousAxeViolations(participant.page);

        expect(facilitatorErrors).toEqual([]);
        expect(participantErrors).toEqual([]);
        await facilitator.context.close();
        await participant.context.close();
      });
    }
  }
});
