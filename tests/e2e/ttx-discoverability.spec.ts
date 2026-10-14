import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync } from 'fs';
import { dirname, resolve } from 'path';
import { fileURLToPath } from 'url';

const __dirname = dirname(fileURLToPath(import.meta.url));
const metadata = JSON.parse(readFileSync(resolve(__dirname, '.fixtures/ttx.json'), 'utf-8'));
const password = 'password';

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function openTenantTabletop(page: Page) {
  await page.getByRole('link', { name: 'Tabletop', exact: true }).click();
  await page.waitForURL('**/tenant/ttx/sessions');
  await expect(page.getByRole('navigation', { name: 'Navigasi Tabletop' })).toBeVisible();
}

async function auditPrerequisiteSurface(page: Page) {
  for (const theme of ['light', 'dark']) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) {
      await page.getByRole('button', { name: 'Ganti tema' }).click();
    }
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    await page.waitForTimeout(300);

    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

      const undersizedTargets = await page.locator('.tabletop-nav a, #create-session-form a, #create-session-form button:not([disabled])').evaluateAll(elements => elements
        .filter(element => {
          const style = window.getComputedStyle(element);
          const rect = element.getBoundingClientRect();
          return style.visibility !== 'hidden' && style.display !== 'none' && rect.width > 0 && rect.height > 0;
        })
        .map(element => {
          const rect = element.getBoundingClientRect();
          return { label: element.textContent?.trim(), width: rect.width, height: rect.height };
        })
        .filter(target => target.width < 44 || target.height < 44));
      expect(undersizedTargets).toEqual([]);

      const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
      expect(result.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
    }
  }
}

