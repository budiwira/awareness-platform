import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync } from 'fs';
import { dirname, resolve } from 'path';
import { fileURLToPath } from 'url';

const __dirname = dirname(fileURLToPath(import.meta.url));
const metadata = JSON.parse(readFileSync(resolve(__dirname, '.fixtures/ttx.json'), 'utf-8'));
const password = 'password';
const viewports = [
  { width: 390, height: 844 },
  { width: 768, height: 1024 },
  { width: 1440, height: 900 },
] as const;

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function closeToasts(page: Page) {
  const closeButtons = page.getByRole('button', { name: 'Tutup notifikasi' });
  for (let index = (await closeButtons.count()) - 1; index >= 0; index -= 1) {
    await closeButtons.nth(index).click();
  }
  await expect(page.locator('.toast')).toHaveCount(0);
}

async function auditSurface(page: Page, interactiveSelector: string) {
  await closeToasts(page);
  for (const theme of ['light', 'dark'] as const) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) {
      await page.getByRole('button', { name: 'Ganti tema' }).click();
    }
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);

    for (const viewport of viewports) {
      await page.setViewportSize(viewport);
      await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    }

    await page.setViewportSize(viewports[2]);
    const undersized = await page.locator(interactiveSelector).evaluateAll(elements => elements
      .filter(element => {
        const rect = element.getBoundingClientRect();
        const style = getComputedStyle(element);
        return style.display !== 'none' && style.visibility !== 'hidden' && rect.width > 0 && rect.height > 0;
      })
      .map(element => {
        const rect = element.getBoundingClientRect();
        return { label: element.textContent?.trim() || element.getAttribute('aria-label'), width: rect.width, height: rect.height };
      })
      .filter(target => target.width < 44 || target.height < 44));
    expect(undersized).toEqual([]);

    const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
    expect(axe.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
  }
}

async function openPlatformScenarioCatalog(page: Page) {
  await page.setViewportSize(viewports[2]);
  await page.goto('/platform/dashboard');
  const content = page.getByRole('button', { name: 'Content', exact: true });
  if (await content.getAttribute('aria-expanded') === 'false') await content.click();
  await page.getByRole('link', { name: 'Tabletop Scenarios', exact: true }).click();
  await page.waitForURL('**/platform/ttx/scenarios');
}

test('Platform Admin terminology and publication destination remain accessible across themes and viewports', async ({ page }, testInfo) => {
  test.setTimeout(300_000);
  const failures: string[] = [];
  page.on('pageerror', error => failures.push(`pageerror: ${error.message}`));
  page.on('console', message => { if (message.type() === 'error') failures.push(`console: ${message.text()}`); });
  page.on('response', response => { if (response.status() >= 500) failures.push(`${response.status()} ${response.url()}`); });
  page.on('requestfailed', request => { if (request.failure()?.errorText !== 'net::ERR_ABORTED') failures.push(`failed: ${request.url()}`); });

  await page.addInitScript(() => {
    localStorage.setItem('theme', 'light');
    document.addEventListener('DOMContentLoaded', () => {
      const style = document.createElement('style');
      style.textContent = '*,*::before,*::after{animation:none!important;transition:none!important}';
      document.head.appendChild(style);
    });
  });
  await openPlatformScenarioCatalog(page);

  await expect(page.getByText('Platform Admin', { exact: true })).toBeVisible();
  await expect(page.getByText('Katalog Skenario Tenant Admin', { exact: false })).toBeVisible();
  await page.getByRole('button', { name: 'Keluar' }).focus();
  await expect(page.getByRole('button', { name: 'Keluar' })).toBeFocused();
  await auditSurface(page, '.scenario-catalog a, .scenario-catalog button:not([disabled]), header button:not([disabled])');

  const scenarioTitle = `TTX Terminology Closure ${testInfo.project.name}`;
  await page.getByRole('link', { name: 'Buat Skenario' }).click();
  await page.getByLabel('Judul skenario').fill(scenarioTitle);
  await page.getByLabel('Narasi skenario').fill('Simulasi koordinasi respons insiden untuk validasi terminologi produk.');
  await page.getByLabel('Tujuan latihan').fill('Memastikan jalur Scenario ke Exercise dipahami.');
  await page.getByLabel('Ruang lingkup').fill('Koordinasi respons');
  await page.locator('label').filter({ hasText: 'EX-1' }).locator('input[type="checkbox"]').check();
  await page.getByRole('button', { name: 'Buat Draft Revision 1' }).click();
  await page.getByLabel('Judul inject').fill('Sinyal insiden awal');
  await page.getByLabel('Isi inject').fill('Tim menerima sinyal aktivitas yang memerlukan validasi.');
  await page.locator('form').filter({ has: page.getByLabel('Judul inject') }).locator('label').filter({ hasText: 'EX-1' }).locator('input').check();
  await page.getByRole('button', { name: 'Tambah inject' }).click();
  await page.getByRole('button', { name: 'Terbitkan Revision 1' }).click();
  await expect(page.getByText('Revision 1 telah diterbitkan')).toBeVisible();
  await expect(page.getByText('Skenario terbit tersedia di Katalog Skenario Tenant Admin')).toBeVisible();
  const authoringNav = page.getByRole('navigation', { name: 'Tahap authoring skenario' });
  await authoringNav.getByRole('link', { name: /Review & Publish/ }).focus();
  await expect(authoringNav.getByRole('link', { name: /Review & Publish/ })).toBeFocused();
  await auditSurface(page, '.scenario-authoring a, .scenario-authoring button:not([disabled]), header button:not([disabled])');

  expect(failures).toEqual([]);
});

