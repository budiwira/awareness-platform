import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Browser, type Page } from '@playwright/test';
import { execSync } from 'child_process';
import { readFileSync } from 'fs';
import { dirname, resolve } from 'path';
import { fileURLToPath } from 'url';

const __dirname = dirname(fileURLToPath(import.meta.url));
const metadata = JSON.parse(readFileSync(resolve(__dirname, '.fixtures/ttx.json'), 'utf-8'));
const e2eEnv = { ...process.env, APP_ENV: 'e2e', DB_DATABASE: 'awareness_e2e', DB_OWNER_DATABASE: 'awareness_e2e' };
const viewports = [{ name: '390', width: 390, height: 844 }, { name: '768', width: 768, height: 1024 }, { name: '1440', width: 1440, height: 900 }] as const;
const themes = ['light', 'dark'] as const;
const actorNames: Record<string, string> = {
  'participant@e2e.local': 'E2E Participant',
  'unrelated@e2e.local': 'E2E Unrelated Learner',
  'admin@e2e.local': 'E2E Admin',
  'foreign@e2e.local': 'E2E Foreign Learner',
  'superadmin@platform.local': 'Super Admin',
};
test.setTimeout(60_000);

function setEntitlement(state: 'removed' | 'restored') {
  execSync(`php artisan ttx:e2e-entitlement ${state}`, { cwd: resolve(__dirname, '../..'), env: e2eEnv, stdio: 'pipe' });
}

