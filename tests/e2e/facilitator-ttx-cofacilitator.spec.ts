import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Browser, type BrowserContext, type Page } from '@playwright/test';
import { readFileSync } from 'fs';

const metadata = JSON.parse(readFileSync('tests/e2e/.fixtures/ttx.json', 'utf-8'));

async function login(browser: Browser, email: string, expectedName: string): Promise<BrowserContext> {
  const context = await browser.newContext({ storageState: { cookies: [], origins: [] } });
  const page = await context.newPage();
  await page.goto('/login');
  await page.fill('input#email', email);
  await page.locator('input[type="password"]').fill('password');
  await page.getByRole('button', { name: /sign in/i }).click();
  await page.waitForURL('**/dashboard');
  await expect(page.getByRole('banner').getByText(expectedName, { exact: true }).first()).toBeVisible();
  await page.close();
  return context;
}

async function post(page: Page, url: string, body: Record<string, unknown> = {}) {
  return page.evaluate(async ({ endpoint, payload }) => {
    const token = decodeURIComponent(document.cookie.split('; ').find(cookie => cookie.startsWith('XSRF-TOKEN='))?.split('=').slice(1).join('=') ?? '');
    const response = await fetch(endpoint, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': token }, body: JSON.stringify(payload) });
    return response.status;
  }, { endpoint: url, payload: body });
}

test('creator and cofacilitator receive their locked session-scoped UX and authority', async ({ page, browser }) => {
  test.setTimeout(240_000);
  const prepareUrl = `/tenant/ttx/sessions/${metadata.readySessionId}/prepare`;
  const runtimeErrors: string[] = [];
  const watch = (watchedPage: Page) => {
    watchedPage.on('pageerror', error => runtimeErrors.push(`pageerror: ${error.message}`));
    watchedPage.on('console', message => { if (message.type() === 'error') runtimeErrors.push(`console: ${message.text()}`); });
    watchedPage.on('response', response => { if (response.status() >= 500) runtimeErrors.push(`http ${response.status()}: ${response.url()}`); });
    watchedPage.on('requestfailed', request => { if (request.url().startsWith('http://127.0.0.1:8001')) runtimeErrors.push(`request failed: ${request.url()}`); });
  };
  watch(page);

  for (const theme of ['light', 'dark'] as const) {
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await page.goto(prepareUrl);
      if (await page.locator('html').getAttribute('data-theme') !== theme) await page.getByRole('button', { name: 'Ganti tema' }).click();
      // Theme colors intentionally transition for 200 ms; audit the settled UI.
      await page.waitForTimeout(250);
      await expect(page.getByRole('heading', { name: 'Fasilitator Session' })).toBeVisible();
      await expect(page.getByText('Fasilitator utama', { exact: true })).toBeVisible();
      await expect(page.getByLabel('Tambah Co-facilitator')).toBeVisible();
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
      const axe = await new AxeBuilder({ page }).analyze();
      expect(axe.violations.filter(v => v.impact === 'serious' || v.impact === 'critical')).toEqual([]);
    }
  }

  await page.locator('#cofacilitator-user').focus();
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('Enter');
  await expect(page.locator('#cofacilitator-user')).toHaveValue(String(metadata.actorIds.noncreatorAdmin));
  await page.getByRole('button', { name: 'Tambahkan Co-facilitator' }).click();
  await expect(page.getByText('Co-facilitator ditambahkan.')).toBeVisible();
  await expect(page.getByText('E2E Admin', { exact: true })).toBeVisible();
  await page.getByRole('button', { name: 'Hapus' }).click();
  await expect(page.getByText('Co-facilitator dihapus.')).toBeVisible();
  await page.selectOption('#cofacilitator-user', { label: 'E2E Admin' });
  await page.getByRole('button', { name: 'Tambahkan Co-facilitator' }).click();
  await expect(page.getByText('Co-facilitator ditambahkan.')).toBeVisible();

  const cofacContext = await login(browser, metadata.actors.noncreatorAdmin, 'E2E Admin');
  const cofacPage = await cofacContext.newPage();
  await cofacPage.goto('/tenant/ttx/sessions');
  await expect(cofacPage.getByText('E2E Ready Session')).toBeVisible();
  await cofacPage.goto(prepareUrl);
  await expect(cofacPage.getByRole('main').getByText('E2E Admin', { exact: true })).toBeVisible();
  await expect(cofacPage.getByLabel('Tambah Co-facilitator')).toHaveCount(0);
  await expect(cofacPage.getByRole('button', { name: 'Hapus' })).toHaveCount(0);
  await expect(cofacPage.getByRole('button', { name: 'Batalkan Session' })).toHaveCount(0);
  expect(await post(cofacPage, `/tenant/ttx/sessions/${metadata.readySessionId}/cancel`, { cancellation_reason: 'forged' })).toBe(403);
  watch(cofacPage);
  expect(await post(cofacPage, `/tenant/ttx/sessions/${metadata.readySessionId}/start`)).toBe(200);

  await page.reload();
  await expect(page.getByLabel('Tambah Co-facilitator')).toHaveCount(0);
  await expect(page.getByText('E2E Admin', { exact: true })).toBeVisible();

  for (const terminalSessionId of [metadata.completedSessionId, metadata.cancelledHistorySessionId]) {
    await cofacPage.goto(`/tenant/ttx/sessions/${terminalSessionId}/prepare`);
    const roster = cofacPage.locator('section[aria-labelledby="facilitators-heading"]');
    await expect(roster.getByText('E2E Admin', { exact: true })).toBeVisible();
    await expect(roster.getByText('Co-facilitator', { exact: true })).toBeVisible();
    await expect(roster.getByRole('button', { name: 'Hapus' })).toHaveCount(0);
  }

  for (const actor of [
    [metadata.actors.unmappedAdmin, 'E2E Unmapped Admin'],
    [metadata.actors.foreignAdmin, 'E2E Foreign Admin'],
    [metadata.actors.platformAdmin, 'Super Admin'],
  ]) {
    const deniedContext = await login(browser, actor[0], actor[1]);
    const response = await deniedContext.request.get(prepareUrl);
    expect([403, 404]).toContain(response.status());
    if (actor[0] === metadata.actors.unmappedAdmin) {
      const removedHistoryResponse = await deniedContext.request.get(`/tenant/ttx/sessions/${metadata.removedHistorySessionId}/prepare`);
      expect([403, 404]).toContain(removedHistoryResponse.status());
    }
    await deniedContext.close();
  }

  const participantContext = await login(browser, metadata.actors.participant, 'E2E Participant');
  const participantPage = await participantContext.newPage();
  watch(participantPage);
  await participantPage.goto(`/ttx/sessions/${metadata.completedSessionId}/participant-result`);
  await expect(participantPage.getByText('E2E Admin', { exact: true })).toHaveCount(0);
  await expect(participantPage.getByRole('heading', { name: 'Fasilitator Session' })).toHaveCount(0);
  await participantContext.close();
  await cofacContext.close();
  expect(runtimeErrors).toEqual([]);
});