test('fresh Tenant Admin follows Katalog Skenario to Exercise Playbook and Session using normal navigation', async ({ page, isMobile }, testInfo) => {
  test.setTimeout(300_000);
  const failures: string[] = [];
  page.on('pageerror', error => failures.push(`pageerror: ${error.message}`));
  page.on('console', message => { if (message.type() === 'error') failures.push(`console: ${message.text()}`); });
  page.on('response', response => { if (response.status() >= 500) failures.push(`${response.status()} ${response.url()}`); });
  page.on('requestfailed', request => { if (request.failure()?.errorText !== 'net::ERR_ABORTED') failures.push(`failed: ${request.url()}`); });

  await page.addInitScript(() => {
    localStorage.setItem('theme', 'light');
    document.addEventListener('DOMContentLoaded', () => {
      const style = document.createElement('style');
      style.textContent = '*,*::before,*::after{animation:none!important;transition:none!important}';
      document.head.appendChild(style);
    });
  });
  const actor = metadata.prerequisiteActors[isMobile ? 'closure-mobile' : 'closure-desktop'];
  await login(page, actor);
  await page.setViewportSize(viewports[2]);
  await page.getByRole('link', { name: 'Tabletop', exact: true }).click();
  await page.waitForURL('**/tenant/ttx/sessions');

  const nav = page.getByRole('navigation', { name: 'Navigasi Tabletop' });
  await nav.getByRole('link', { name: 'Katalog Skenario', exact: true }).focus();
  await expect(nav.getByRole('link', { name: 'Katalog Skenario', exact: true })).toBeFocused();
  await nav.getByRole('link', { name: 'Katalog Skenario', exact: true }).press('Enter');
  await expect(page.getByRole('heading', { name: 'Pilih skenario latihan' })).toBeVisible();
  await auditSurface(page, '.tabletop-nav a, main a.btn, main button:not([disabled]), header button:not([disabled])');

  const scenarioTitle = `TTX Terminology Closure ${testInfo.project.name}`;
  const scenario = page.locator('article').filter({ hasText: scenarioTitle });
  await scenario.getByRole('button', { name: 'Gunakan skenario' }).click();
  await page.waitForURL(/\/tenant\/ttx\/exercises\/\d+$/);
  await expect(page.getByText('Exercise organisasi berhasil dibuat dan kini tersedia untuk Session.')).toBeVisible();

  await page.getByRole('navigation', { name: 'Navigasi Tabletop' }).getByRole('link', { name: 'Exercise', exact: true }).click();
  await expect(page.getByText(scenarioTitle, { exact: true }).first()).toBeVisible();
  await auditSurface(page, '.tabletop-nav a, a.btn, button:not([disabled]), header button:not([disabled])');

  await page.getByRole('navigation', { name: 'Navigasi Tabletop' }).getByRole('link', { name: 'Playbook', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Playbook', exact: true })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Arsip Runbook legacy', exact: true })).toHaveCount(0);
  await page.getByRole('button', { name: 'Buat Playbook', exact: true }).first().click();
  const playbookTitle = `Playbook Terminologi FIX-4 ${testInfo.project.name}`;
  await page.getByLabel('Judul Playbook').fill(playbookTitle);
  await page.getByLabel('Deskripsi singkat').fill('Panduan respons organisasi untuk bukti alur prasyarat.');
  await page.getByLabel('Prosedur').fill('Validasi insiden, eskalasi, containment, dan pemulihan.');
  await page.getByRole('button', { name: 'Simpan Playbook' }).click();
  await expect(page.getByRole('heading', { name: playbookTitle })).toBeVisible();
  await auditSurface(page, '.tabletop-nav a, main a.btn, main button:not([disabled]), header button:not([disabled])');

  await page.getByRole('navigation', { name: 'Navigasi Tabletop' }).getByRole('link', { name: 'Sessions', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Sessions', exact: true })).toBeVisible();
  await page.getByRole('button', { name: 'Buat Session', exact: true }).first().click();
  await expect(page.getByRole('combobox', { name: 'Exercise' })).toBeVisible();
  await expect(page.getByRole('combobox', { name: 'Playbook' })).toBeVisible();
  await expect(page.getByText('Runbook', { exact: true })).toHaveCount(0);
  await auditSurface(page, '.tabletop-nav a, #create-session-form a, #create-session-form button:not([disabled]), header button:not([disabled])');

  expect(failures).toEqual([]);
});
