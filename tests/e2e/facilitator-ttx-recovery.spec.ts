import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Browser, type BrowserContext, type Page, type Route } from '@playwright/test';
import { execFileSync } from 'child_process';
import { readFileSync } from 'fs';
import { dirname, resolve } from 'path';
import { fileURLToPath } from 'url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = dirname(__filename);
const metadata = JSON.parse(readFileSync(resolve(__dirname, '.fixtures/ttx.json'), 'utf-8'));
const repository = resolve(__dirname, '../..');
const e2eEnv = { ...process.env, APP_ENV: 'e2e', DB_DATABASE: 'awareness_e2e', DB_OWNER_DATABASE: 'awareness_e2e' };

function artisan(args: string[]) {
  execFileSync('php', ['artisan', ...args], { cwd: repository, env: e2eEnv, stdio: 'pipe', timeout: 60_000 });
}

async function login(browser: Browser, email: string, expectedName: string): Promise<{ context: BrowserContext; page: Page }> {
  const context = await browser.newContext({ baseURL: 'http://127.0.0.1:8001', storageState: { cookies: [], origins: [] } });
  const page = await context.newPage();
  await page.goto('/login');
  await page.getByLabel('Email').fill(email);
  await page.locator('input[type="password"]').fill('password');
  await page.getByRole('button', { name: /sign in/i }).click();
  await page.waitForURL('**/dashboard');
  await expect(page.getByRole('banner').getByText(expectedName, { exact: true }).first()).toBeVisible();
  return { context, page };
}

async function request(page: Page, method: 'POST' | 'DELETE', url: string, body: Record<string, unknown> = {}) {
  return page.evaluate(async ({ requestMethod, endpoint, payload }) => {
    const token = decodeURIComponent(document.cookie.split('; ').find(cookie => cookie.startsWith('XSRF-TOKEN='))?.split('=').slice(1).join('=') ?? '');
    const response = await fetch(endpoint, {
      method: requestMethod,
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': token },
      body: requestMethod === 'DELETE' ? undefined : JSON.stringify(payload),
    });
    return response.status;
  }, { requestMethod: method, endpoint: url, payload: body });
}

async function expectAccessible(page: Page) {
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  const result = await new AxeBuilder({ page }).analyze();
  expect(result.violations.filter(({ impact }) => impact === 'serious' || impact === 'critical')).toEqual([]);
}

