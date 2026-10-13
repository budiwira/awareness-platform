import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

const password = 'password';

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function verifyResponsiveThemes(page: Page) {
  const closeToasts = page.getByRole('button', { name: 'Tutup notifikasi' });
  for (let index = (await closeToasts.count()) - 1; index >= 0; index -= 1) {
    await closeToasts.nth(index).click();
  }
  await expect(page.locator('.toast')).toHaveCount(0);
  for (const theme of ['light', 'dark']) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) {
      await page.getByRole('button', { name: 'Ganti tema' }).click();
    }
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    await page.waitForTimeout(300);
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
      if (await page.locator('.scenario-authoring').count()) {
        const undersizedTargets = await page.locator('.scenario-authoring a, .scenario-authoring button:not([disabled])').evaluateAll(elements => elements
          .filter(element => {
            const style = window.getComputedStyle(element);
            const rect = element.getBoundingClientRect();
            return style.visibility !== 'hidden' && style.display !== 'none' && rect.width > 0 && rect.height > 0;
          })
          .map(element => {
            const rect = element.getBoundingClientRect();
            return { label: element.textContent?.trim() ?? element.getAttribute('aria-label'), width: rect.width, height: rect.height };
          })
          .filter(target => target.width < 44 || target.height < 44));
        expect(undersizedTargets).toEqual([]);
      }
      const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
      expect(result.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
    }
  }
}

