import { expect, test, type Locator, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

const password = 'password';

async function login(page: Page) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill('admin@e2e.local');
  await page.locator('input[type="password"]').fill(password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function openPlaybooksThroughNavigation(page: Page) {
  await page.getByRole('link', { name: 'Tabletop', exact: true }).click();
  await page.waitForURL('**/tenant/ttx/sessions');
  const navigation = page.getByRole('navigation', { name: 'Navigasi Tabletop' });
  const playbookLink = navigation.getByRole('link', { name: 'Playbook', exact: true });
  await playbookLink.focus();
  await expect(playbookLink).toBeFocused();
  await playbookLink.press('Enter');
  await page.waitForURL('**/tenant/ttx');
}

async function auditSurface(page: Page, target: Locator = page.locator('main'), overlayOpen = false) {
  for (const theme of ['light', 'dark']) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) {
      const themeButton = page.getByRole('button', { name: 'Ganti tema' });
      if (overlayOpen) {
        await themeButton.evaluate((button: HTMLButtonElement) => button.click());
      } else {
        await themeButton.click();
      }
    }
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    await page.waitForTimeout(300);

    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

      const undersized = await target.locator('a, button:not([disabled]), input:not([type="hidden"]), select, textarea').evaluateAll((elements) => elements
        .filter((element) => {
          const rect = element.getBoundingClientRect();
          const style = window.getComputedStyle(element);
          return rect.width > 0 && rect.height > 0 && style.visibility !== 'hidden' && style.display !== 'none';
        })
        .map((element) => {
          const rect = element.getBoundingClientRect();
          return { label: element.textContent?.trim() || element.getAttribute('aria-label'), width: rect.width, height: rect.height };
        })
        .filter((item) => Math.round(item.width) < 44 || Math.round(item.height) < 44));
      expect(undersized).toEqual([]);

      const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
      expect(axe.violations.filter((violation) => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
    }
  }
}

test.describe.serial('tenant Playbook lifecycle', () => {
  test('discovers, creates once, edits, deactivates, preserves a Session, and reactivates', async ({ page, isMobile }) => {
    test.skip(isMobile, 'The lifecycle test controls its own 390/768/1440 viewport matrix.');
    test.setTimeout(600_000);
    const failures: string[] = [];
    page.on('pageerror', (error) => failures.push(`pageerror: ${error.message}`));
    page.on('console', (message) => { if (message.type() === 'error') failures.push(`console: ${message.text()}`); });
    page.on('response', (response) => { if (response.status() >= 500) failures.push(`${response.status()} ${response.url()}`); });

    const initialTitle = 'E2E Lifecycle Playbook';
    const updatedTitle = 'E2E Lifecycle Playbook Updated';
    const sessionTitle = 'E2E Lifecycle Existing Session';

    await page.setViewportSize({ width: 1440, height: 900 });
    await login(page);
    await openPlaybooksThroughNavigation(page);

    const createToggle = page.getByRole('button', { name: 'Buat Playbook', exact: true }).first();
    await createToggle.focus();
    await createToggle.press('Enter');
    await expect(page.locator('#create-playbook-form')).toBeVisible();
    await auditSurface(page);

    await page.locator('#create-playbook-form').evaluate((form: HTMLFormElement) => { form.noValidate = true; });
    await page.getByRole('button', { name: 'Simpan Playbook' }).click();
    await expect(page.locator('#playbook-title')).toHaveAttribute('aria-invalid', 'true');
    await expect(page.locator('#playbook-title-error')).toBeVisible();

    await page.getByLabel('Judul Playbook').fill(initialTitle);
    await page.getByLabel('Deskripsi singkat').fill('Panduan lifecycle Playbook untuk pengujian browser.');
    await page.getByLabel('Prosedur').fill('Validasi insiden\nContainment\nKoordinasi pemulihan');
    await page.getByRole('button', { name: 'Simpan Playbook' }).evaluate((button: HTMLButtonElement) => {
      button.click();
      button.click();
    });
    await expect(page.getByRole('heading', { name: initialTitle, exact: true })).toHaveCount(1);

    await page.getByRole('heading', { name: initialTitle, exact: true }).click();
    await page.waitForURL(/\/tenant\/ttx\/playbooks\/\d+$/);
    await expect(page.getByText('Tersedia untuk Session baru.')).toBeVisible();
    await auditSurface(page);

    await page.getByRole('button', { name: 'Edit', exact: true }).click();
    await expect(page.getByLabel('Judul Playbook')).toHaveValue(initialTitle);
    await auditSurface(page);
    await page.getByRole('button', { name: 'Batal', exact: true }).focus();
    await page.getByRole('button', { name: 'Batal', exact: true }).press('Enter');
    await expect(page.getByRole('button', { name: 'Edit', exact: true })).toBeVisible();

    await page.getByRole('button', { name: 'Edit', exact: true }).click();
    await page.getByLabel('Judul Playbook').fill(updatedTitle);
    await page.getByLabel('Prosedur').fill('Validasi versi B\nContainment versi B\nPemulihan versi B');
    await page.getByRole('button', { name: 'Simpan perubahan' }).evaluate((button: HTMLButtonElement) => {
      button.click();
      button.click();
    });
    await expect(page.getByRole('heading', { name: updatedTitle, exact: true })).toBeVisible();

    await page.getByRole('link', { name: 'Tabletop', exact: true }).click();
    await page.waitForURL('**/tenant/ttx/sessions');
    await page.getByRole('button', { name: 'Buat Session', exact: true }).first().click();
    await page.getByRole('combobox', { name: 'Exercise' }).selectOption({ label: 'E2E Phishing Response' });
    await page.getByRole('combobox', { name: 'Playbook' }).selectOption({ label: updatedTitle });
    await page.getByLabel('Judul Session').fill(sessionTitle);
    await page.getByRole('button', { name: 'Buat & Siapkan' }).click();
    await page.waitForURL(/\/tenant\/ttx\/sessions\/\d+\/prepare$/);
    const existingSessionUrl = page.url();
    await expect(page.getByText(sessionTitle, { exact: true }).first()).toBeVisible();

    await page.getByRole('link', { name: 'Tabletop', exact: true }).click();
    await page.getByRole('navigation', { name: 'Navigasi Tabletop' }).getByRole('link', { name: 'Playbook', exact: true }).click();
    await page.getByRole('heading', { name: updatedTitle, exact: true }).click();
    const deactivateButton = page.getByRole('button', { name: 'Nonaktifkan', exact: true });
    await deactivateButton.click();
    await expect(page.getByRole('dialog', { name: 'Nonaktifkan Playbook?' })).toBeVisible();
    await auditSurface(page, page.getByRole('dialog'), true);
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(deactivateButton).toBeFocused();

    await deactivateButton.click();
    await page.getByRole('dialog').getByRole('button', { name: 'Nonaktifkan', exact: true }).focus();
    await page.getByRole('dialog').getByRole('button', { name: 'Nonaktifkan', exact: true }).press('Enter');
    await expect(page.getByText('Tidak tersedia untuk Session baru. Session yang sudah ada tetap menggunakan snapshotnya.')).toBeVisible();
    await auditSurface(page);

    await page.getByRole('navigation', { name: 'Navigasi Tabletop' }).getByRole('link', { name: 'Sessions', exact: true }).click();
    await page.getByRole('button', { name: 'Buat Session', exact: true }).first().click();
    await expect(page.getByRole('combobox', { name: 'Playbook' }).locator('option', { hasText: updatedTitle })).toHaveCount(0);
    const existingSession = page.getByRole('listitem').filter({ hasText: sessionTitle });
    await expect(existingSession).toBeVisible();
    await existingSession.getByRole('link').click();
    await expect(page).toHaveURL(existingSessionUrl);
    await expect(page.getByText(sessionTitle, { exact: true }).first()).toBeVisible();

    await page.getByRole('link', { name: 'Tabletop', exact: true }).click();
    await page.getByRole('navigation', { name: 'Navigasi Tabletop' }).getByRole('link', { name: 'Playbook', exact: true }).click();
    await page.getByRole('heading', { name: updatedTitle, exact: true }).click();
    const reactivateButton = page.getByRole('button', { name: 'Aktifkan kembali', exact: true });
    await reactivateButton.focus();
    await reactivateButton.press('Enter');
    await expect(page.getByText('Tersedia untuk Session baru.')).toBeVisible();

    await page.getByRole('navigation', { name: 'Navigasi Tabletop' }).getByRole('link', { name: 'Sessions', exact: true }).click();
    await page.getByRole('button', { name: 'Buat Session', exact: true }).first().click();
    await expect(page.getByRole('combobox', { name: 'Playbook' }).locator('option', { hasText: updatedTitle })).toHaveCount(1);
    expect(failures).toEqual([]);
  });
});
