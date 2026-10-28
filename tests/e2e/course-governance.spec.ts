import { expect, test, type Browser, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync } from 'node:fs';

const fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/course.json', 'utf8'));
const isoDate = (date: Date) => date.toISOString().slice(0, 10);
const reviewedDate = new Date(); reviewedDate.setUTCDate(reviewedDate.getUTCDate() - 1);
const dueDate = new Date(); dueDate.setUTCFullYear(dueDate.getUTCFullYear() + 1);

function collectBrowserErrors(page: Page) {
  const errors: string[] = [];
  page.on('console', message => { if (message.type() === 'error') errors.push(`console: ${message.text()}`); });
  page.on('pageerror', error => errors.push(`pageerror: ${error.message}`));
  page.on('response', response => { if (response.status() >= 500) errors.push(`${response.status()} ${response.url()}`); });
  page.on('requestfailed', request => { if (request.failure()?.errorText !== 'net::ERR_ABORTED') errors.push(`failed: ${request.url()}`); });
  return errors;
}

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(fixture.password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function expectNoOverflow(page: Page) {
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
}

async function expectNoSeriousAxe(page: Page) {
  await page.waitForTimeout(250);
  const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(result.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
}

test('Platform Admin governs publication and the next Draft requires fresh review dates', async ({ page }) => {
  test.setTimeout(240_000);
  const browserErrors = collectBrowserErrors(page);
  await page.goto(`/platform/courses/${fixture.governanceCourseId}/governance`);
  await expect(page.getByRole('heading', { name: 'Governance', exact: true })).toBeVisible();

  for (const theme of ['light', 'dark']) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) await page.getByRole('button', { name: 'Ganti tema' }).click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await expectNoOverflow(page);
    }
    await expectNoSeriousAxe(page);
  }

  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.setViewportSize({ width: 390, height: 900 });
  const ownerSearch = page.getByLabel('Cari Content Owner');
  await ownerSearch.focus();
  await expect(ownerSearch).toBeFocused();
  await ownerSearch.fill(fixture.platformEmail);
  const ownerOption = page.locator('label').filter({ hasText: fixture.platformEmail });
  await ownerOption.click();

  await page.getByLabel('Last Reviewed').fill(isoDate(reviewedDate));
  await page.getByLabel('Review Due').fill(isoDate(dueDate));
  await page.getByRole('button', { name: 'Add Reference' }).click();
  await page.getByLabel('Label').first().fill('NIST SP 800-50 Rev.1');
  await page.getByLabel('URL (opsional)').first().fill('https://csrc.nist.gov/publications/detail/sp/800-50/rev-1/final');
  await page.getByRole('button', { name: 'Add Reference' }).click();
  await page.getByLabel('Label').nth(1).fill('Internal Information Security Policy');
  await page.getByRole('button', { name: 'Save Changes' }).click();
  await expect(page.getByText('Governance Course berhasil diperbarui.')).toBeVisible();

  await page.getByRole('tab', { name: 'Readiness' }).click();
  await expect(page.getByText('Tidak ada blocker. Draft memenuhi syarat publikasi.')).toBeVisible();
  await page.getByRole('button', { name: 'Publish Course' }).click();
  await page.getByRole('dialog', { name: 'Konfirmasi publikasi' }).getByRole('button', { name: 'Publish Course' }).click();
  await expect(page.getByText('Published v1').first()).toBeVisible();

  await page.getByRole('tab', { name: 'Governance' }).click();
  await expect(page.getByRole('heading', { name: 'Published governance snapshot' })).toBeVisible();
  await expect(page.getByText('NIST SP 800-50 Rev.1')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Save Changes' })).toHaveCount(0);

  await page.getByRole('tab', { name: 'Readiness' }).click();
  await page.getByRole('button', { name: 'Create Draft to Edit' }).click();
  await page.getByRole('tab', { name: 'Governance' }).click();
  await expect(page.getByLabel('Last Reviewed')).toHaveValue('');
  await expect(page.getByLabel('Review Due')).toHaveValue('');
  await expect(page.getByLabel('Label').first()).toHaveValue('NIST SP 800-50 Rev.1');
  await expect(page.locator('label').filter({ hasText: fixture.platformEmail }).locator('input')).toBeChecked();
  await expect(page.getByRole('heading', { name: 'Published v1' })).toBeVisible();

  await page.goto(`/platform/courses/${fixture.historicalGovernanceCourseId}/governance`);
  await expect(page.getByText('Governance metadata was not recorded for this historical version.')).toBeVisible();
  await expectNoOverflow(page);
  await expectNoSeriousAxe(page);
  expect(browserErrors).toEqual([]);
});

test('Tenant Admin and Learner cannot access Course governance', async ({ browser }: { browser: Browser }) => {
  for (const email of [fixture.adminEmail, fixture.learnerEmail]) {
    const context = await browser.newContext();
    const page = await context.newPage();
    await login(page, email);
    expect([403, 404]).toContain((await page.request.get(`/platform/courses/${fixture.governanceCourseId}/governance`)).status());
    await context.close();
  }
});
