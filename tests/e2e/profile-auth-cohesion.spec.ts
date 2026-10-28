import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Browser, type Page } from '@playwright/test';

const viewports = [
  { name: 'mobile', width: 390, height: 844 },
  { name: 'tablet', width: 768, height: 1024 },
  { name: 'desktop', width: 1440, height: 1000 },
];
const emptyStorageState = { cookies: [], origins: [] };

async function expectNoSeriousAxe(page: Page) {
  const results = await new AxeBuilder({ page }).analyze();
  expect(results.violations.filter(({ impact }) => impact === 'serious' || impact === 'critical')).toEqual([]);
}

async function expectNoHorizontalOverflow(page: Page) {
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1)).toBeTruthy();
}

async function loginAs(page: Page, email: string) {
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.getByLabel('Password', { exact: true }).fill('password');
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL(/dashboard/);
}

test('auxiliary auth surfaces stay cohesive at every target viewport and theme', async ({ browser, baseURL }) => {
  for (const viewport of viewports) {
    for (const theme of ['light', 'dark']) {
      const context = await browser.newContext({ viewport: { width: viewport.width, height: viewport.height }, storageState: emptyStorageState });
      await context.addInitScript(value => localStorage.setItem('theme', value), theme);
      const page = await context.newPage();
      await page.goto(`${baseURL}/forgot-password`);
      await expect(page.getByRole('heading', { name: 'Lupa kata sandi?' })).toBeVisible();
      await expect(page.getByText('SecurAware', { exact: true }).first()).toBeVisible();
      await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
      await expectNoHorizontalOverflow(page);
      await expectNoSeriousAxe(page);

      await page.goto(`${baseURL}/reset-password/browser-token?email=browser%40example.test`);
      await expect(page.getByRole('heading', { name: 'Buat kata sandi baru' })).toBeVisible();
      await expect(page.getByLabel('Email akun')).toHaveValue('browser@example.test');
      await expectNoHorizontalOverflow(page);
      await expectNoSeriousAxe(page);
      await context.close();
    }
  }
});

test('login exposes no unsupported social provider', async ({ browser, baseURL }) => {
  const context = await browser.newContext({ storageState: emptyStorageState });
  const page = await context.newPage();
  await page.goto(`${baseURL}/login`);
  await expect(page.getByText(/continue with/i)).toHaveCount(0);
  await expect(page.getByAltText(/google/i)).toHaveCount(0);
  await context.close();
});

test('forgot password submits through the existing recovery endpoint', async ({ browser, baseURL }, testInfo) => {
  const context = await browser.newContext({ storageState: emptyStorageState });
  const page = await context.newPage();
  const email = testInfo.project.name === 'mobile' ? 'admin@acme.local' : 'superadmin@platform.local';
  await page.goto(`${baseURL}/forgot-password`);
  await page.getByLabel('Email akun').fill(email);
  const recoveryRequest = page.waitForResponse(response =>
    response.request().method() === 'POST'
      && new URL(response.url()).pathname === '/forgot-password',
  );
  await page.getByRole('button', { name: 'Kirim tautan reset' }).click();
  const response = await recoveryRequest;
  expect(response.status()).toBe(302);
  expect(response.headers().location).toContain('/forgot-password');
  await expect(page.getByRole('status')).toBeVisible();
  await expect(page).toHaveURL(/forgot-password/);
  await context.close();
});

test('profile uses the role-aware shell for platform, tenant, and learner actors', async ({ browser, baseURL }) => {
  test.setTimeout(60_000);
  const actors = [
    { email: 'superadmin@platform.local', role: 'Platform Admin', nav: 'Tenants' },
    { email: 'admin@acme.local', role: 'Tenant Admin', nav: 'Pengguna' },
    { email: 'budi@acme.local', role: 'Learner', nav: 'Pembelajaran Saya' },
  ];

  for (const actor of actors) {
    const context = await browser.newContext({ baseURL, viewport: { width: 1440, height: 1000 }, storageState: emptyStorageState });
    const page = await context.newPage();
    await loginAs(page, actor.email);
    await page.goto('/profile');
    await expect(page.getByRole('heading', { name: 'Profil', exact: true })).toBeVisible();
    await expect(page.getByRole('main').getByText(actor.role, { exact: true })).toBeVisible();
    if (actor.role === 'Learner') await page.getByRole('button', { name: 'Buka menu navigasi' }).click();
    await expect(page.getByRole('link', { name: actor.nav, exact: true })).toBeVisible();
    if (actor.role === 'Learner') await page.getByRole('button', { name: 'Tutup menu navigasi' }).click();
    await expect(page.getByRole('button', { name: 'Simpan perubahan' })).toBeVisible();
    await expectNoHorizontalOverflow(page);
    await expectNoSeriousAxe(page);
    await context.close();
  }
});