test.describe.serial('TTX-4D facilitator recovery', () => {
  test.setTimeout(180_000);
  test.beforeEach(() => artisan(['ttx:e2e-entitlement', 'restored']));
  test.afterAll(() => artisan(['ttx:e2e-entitlement', 'restored']));

  test('stale advance returns 409, selects the new inject, and survives refresh and relogin', async ({ page, browser }) => {
    const path = `/ttx/sessions/${metadata.recoverySessionId}/console`;
    const cofac = await login(browser, metadata.actors.noncreatorAdmin, 'E2E Admin');
    await page.goto(path);
    await cofac.page.goto(path);
    await expect(page.locator('.inject-card-title')).toHaveText('Inject 1: Scenario Update');
    await expect(cofac.page.getByRole('button', { name: 'Batalkan Session' })).toHaveCount(0);

    await page.getByRole('button', { name: 'Lanjut ke Inject Berikutnya' }).click();
    await expect(page.locator('.inject-card-title')).toHaveText('Inject 2: Scenario Update');

    const staleResponse = cofac.page.waitForResponse(response => response.url().endsWith('/advance') && response.request().method() === 'POST');
    await cofac.page.getByRole('button', { name: 'Lanjut ke Inject Berikutnya' }).click();
    expect((await staleResponse).status()).toBe(409);
    await expect(cofac.page.getByText('Kondisi Session berubah di tempat lain. Data terbaru telah dimuat.')).toBeVisible();
    await expect(cofac.page.locator('.inject-card-title')).toHaveText('Inject 2: Scenario Update');

    await cofac.page.reload();
    await expect(cofac.page.locator('.inject-card-title')).toHaveText('Inject 2: Scenario Update');
    await cofac.context.close();

    const relogged = await login(browser, metadata.actors.noncreatorAdmin, 'E2E Admin');
    await relogged.page.goto(path);
    await expect(relogged.page.locator('.inject-card-title')).toHaveText('Inject 2: Scenario Update');
    await relogged.context.close();
  });

  test('stale pause and resume reconcile both facilitators without repeating commands', async ({ page, browser }) => {
    const path = `/ttx/sessions/${metadata.recoveryPauseSessionId}/console`;
    const cofac = await login(browser, metadata.actors.noncreatorAdmin, 'E2E Admin');
    await page.goto(path);
    await cofac.page.goto(path);

    await page.getByRole('button', { name: 'Jeda Session' }).first().click();
    await page.getByRole('button', { name: 'Jeda Session' }).last().click();
    await expect(page.locator('.console-header')).toHaveAttribute('data-status', 'paused');

    const stalePause = cofac.page.waitForResponse(response => response.url().endsWith('/pause') && response.request().method() === 'POST');
    await cofac.page.getByRole('button', { name: 'Jeda Session' }).first().click();
    await cofac.page.getByRole('button', { name: 'Jeda Session' }).last().click();
    expect((await stalePause).status()).toBe(409);
    await expect(cofac.page.locator('.console-header')).toHaveAttribute('data-status', 'paused');

    await cofac.page.getByRole('button', { name: 'Lanjutkan Session' }).click();
    await expect(cofac.page.locator('.console-header')).toHaveAttribute('data-status', 'in_progress');
    const staleResume = page.waitForResponse(response => response.url().endsWith('/resume') && response.request().method() === 'POST');
    await page.getByRole('button', { name: 'Lanjutkan Session' }).click();
    expect((await staleResume).status()).toBe(409);
    await expect(page.locator('.console-header')).toHaveAttribute('data-status', 'in_progress');
    await cofac.context.close();
  });

  test('command-wide gate blocks cross-command actions while pause is pending', async ({ page }) => {
    await page.goto(`/ttx/sessions/${metadata.recoveryGateSessionId}/console`);
    let heldRoute: Route | null = null;
    let releaseRoute: (() => void) | null = null;
    const held = new Promise<void>(resolve => { releaseRoute = resolve; });
    await page.route(`**/ttx/sessions/${metadata.recoveryGateSessionId}/pause`, async route => {
      heldRoute = route;
      await held;
      await route.continue();
    }, { times: 1 });

    await page.getByRole('button', { name: 'Jeda Session' }).first().click();
    await page.getByRole('button', { name: 'Jeda Session' }).last().click();
    await expect.poll(() => heldRoute !== null).toBe(true);
    await expect(page.getByRole('button', { name: 'Batalkan Session' })).toBeDisabled();
    await expect(page.getByRole('button', { name: 'Segarkan' })).toBeDisabled();
    await expect(page.getByRole('button', { name: 'Lanjut ke Inject Berikutnya' })).toBeDisabled();

    releaseRoute?.();
    await expect(page.locator('.console-header')).toHaveAttribute('data-status', 'paused');
  });

  for (const theme of ['light', 'dark'] as const) {
    for (const viewport of [{ width: 390, height: 844 }, { width: 768, height: 1024 }, { width: 1440, height: 900 }]) {
      test(`unknown outcome requires reconciliation at ${viewport.width}px in ${theme}`, async ({ page }) => {
        await page.setViewportSize(viewport);
        await page.goto(`/ttx/sessions/${metadata.recoveryUnknownSessionId}/console`);
        await page.evaluate(selected => localStorage.setItem('theme', selected), theme);
        await page.reload();
        await page.route(`**/ttx/sessions/${metadata.recoveryUnknownSessionId}/pause`, route => route.abort('connectionreset'), { times: 1 });
        await page.getByRole('button', { name: 'Jeda Session' }).first().click();
        await page.getByRole('button', { name: 'Jeda Session' }).last().click();

        await expect(page.getByText('Hasil tindakan belum dapat dipastikan. Segarkan dan cocokkan kondisi Session sebelum melanjutkan.')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Batalkan Session' })).toBeDisabled();
        await expect(page.getByRole('button', { name: 'Lanjut ke Inject Berikutnya' })).toBeDisabled();
        await page.getByRole('button', { name: 'Segarkan dan cocokkan' }).click();
        await expect(page.getByText('Data Session telah dicocokkan dengan server.')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Jeda Session' }).first()).toBeEnabled();
        await expect(page.getByText(/Diperbarui pukul/)).toBeVisible();
        await expectAccessible(page);
      });
    }
  }

  test('prepare protects drafts and exits safely after cofacilitator removal', async ({ page, browser }) => {
    const path = `/tenant/ttx/sessions/${metadata.recoveryPreparationSessionId}/prepare`;
    const cofac = await login(browser, metadata.actors.noncreatorAdmin, 'E2E Admin');
    await cofac.page.goto(path);
    const notes = cofac.page.getByRole('textbox', { name: 'Preparation Recovery Team' });
    await notes.fill('Draf lokal yang harus dipertahankan');
    await cofac.page.getByRole('button', { name: 'Segarkan' }).click();
    const discardDialog = cofac.page.getByRole('dialog', { name: 'Buang perubahan catatan?' });
    await discardDialog.getByRole('button', { name: 'Tetap di sini' }).click();
    await expect(notes).toHaveValue('Draf lokal yang harus dipertahankan');
    await cofac.page.getByRole('button', { name: 'Segarkan' }).click();
    await discardDialog.getByRole('button', { name: 'Buang dan segarkan' }).click();
    await expect(notes).toHaveValue('Preserve this server baseline.');

    await page.goto(path);
    expect(await request(page, 'DELETE', `/tenant/ttx/sessions/${metadata.recoveryPreparationSessionId}/facilitators/${metadata.actorIds.noncreatorAdmin}`)).toBe(200);
    await cofac.page.getByRole('button', { name: 'Segarkan' }).click();
    await cofac.page.waitForURL('**/tenant/ttx/sessions');
    await expect(cofac.page.getByText('E2E Preparation Recovery')).toHaveCount(0);
    await cofac.context.close();
  });

  test('debrief discard decisions preserve drafts until explicitly confirmed', async ({ page }) => {
    const path = `/ttx/sessions/${metadata.recoveryDebriefSessionId}/debrief`;
    await page.goto(path);
    const evidence = page.getByLabel('Evidence — fakta teramati').first();
    await evidence.fill('Draf debrief yang belum disimpan');

    const refresh = page.getByRole('button', { name: 'Segarkan', exact: true });
    await refresh.click();
    let decision = page.getByRole('dialog', { name: 'Buang perubahan debrief?' });
    await decision.getByRole('button', { name: 'Tetap di sini' }).click();
    await expect(evidence).toHaveValue('Draf debrief yang belum disimpan');
    await expect(refresh).toBeFocused();

    const cancelSession = page.getByRole('button', { name: 'Batalkan Session' });
    await cancelSession.click();
    decision = page.getByRole('dialog', { name: 'Tinggalkan perubahan debrief?' });
    await decision.getByRole('button', { name: 'Tetap di sini' }).click();
    await expect(evidence).toHaveValue('Draf debrief yang belum disimpan');
    await expect(page.getByRole('dialog', { name: 'Batalkan Session?' })).toHaveCount(0);

    await refresh.click();
    decision = page.getByRole('dialog', { name: 'Buang perubahan debrief?' });
    await decision.getByRole('button', { name: 'Buang dan segarkan' }).click();
    await expect(evidence).not.toHaveValue('Draf debrief yang belum disimpan');
    await expect(page.getByText('Data debrief telah dicocokkan dengan server.')).toBeVisible();
  });

  test('unsaved debrief survives stale cancellation until explicit acknowledgement', async ({ page, browser }) => {
    const path = `/ttx/sessions/${metadata.recoveryDebriefSessionId}/debrief`;
    const cofac = await login(browser, metadata.actors.noncreatorAdmin, 'E2E Admin');
    await cofac.page.goto(path);
    await expect(cofac.page.getByRole('button', { name: 'Batalkan Session' })).toHaveCount(0);
    const evidence = cofac.page.getByLabel('Evidence — fakta teramati').first();
    await evidence.fill('Draf evidence lokal');
    await cofac.page.getByLabel('Finding — makna bukti').first().fill('Draf finding lokal');
    await cofac.page.getByLabel('Rating kualitatif').first().selectOption('effective');

    await page.goto(path);
    expect(await request(page, 'POST', `/tenant/ttx/sessions/${metadata.recoveryDebriefSessionId}/cancel`, { cancellation_reason: 'Dibatalkan dari browser creator.' })).toBe(200);
    const staleSave = cofac.page.waitForResponse(response => response.url().includes('/evaluation') && response.request().method() === 'PUT');
    await cofac.page.getByRole('button', { name: 'Simpan Evaluasi' }).click();
    expect((await staleSave).status()).toBe(409);
    await expect(cofac.page.getByText('Session menjadi terminal di tempat lain. Draf lokal dipertahankan sampai Anda mengakui perubahan.')).toBeVisible();
    await expect(evidence).toHaveValue('Draf evidence lokal');
    await cofac.page.getByRole('button', { name: 'Muat kondisi terbaru' }).click();
    await expect(cofac.page.getByText('Session telah dibatalkan')).toBeVisible();
    await expect(cofac.page.getByRole('button', { name: 'Simpan Evaluasi' })).toHaveCount(0);
    await cofac.context.close();
  });

  test('stale completion reconciles to completed result', async ({ page, browser }) => {
    const path = `/ttx/sessions/${metadata.recoveryCompleteSessionId}/debrief`;
    const cofac = await login(browser, metadata.actors.noncreatorAdmin, 'E2E Admin');
    await cofac.page.goto(path);
    await page.goto(path);
    expect(await request(page, 'POST', `/tenant/ttx/sessions/${metadata.recoveryCompleteSessionId}/complete`)).toBe(200);

    const staleComplete = cofac.page.waitForResponse(response => response.url().endsWith('/complete') && response.request().method() === 'POST');
    await cofac.page.getByRole('button', { name: 'Selesaikan Sesi' }).first().click();
    await cofac.page.getByRole('button', { name: 'Selesaikan Sesi' }).last().click();
    expect((await staleComplete).status()).toBe(409);
    await cofac.page.waitForURL(`**/ttx/sessions/${metadata.recoveryCompleteSessionId}/result`);
    await expect(cofac.page.getByText('Debrief telah final')).toBeVisible();
    await cofac.context.close();
  });

  test('open console exits after entitlement loss and restores the same session', async ({ page }) => {
    const path = `/ttx/sessions/${metadata.recoveryUnknownSessionId}/console`;
    await page.goto(path);
    await expect(page.locator('.console-header')).toHaveAttribute('data-status', 'in_progress');
    artisan(['ttx:e2e-entitlement', 'removed']);
    await page.getByRole('button', { name: 'Segarkan' }).click();
    await page.waitForURL('**/tenant/ttx/sessions');
    artisan(['ttx:e2e-entitlement', 'restored']);
    await page.goto(path);
    await expect(page.locator('.console-header')).toHaveAttribute('data-status', 'in_progress');
  });
});