async function loginAs(browser: Browser, email: string) {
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
  await expect(page.getByText(actorNames[email], { exact: true }).first()).toBeVisible();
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

async function seriousAxeViolations(page: Page) {
  const results = await new AxeBuilder({ page }).analyze();
  return results.violations
    .filter(({ impact }) => impact === 'serious' || impact === 'critical')
    .map(({ id, nodes }) => ({ id, targets: nodes.map(({ target }) => target) }));
}

async function postWithCsrf(page: Page, url: string, body: Record<string, unknown>) {
  const cookies = await page.context().cookies();
  const token = decodeURIComponent(cookies.find(({ name }) => name === 'XSRF-TOKEN')?.value ?? '');
  const response = await page.context().request.post(url, {
    data: body,
    headers: { Accept: 'application/json', 'X-XSRF-TOKEN': token },
  });
  return response.status();
}

async function cancelFrom(page: Page, path: string, reason: string) {
  await page.goto(path);
  const trigger = page.getByRole('button', { name: 'Batalkan Session' }).first();
  await trigger.click();
  const dialog = page.getByRole('dialog');
  await expect(dialog.getByRole('heading', { name: 'Batalkan Session?' })).toBeVisible();
  await expect(dialog.getByLabel('Alasan pembatalan')).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(trigger).toBeFocused();
  await trigger.click();
  const submit = dialog.getByRole('button', { name: 'Batalkan Session' });
  await expect(submit).toBeDisabled();
  await dialog.getByLabel('Alasan pembatalan').fill(reason);
  await expect(submit).toBeEnabled();
  await page.route('**/cancel', async (route) => {
    await new Promise((resolve) => setTimeout(resolve, 200));
    await route.continue();
  }, { times: 1 });
  const cancellationResponse = page.waitForResponse((response) => response.url().endsWith('/cancel'));
  await submit.click();
  await expect(dialog.getByRole('button', { name: 'Membatalkan...' })).toBeDisabled();
  const response = await cancellationResponse;
  expect(response.status()).toBe(200);
  await expect(page.getByText('Session telah dibatalkan')).toBeVisible();
  await expect(page.getByText(reason)).toBeVisible();
  await page.reload();
  await expect(page.getByText('Session telah dibatalkan')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Batalkan Session' })).toHaveCount(0);
}

test.describe.serial('TTX-4B cancellation browser contract', () => {
  test.beforeEach(() => setEntitlement('restored'));
  test.afterAll(() => setEntitlement('restored'));

  test('facilitator cancels in-progress paused and debrief sessions through the mandatory modal', async ({ page }) => {
    const errors = collectUnexpectedBrowserErrors(page);
    await page.goto(`/ttx/sessions/${metadata.cancelDebriefSessionId}/debrief`);
    const finalizeTrigger = page.getByRole('button', { name: 'Selesaikan Sesi' }).first();
    await expect(finalizeTrigger).toHaveClass(/base-btn--primary/);
    await finalizeTrigger.click();
    const finalizeDialog = page.getByRole('dialog');
    await expect(finalizeDialog.getByRole('heading', { name: 'Selesaikan sesi ini?' })).toBeVisible();
    await expect(finalizeDialog.getByRole('button', { name: 'Kembali' })).toBeFocused();
    await expect.poll(() => finalizeDialog.locator('.finalize-modal').evaluate((element) => getComputedStyle(element.parentElement!).opacity)).toBe('1');
    expect(await seriousAxeViolations(page)).toEqual([]);
    await page.keyboard.press('Escape');
    await expect(finalizeTrigger).toBeFocused();

    await cancelFrom(page, `/ttx/sessions/${metadata.cancelSessionId}/console`, 'Risiko operasional in-progress');
    await cancelFrom(page, `/ttx/sessions/${metadata.cancelPausedSessionId}/console`, 'Risiko operasional paused');
    await cancelFrom(page, `/ttx/sessions/${metadata.cancelDebriefSessionId}/debrief`, 'Risiko operasional debrief');
    expect(errors).toEqual([]);
  });

  test('participant sees safe read-only cancelled history without the facilitator reason or final result', async ({ browser }) => {
    const { context, page } = await loginAs(browser, metadata.actors.participant);
    const errors = collectUnexpectedBrowserErrors(page);
    await page.goto(`/ttx/sessions/${metadata.cancelSessionId}/workspace`);
    await expect(page.getByText('Exercise telah dihentikan')).toBeVisible();
    await expect(page.getByText('Preserve the cancellation response.')).toBeVisible();
    await expect(page.getByText('Risiko operasional in-progress')).toHaveCount(0);
    await expect(page.getByText('Hasil Akhir')).toHaveCount(0);
    await expect(page.locator('textarea:not([disabled])')).toHaveCount(0);
    await page.reload();
    await expect(page.getByText('Exercise telah dihentikan')).toBeVisible();
    expect(errors).toEqual([]);
    await context.close();
  });

  test('wrong actors have no cancellation control and entitlement loss blocks the creator', async ({ browser, page }) => {
    for (const email of [metadata.actors.participant, metadata.actors.unrelatedLearner, metadata.actors.noncreatorAdmin, metadata.actors.foreignUser, metadata.actors.platformAdmin]) {
      const actor = await loginAs(browser, email);
      const errors = collectUnexpectedBrowserErrors(actor.page);
      const direct = await actor.context.request.get(`/ttx/sessions/${metadata.readySessionId}/console`);
      expect([403, 404]).toContain(direct.status());
      await expect(actor.page.getByRole('button', { name: 'Batalkan Session' })).toHaveCount(0);
      const cancelStatus = await postWithCsrf(actor.page, `/ttx/sessions/${metadata.readySessionId}/cancel`, { cancellation_reason: 'Unauthorized browser attempt' });
      expect([403, 404]).toContain(cancelStatus);
      expect(errors).toEqual([]);
      await actor.context.close();
    }
    await page.goto(`/ttx/sessions/${metadata.readySessionId}/console`);
    await expect(page.getByRole('button', { name: 'Batalkan Session' })).toBeVisible();
    setEntitlement('removed');
    await page.reload();
    await expect(page.getByRole('heading', { name: 'Akses Tabletop tidak tersedia' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Batalkan Session' })).toHaveCount(0);
    await expect(page.getByText('Respons dan progres yang sudah tersimpan tidak berubah.')).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    expect(await seriousAxeViolations(page)).toEqual([]);
  });

  for (const viewport of viewports) for (const theme of themes) {
    test(`cancelled facilitator and participant states pass responsive Axe at ${viewport.name} ${theme}`, async ({ browser, page }) => {
      const facilitatorErrors = collectUnexpectedBrowserErrors(page);
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      await page.addInitScript((value) => localStorage.setItem('theme', value), theme);
      await page.goto(`/ttx/sessions/${metadata.cancelSessionId}/debrief`);
      await expect(page.getByText('Session telah dibatalkan')).toBeVisible();
      await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
      expect(await seriousAxeViolations(page)).toEqual([]);

      const participant = await loginAs(browser, metadata.actors.participant);
      const participantErrors = collectUnexpectedBrowserErrors(participant.page);
      await participant.page.setViewportSize({ width: viewport.width, height: viewport.height });
      await participant.page.evaluate((value) => localStorage.setItem('theme', value), theme);
      await participant.page.reload();
      await participant.page.goto(`/ttx/sessions/${metadata.cancelSessionId}/workspace`);
      await expect(participant.page.getByText('Exercise telah dihentikan')).toBeVisible();
      await expect(participant.page.locator('html')).toHaveAttribute('data-theme', theme);
      expect(await participant.page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
      expect(await seriousAxeViolations(participant.page)).toEqual([]);
      expect(facilitatorErrors).toEqual([]);
      expect(participantErrors).toEqual([]);
      await participant.context.close();
    });
  }
});