test('profile stays responsive and accessible in light and dark themes', async ({ page }) => {
  test.setTimeout(60_000);
  for (const viewport of viewports) {
    for (const theme of ['light', 'dark']) {
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      await page.goto('/profile');
      await page.evaluate(value => {
        localStorage.setItem('theme', value);
        document.documentElement.dataset.theme = value;
      }, theme);
      await page.reload();
      await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
      await expect(page.getByRole('heading', { name: 'Profil', exact: true })).toBeVisible();
      await expect(page.getByRole('button', { name: 'Simpan perubahan' })).toBeVisible();
      await expectNoHorizontalOverflow(page);
      await expectNoSeriousAxe(page);
    }
  }
});

test('profile invalid password and delete confirmation remain safe and keyboard reachable', async ({ page }) => {
  await page.goto('/profile');
  await page.getByLabel('Kata sandi saat ini').fill('salah-total');
  await page.getByLabel('Kata sandi baru', { exact: true }).fill('Browser-Secure-Password-123');
  await page.getByLabel('Konfirmasi kata sandi baru').fill('Browser-Secure-Password-123');
  await page.getByRole('button', { name: 'Perbarui kata sandi' }).click();
  await expect(page.locator('#current-password-error')).not.toBeEmpty();

  const deleteTrigger = page.getByRole('button', { name: 'Hapus akun', exact: true });
  await deleteTrigger.focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('dialog')).toBeVisible();
  await expect(page.getByLabel('Kata sandi', { exact: true })).toBeFocused();
  await page.getByRole('button', { name: 'Batal' }).click();
  await expect(deleteTrigger).toBeFocused();
});

test('profile update and valid password update keep their existing endpoints', async ({ page }) => {
  await page.goto('/profile');
  const name = await page.getByLabel('Nama lengkap').inputValue();
  await page.getByLabel('Nama lengkap').fill(name);
  await page.getByRole('button', { name: 'Simpan perubahan' }).click();
  await expect(page.getByText('Perubahan tersimpan.')).toBeVisible();

  const temporaryPassword = 'Browser-Secure-Password-123';
  await page.getByLabel('Kata sandi saat ini').fill('password');
  await page.getByLabel('Kata sandi baru', { exact: true }).fill(temporaryPassword);
  await page.getByLabel('Konfirmasi kata sandi baru').fill(temporaryPassword);
  const firstPasswordUpdate = page.waitForResponse(response =>
    ['PUT', 'PATCH'].includes(response.request().method()) && new URL(response.url()).pathname === '/password',
  );
  await page.getByRole('button', { name: 'Perbarui kata sandi' }).click();
  expect([302, 303]).toContain((await firstPasswordUpdate).status());
  await expect(page.getByText('Kata sandi diperbarui.')).toBeVisible();

  await page.getByLabel('Kata sandi saat ini').fill(temporaryPassword);
  await page.getByLabel('Kata sandi baru', { exact: true }).fill('password');
  await page.getByLabel('Konfirmasi kata sandi baru').fill('password');
  const restorePassword = page.waitForResponse(response =>
    ['PUT', 'PATCH'].includes(response.request().method()) && new URL(response.url()).pathname === '/password',
  );
  await page.getByRole('button', { name: 'Perbarui kata sandi' }).click();
  expect([302, 303]).toContain((await restorePassword).status());
  await expect(page.getByText('Kata sandi diperbarui.')).toBeVisible();
});

test('password confirmation rejects invalid credentials and accepts the valid password', async ({ page }) => {
  await page.goto('/confirm-password');
  await expect(page.getByRole('heading', { name: 'Konfirmasi identitas Anda' })).toBeVisible();
  await page.getByLabel('Kata sandi', { exact: true }).fill('salah-total');
  await page.getByRole('button', { name: 'Konfirmasi dan lanjutkan' }).click();
  await expect(page.locator('#confirm-password-error')).not.toBeEmpty();
  await page.getByLabel('Kata sandi', { exact: true }).fill('password');
  const validConfirmation = page.waitForResponse(response =>
    response.request().method() === 'POST' && new URL(response.url()).pathname === '/confirm-password',
  );
  await page.getByRole('button', { name: 'Konfirmasi dan lanjutkan' }).click();
  expect((await validConfirmation).status()).toBe(302);
  await expect(page).not.toHaveURL(/confirm-password/);
});
