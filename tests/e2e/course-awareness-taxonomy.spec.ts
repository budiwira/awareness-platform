import { expect, test, type Browser, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync } from 'node:fs';

const fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/course.json', 'utf8'));

function collectBrowserErrors(page: Page) {
  const errors: string[] = [];
  page.on('console', message => { if (message.type() === 'error') errors.push(`console: ${message.text()}`); });
  page.on('pageerror', error => errors.push(`pageerror: ${error.message}`));
  page.on('response', response => { if (response.status() >= 500) errors.push(`${response.status()} ${response.url()}`); });
  page.on('requestfailed', request => {
    if (request.failure()?.errorText !== 'net::ERR_ABORTED') errors.push(`failed: ${request.url()}`);
  });

  return errors;
}

async function expectNoOverflow(page: Page) {
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
}

async function expectNoSeriousAxe(page: Page) {
  await page.waitForTimeout(250);
  const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(result.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
}

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(fixture.password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function expectManagementDenied(browser: Browser, email: string) {
  const context = await browser.newContext();
  const page = await context.newPage();
  await login(page, email);
  expect((await page.request.get('/platform/course-taxonomy')).status()).toBe(403);
  expect([403, 404]).toContain((await page.request.get(`/platform/courses/${fixture.awarenessCourseId}/awareness`)).status());
  await context.close();
}

async function createCatalogEntry(page: Page, tab: 'Topics' | 'Audiences', code: string, name: string, description: string) {
  await page.getByRole('button', { name: new RegExp(`^${tab}`) }).click();
  const noun = tab === 'Topics' ? 'Awareness Topic' : 'Audience';
  const trigger = page.getByRole('button', { name: `Tambah ${noun}`, exact: true }).first();
  await trigger.focus();
  await expect(trigger).toBeFocused();
  await trigger.press('Enter');
  const dialog = page.getByRole('dialog', { name: `Tambah ${noun}` });
  await expect(dialog).toBeVisible();
  await expect(dialog.getByLabel('Kode')).toBeFocused();
  await dialog.getByLabel('Kode').fill(code);
  await dialog.getByLabel('Nama').fill(name);
  await dialog.getByLabel('Deskripsi').fill(description);
  await dialog.getByRole('button', { name: 'Simpan', exact: true }).click();
  await expect(dialog).not.toBeVisible();
  await expect(page.getByText(name, { exact: true }).first()).toBeVisible();
}

test('Awareness Topics and Audience complete the versioned authoring lifecycle', async ({ page }) => {
  test.setTimeout(300_000);
  page.setDefaultTimeout(10_000);
  const browserErrors = collectBrowserErrors(page);

  await page.goto('/platform/course-taxonomy');
  await expect(page.getByRole('heading', { name: 'Course Taxonomy', exact: true })).toBeVisible();

  for (const theme of ['light', 'dark']) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) {
      await page.getByRole('button', { name: 'Ganti tema' }).click();
    }
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await expectNoOverflow(page);
    }
    await expectNoSeriousAxe(page);
  }

  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.setViewportSize({ width: 1440, height: 900 });
  await createCatalogEntry(page, 'Topics', 'phishing-e2e', 'Phishing E2E', 'Mengenali manipulasi melalui pesan palsu.');
  await createCatalogEntry(page, 'Topics', 'incident-reporting-e2e', 'Incident Reporting E2E', 'Melaporkan indikasi insiden melalui kanal resmi.');
  await createCatalogEntry(page, 'Audiences', 'general-workforce-e2e', 'General Workforce E2E', 'Relevan untuk seluruh karyawan.');

  await page.goto(`/platform/courses/${fixture.awarenessCourseId}/readiness`);
  await expect(page.getByText('Tambahkan minimal satu Awareness Topic sebelum Course dipublikasikan.')).toBeVisible();
  await expect(page.getByText('Tambahkan minimal satu Audience sebelum Course dipublikasikan.')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Publish Course' })).toBeDisabled();

  await page.getByRole('tab', { name: 'Audience & Topics' }).click();
  await expect(page).toHaveURL(new RegExp(`/platform/courses/${fixture.awarenessCourseId}/awareness$`));
  const topic = page.locator('label').filter({ hasText: 'Phishing E2E' });
  const audience = page.locator('label').filter({ hasText: 'General Workforce E2E' });
  await topic.click();
  await audience.click();
  await page.getByRole('button', { name: 'Simpan Audience & Topics' }).click();
  await expect(page.getByText('Audience dan Awareness Topics berhasil diperbarui.')).toBeVisible();
  await expectNoSeriousAxe(page);

  await page.getByRole('tab', { name: 'Readiness' }).click();
  await expect(page.getByText('Tidak ada blocker. Draft memenuhi syarat publikasi.')).toBeVisible();
  await page.getByRole('button', { name: 'Publish Course' }).click();
  const publish = page.getByRole('dialog', { name: 'Konfirmasi publikasi' });
  await publish.getByRole('button', { name: 'Publish Course' }).click();
  await expect(page.getByText('Published v1').first()).toBeVisible();

  await page.getByRole('tab', { name: 'Audience & Topics' }).click();
  await expect(page.getByText('Metadata Published v1')).toBeVisible();
  await expect(page.getByText('Phishing E2E', { exact: true })).toBeVisible();
  await expect(page.getByText('General Workforce E2E', { exact: true })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Simpan Audience & Topics' })).toHaveCount(0);

  await page.getByRole('tab', { name: 'Readiness' }).click();
  await page.getByRole('button', { name: 'Create Draft to Edit' }).click();
  await expect(page.getByText('Draft v2').first()).toBeVisible();
  await page.getByRole('tab', { name: 'Audience & Topics' }).click();
  await expect(topic.locator('input')).toBeChecked();
  await expect(audience.locator('input')).toBeChecked();
  await topic.click();
  await page.locator('label').filter({ hasText: 'Incident Reporting E2E' }).click();
  await page.getByRole('button', { name: 'Simpan Audience & Topics' }).click();

  const publishedReference = page.getByTestId('published-awareness-reference');
  await expect(publishedReference.getByText('Phishing E2E', { exact: true })).toBeVisible();
  await expect(publishedReference.getByText('Incident Reporting E2E', { exact: true })).toHaveCount(0);
  await expect(page.locator('label').filter({ hasText: 'Incident Reporting E2E' }).locator('input')).toBeChecked();
  await expectNoOverflow(page);
  await expectNoSeriousAxe(page);

  expect(browserErrors).toEqual([]);
});

test('Tenant Admin and Learner cannot access awareness taxonomy management', async ({ browser }) => {
  test.setTimeout(90_000);
  await expectManagementDenied(browser, fixture.adminEmail);
  await expectManagementDenied(browser, fixture.learnerEmail);
});