test.describe.serial('tenant Tabletop discovery and prerequisites', () => {
  test('tenant admin discovers catalog, instantiates ransomware Exercise, creates Playbook, and reaches a ready Session form', async ({ page, isMobile }) => {
    test.skip(isMobile, 'The explicit 390/768/1440 matrix is covered by the prerequisite-state test.');
    test.setTimeout(300_000);
    const failures: string[] = [];
    page.on('pageerror', error => failures.push(`pageerror: ${error.message}`));
    page.on('console', message => { if (message.type() === 'error') failures.push(`console: ${message.text()}`); });
    page.on('response', response => { if (response.status() >= 500) failures.push(`${response.status()} ${response.url()}`); });

    const scenarioTitle = 'Ransomware pada Infrastruktur Internal Perusahaan';
    const playbookTitle = 'Playbook Respons Ransomware FIX-1';

    await page.goto('/platform/dashboard');
    const contentToggle = page.getByRole('button', { name: 'Content', exact: true });
    if (await contentToggle.getAttribute('aria-expanded') === 'false') await contentToggle.click();
    await page.getByRole('link', { name: 'Tabletop Scenarios', exact: true }).click();
    await page.getByRole('link', { name: 'Buat Skenario', exact: true }).click();
    await page.getByLabel('Judul skenario').fill(scenarioTitle);
    await page.getByLabel('Narasi skenario').fill('Ransomware mengganggu infrastruktur internal dan memerlukan koordinasi lintas fungsi.');
    await page.getByLabel('Tujuan latihan').fill('Menguji deteksi, containment, komunikasi, dan pemulihan.');
    await page.getByLabel('Ruang lingkup').fill('Infrastruktur internal perusahaan');
    await page.locator('label').filter({ hasText: 'EX-1' }).locator('input[type="checkbox"]').check();
    await page.getByRole('button', { name: 'Buat Draft Revision 1' }).click();
    await page.getByLabel('Judul inject').fill('Deteksi ransomware awal');
    await page.getByLabel('Isi inject').fill('SOC menerima alert enkripsi massal pada server internal.');
    await page.locator('form').filter({ has: page.getByLabel('Judul inject') }).locator('label').filter({ hasText: 'EX-1' }).locator('input').check();
    await page.getByRole('button', { name: 'Tambah inject' }).click();
    await page.getByRole('button', { name: 'Terbitkan Revision 1' }).click();
    await expect(page.getByText('Published Revision 1', { exact: true }).first()).toBeVisible();

    await login(page, 'admin@e2e.local');
    await openTenantTabletop(page);
    const tabletopNav = page.getByRole('navigation', { name: 'Navigasi Tabletop' });
    await tabletopNav.getByRole('link', { name: 'Katalog Skenario', exact: true }).focus();
    await expect(tabletopNav.getByRole('link', { name: 'Katalog Skenario', exact: true })).toBeFocused();
    await tabletopNav.getByRole('link', { name: 'Katalog Skenario', exact: true }).press('Enter');
    await page.waitForURL('**/tenant/ttx/scenarios');
    await expect(page.getByRole('heading', { name: scenarioTitle })).toBeVisible();
    await page.locator('article').filter({ hasText: scenarioTitle }).getByRole('button', { name: 'Gunakan skenario' }).click();
    await page.waitForURL(/\/tenant\/ttx\/exercises\/\d+/);
    await expect(page.getByText('Exercise organisasi berhasil dibuat dan kini tersedia untuk Session.')).toBeVisible();
    await expect(page.getByRole('link', { name: 'Pastikan Playbook' })).toBeVisible();

    await tabletopNav.getByRole('link', { name: 'Exercise', exact: true }).click();
    await expect(page.getByRole('heading', { name: scenarioTitle })).toBeVisible();
    await page.getByRole('navigation', { name: 'Navigasi Tabletop' }).getByRole('link', { name: 'Playbook', exact: true }).click();
    await page.getByRole('button', { name: 'Buat Playbook', exact: true }).first().click();
    await page.getByLabel('Judul Playbook').fill(playbookTitle);
    await page.getByLabel('Deskripsi singkat').fill('Panduan respons organisasi untuk ransomware.');
    await page.getByLabel('Prosedur').fill('Validasi insiden\nContainment\nKoordinasi pemulihan');
    await page.getByRole('button', { name: 'Simpan Playbook' }).click();
    await expect(page.getByRole('heading', { name: playbookTitle })).toBeVisible();

    await page.getByRole('navigation', { name: 'Navigasi Tabletop' }).getByRole('link', { name: 'Sessions', exact: true }).click();
    await page.getByRole('button', { name: 'Buat Session', exact: true }).first().click();
    await page.getByRole('combobox', { name: 'Exercise' }).selectOption({ label: scenarioTitle });
    await page.getByRole('combobox', { name: 'Playbook' }).selectOption({ label: playbookTitle });
    await page.getByLabel('Judul Session').fill('Session Ransomware FIX-1');
    await expect(page.getByRole('button', { name: 'Buat & Siapkan' })).toBeEnabled();
    expect(failures).toEqual([]);
  });

  test('all four prerequisite states provide responsive, accessible, route-based recovery', async ({ page, isMobile }) => {
    test.skip(isMobile, 'This test controls the viewport matrix explicitly.');
    test.setTimeout(300_000);
    const states = [
      { actor: metadata.prerequisiteActors['no-exercise'], missingExercise: true, missingPlaybook: false },
      { actor: metadata.prerequisiteActors['no-playbook'], missingExercise: false, missingPlaybook: true },
      { actor: metadata.prerequisiteActors.neither, missingExercise: true, missingPlaybook: true },
      { actor: metadata.prerequisiteActors.ready, missingExercise: false, missingPlaybook: false },
    ];

    for (const state of states) {
      await login(page, state.actor);
      await openTenantTabletop(page);
      await page.getByRole('button', { name: 'Buat Session', exact: true }).first().click();

      if (state.missingExercise) {
        await expect(page.getByText('Belum ada Exercise yang dapat digunakan.')).toBeVisible();
        await expect(page.getByRole('link', { name: 'Lihat Katalog Skenario' })).toHaveAttribute('href', /\/tenant\/ttx\/scenarios$/);
      } else {
        await expect(page.getByText('Belum ada Exercise yang dapat digunakan.')).toHaveCount(0);
      }

      if (state.missingPlaybook) {
        await expect(page.getByText('Belum ada Playbook aktif.')).toBeVisible();
        await expect(page.getByRole('link', { name: 'Buat Playbook' })).toHaveAttribute('href', /\/tenant\/ttx$/);
      } else {
        await expect(page.getByText('Belum ada Playbook aktif.')).toHaveCount(0);
      }

      if (state.missingExercise || state.missingPlaybook) {
        await expect(page.getByRole('button', { name: 'Buat & Siapkan' })).toHaveCount(0);
      } else {
        await page.getByRole('combobox', { name: 'Exercise' }).selectOption({ label: 'E2E Prerequisite Exercise' });
        await page.getByRole('combobox', { name: 'Playbook' }).selectOption({ label: 'E2E Prerequisite Playbook' });
        await page.getByLabel('Judul Session').fill('E2E Prerequisite Ready Session');
        await expect(page.getByRole('button', { name: 'Buat & Siapkan' })).toBeEnabled();
      }

      await auditPrerequisiteSurface(page);
    }
  });
});