test('immutable scenario revision authoring pins tenant history and archive semantics', async ({ page, isMobile }) => {
  test.skip(isMobile, 'Matriks viewport dikendalikan eksplisit dalam journey ini.');
  test.setTimeout(300_000);
  const failures: string[] = [];
  page.on('pageerror', error => failures.push(`pageerror: ${error.message}`));
  page.on('console', message => { if (message.type() === 'error') failures.push(`console: ${message.text()}`); });
  page.on('response', response => { if (response.status() >= 500) failures.push(`${response.status()} ${response.url()}`); });
  page.on('requestfailed', request => { if (request.failure()?.errorText !== 'net::ERR_ABORTED') failures.push(`failed: ${request.url()}`); });

  const revisionOneTitle = 'E2E Immutable Credential Response';
  const revisionTwoTitle = 'E2E Immutable Credential Response Revised';

  await page.goto('/platform/ttx/scenarios/create');
  await page.getByLabel('Judul skenario').fill(revisionOneTitle);
  await page.getByLabel('Narasi skenario').fill('Akun penting menunjukkan akses yang tidak biasa.');
  await page.getByLabel('Tujuan latihan').fill('Latih validasi dan eskalasi insiden.');
  await page.getByLabel('Ruang lingkup').fill('Respons akun');
  await page.locator('label').filter({ hasText: 'EX-1' }).locator('input[type="checkbox"]').check();
  await page.getByRole('button', { name: 'Buat Draft Revision 1' }).click();
  await page.waitForURL(/\/platform\/ttx\/scenarios\/\d+\/edit/);
  await expect(page.getByText('Draft Revision 1', { exact: true }).first()).toBeVisible();
  await expect(page.getByText('Status skenario', { exact: true })).toBeVisible();
  await expect(page.getByText('Status revision', { exact: true })).toBeVisible();
  const authoringNav = page.getByRole('navigation', { name: 'Tahap authoring skenario' });
  await expect(authoringNav.getByRole('link', { name: /Overview/ })).toHaveAttribute('aria-current', 'step');
  await authoringNav.getByRole('link', { name: /Injects/ }).focus();
  await expect(authoringNav.getByRole('link', { name: /Injects/ })).toBeFocused();
  await authoringNav.getByRole('link', { name: /Overview/ }).click();
  await expect(page.getByText('Belum siap diterbitkan')).toBeVisible();
  await expect(page.getByText('Belum ada inject aktif')).toBeVisible();

  await page.getByLabel('Judul inject').fill('Login administratif dari lokasi asing');
  await page.getByLabel('Isi inject').fill('Tim menerima peringatan autentikasi berisiko tinggi.');
  await page.locator('form').filter({ has: page.getByLabel('Judul inject') }).locator('label').filter({ hasText: 'EX-1' }).locator('input').check();
  await page.getByRole('button', { name: 'Tambah inject' }).click();
  await expect(page.getByText('Draft Revision 1 siap diterbitkan.')).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Terbitkan revision final' })).toBeVisible();
  await expect(page.getByText('Setelah diterbitkan, konten revision ini tidak dapat diubah.')).toBeVisible();
  await page.getByRole('button', { name: 'Terbitkan Revision 1' }).click();
  await expect(page.getByText('Published Revision 1', { exact: true }).first()).toBeVisible();
  await expect(page.getByLabel('Judul skenario')).toBeDisabled();
  await expect(page.getByText('Revision 1 telah diterbitkan')).toBeVisible();
  const scenarioId = page.url().match(/scenarios\/(\d+)\/edit/)?.[1];
  expect(scenarioId).toBeTruthy();

  await login(page, 'admin@e2e.local');
  await page.goto('/tenant/ttx/scenarios');
  await expect(page.getByRole('heading', { name: revisionOneTitle })).toBeVisible();
  await expect(page.locator('select')).toHaveCount(0);
  await expect(page.getByText('Draft Revision')).toHaveCount(0);
  await page.locator('article').filter({ hasText: revisionOneTitle }).getByRole('button', { name: 'Gunakan skenario' }).click();
  await page.waitForURL(/\/tenant\/ttx\/exercises\/\d+/);
  const historicalExerciseUrl = page.url();
  await expect(page.getByText(revisionOneTitle, { exact: true }).first()).toBeVisible();

  await login(page, 'superadmin@platform.local');
  await page.goto(`/platform/ttx/scenarios/${scenarioId}/edit`);
  await page.getByRole('button', { name: 'Buat Draft' }).click();
  await expect(page.getByText('Draft Revision 2', { exact: true }).first()).toBeVisible();
  await page.getByLabel('Judul skenario').fill(revisionTwoTitle);
  await page.getByRole('button', { name: 'Simpan draft' }).click();
  await page.getByRole('button', { name: 'Edit', exact: true }).click();
  await page.getByLabel('Isi inject').fill('Revision dua meminta validasi sesi dan rotasi kredensial.');
  await page.getByRole('button', { name: 'Simpan inject' }).click();
  await page.getByRole('button', { name: 'Terbitkan Revision 2' }).click();
  await expect(page.getByText('Published Revision 2', { exact: true }).first()).toBeVisible();
  await expect(page.getByText('Revision 1', { exact: true })).toBeVisible();
  await expect(page.getByLabel('Judul skenario')).toBeDisabled();
  await verifyResponsiveThemes(page);

  await login(page, 'admin@e2e.local');
  await page.goto('/tenant/ttx/scenarios');
  await expect(page.getByRole('heading', { name: revisionTwoTitle })).toBeVisible();
  await verifyResponsiveThemes(page);
  await page.locator('article').filter({ hasText: revisionTwoTitle }).getByRole('button', { name: 'Gunakan skenario' }).click();
  await page.waitForURL(/\/tenant\/ttx\/exercises\/\d+/);
  const newExerciseUrl = page.url();
  expect(newExerciseUrl).not.toBe(historicalExerciseUrl);
  await expect(page.getByText(revisionTwoTitle, { exact: true }).first()).toBeVisible();
  await page.goto(historicalExerciseUrl);
  await expect(page.getByText(revisionOneTitle, { exact: true }).first()).toBeVisible();

  await login(page, 'superadmin@platform.local');
  await page.goto(`/platform/ttx/scenarios/${scenarioId}/edit`);
  await page.getByRole('button', { name: 'Arsipkan' }).click();
  await page.waitForURL('**/platform/ttx/scenarios');
  await expect(page.locator('article').filter({ hasText: revisionTwoTitle }).getByText('Arsip', { exact: true })).toBeVisible();
  await verifyResponsiveThemes(page);
  await page.goto(`/platform/ttx/scenarios/${scenarioId}/edit`);
  await expect(page.getByText('Riwayat skenario tersimpan')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Arsipkan' })).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Buat Draft' })).toHaveCount(0);
  await verifyResponsiveThemes(page);

  await login(page, 'admin@e2e.local');
  await page.goto('/tenant/ttx/scenarios');
  await expect(page.getByRole('heading', { name: revisionTwoTitle })).toHaveCount(0);
  await page.goto(historicalExerciseUrl);
  await expect(page.getByText(revisionOneTitle, { exact: true }).first()).toBeVisible();
  await page.goto(newExerciseUrl);
  await expect(page.getByText(revisionTwoTitle, { exact: true }).first()).toBeVisible();

  expect(failures).toEqual([]);
});
