import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync } from 'fs';

let fixture: Record<string, string | number>;

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(String(fixture.password));
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function expectAccessible(page: Page) {
  const axe = await new AxeBuilder({ page }).include('main').withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(axe.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
}

async function fillRichText(page: Page, label: string, value: string) {
  const editor = page.getByRole('textbox', { name: label });
  await editor.click();
  await editor.press('Control+A');
  await editor.pressSequentially(value);
  await expect(editor).toContainText(value);
}

test.beforeEach(async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'authenticated', 'One deterministic mutable authoring journey runs in the desktop project.');
  fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/ctf.json', 'utf-8'));
  await login(page, String(fixture.platformAdminEmail));
});

test('platform authors ordered hints and required review before immutable publication', async ({ page }) => {
  test.setTimeout(120_000);
  const consoleErrors: string[] = [];
  const serverErrors: string[] = [];
  page.on('console', message => { if (message.type() === 'error') consoleErrors.push(message.text()); });
  page.on('response', response => { if (response.status() >= 500) serverErrors.push(`${response.status()} ${response.url()}`); });

  const suffix = Date.now();
  const title = `CTF Authoring Browser ${suffix}`;
  const candidate = `FLAG{authoring_browser_${suffix}}`;

  await page.goto('/platform/ctf');
  await expect(page.getByRole('heading', { name: 'Kelola challenge tanpa mengubah riwayat' })).toBeVisible();
  await page.getByRole('link', { name: 'Buat challenge' }).click();
  await expect(page.getByText('Wajib sebelum terbit')).toBeVisible();

  await page.getByLabel('Judul').fill(title);
  await page.getByLabel('Deskripsi tantangan').fill('Challenge browser untuk membuktikan authoring learning-domain yang aman.');
  await page.getByLabel('Kategori').selectOption('web_security');
  await page.getByLabel('Kesulitan').selectOption('intermediate');
  await page.getByLabel('Poin').fill('250');
  await page.getByLabel('Flag rahasia').fill(candidate);

  const addFirstHint = page.getByRole('button', { name: 'Tambah Hint' });
  await addFirstHint.focus();
  await page.keyboard.press('Tab');
  await page.keyboard.press('Shift+Tab');
  await expect(addFirstHint).toBeFocused();
  expect(await addFirstHint.evaluate(element => element.matches(':focus-visible') && getComputedStyle(element).outlineStyle !== 'none')).toBe(true);
  await page.keyboard.press('Enter');
  await page.getByLabel('Judul opsional').fill('Periksa sumber');
  await fillRichText(page, 'Isi Hint 1', 'Periksa metadata pengirim.');
  await page.getByLabel('Terbuka setelah attempt salah').fill('1');
  await page.getByRole('button', { name: 'Tambah Hint' }).click();
  await page.getByLabel('Judul opsional').nth(1).fill('Bandingkan domain');
  await fillRichText(page, 'Isi Hint 2', 'Bandingkan domain tautan dengan domain resmi.');
  await page.getByLabel('Terbuka setelah attempt salah').nth(1).fill('0');
  await page.getByRole('button', { name: 'Buat Draft v1' }).click();
  await expect(page.getByRole('alert').filter({ hasText: 'Ambang attempt hint harus tidak menurun' })).toBeVisible();

  await page.getByLabel('Terbuka setelah attempt salah').nth(1).fill('2');
  await page.getByLabel('Flag rahasia').fill(candidate);
  await page.getByRole('button', { name: 'Buat Draft v1' }).click();
  await expect(page).toHaveURL(/\/platform\/ctf\/\d+\/edit$/);
  await expect(page.getByText('nilai lama tidak pernah ditampilkan kembali', { exact: false })).toBeVisible();
  await expect(page.getByLabel('Flag rahasia')).toHaveValue('');
  expect(await page.content()).not.toContain(candidate);

  await page.getByRole('button', { name: 'Tambah Hint' }).click();
  await page.getByLabel('Judul opsional').nth(2).fill('Validasi akhir');
  await fillRichText(page, 'Isi Hint 3', 'Validasi tujuan sebelum berinteraksi.');
  await page.getByLabel('Terbuka setelah attempt salah').nth(2).fill('3');
  const moveThirdHint = page.getByRole('button', { name: 'Naikkan Hint 3' });
  await moveThirdHint.focus();
  await page.keyboard.press('Enter');
  await expect(page.getByLabel('Judul opsional').nth(1)).toHaveValue('Validasi akhir');
  await page.getByRole('button', { name: 'Hapus Hint 3' }).click();
  await page.getByLabel('Flag rahasia').fill(candidate);
  await page.getByRole('button', { name: 'Simpan Draft' }).click();
  await expect(page.getByText('2/3')).toBeVisible();
  await expect(page.getByLabel('Flag rahasia')).toHaveValue('');

  await page.getByLabel('Flag rahasia').fill(candidate);
  await expect(page.getByRole('button', { name: 'Terbitkan Draft' })).toBeEnabled();
  await page.getByRole('button', { name: 'Terbitkan Draft' }).click();
  await page.getByRole('dialog').getByRole('button', { name: 'Terbitkan versi' }).click();
  await expect(page.getByRole('alert').filter({ hasText: 'Review pasca-solve wajib dilengkapi' })).toBeVisible();
  await expect(page.getByLabel('Flag rahasia')).toHaveValue('');

  await fillRichText(page, 'Solution Explanation', 'Identifikasi domain pengirim dan tujuan tautan.');
  await fillRichText(page, 'Security Concept', 'Validasi identitas mencegah phishing dan spoofing.');
  await fillRichText(page, 'Common Mistakes', 'Terburu-buru mempercayai nama tampilan.');
  await fillRichText(page, 'Remediation', 'Laporkan pesan dan verifikasi melalui kanal resmi.');
  await page.getByLabel('Flag rahasia').fill(candidate);
  await page.getByRole('button', { name: 'Simpan Draft' }).click();
  await expect(page.getByLabel('Flag rahasia')).toHaveValue('');
  await expect(page.getByRole('alert').filter({ hasText: 'Review pasca-solve wajib dilengkapi' })).toHaveCount(0);

  await page.emulateMedia({ reducedMotion: 'reduce' });
  for (const theme of ['light', 'dark']) {
    await page.evaluate(value => document.documentElement.setAttribute('data-theme', value), theme);
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
      await expectAccessible(page);
    }
  }

  await page.getByLabel('Flag rahasia').fill(candidate);
  await page.getByRole('button', { name: 'Terbitkan Draft' }).click();
  await expect(page.getByRole('dialog')).toContainText('Versi ini akan dibekukan');
  await page.getByRole('dialog').getByRole('button', { name: 'Terbitkan versi' }).click();
  await expect(page.getByText('Versi v1 sudah terbit dan hanya-baca.')).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Hints terbit' })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Post-Solve Review' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Simpan Draft' })).toHaveCount(0);

  expect(consoleErrors).toEqual([]);
  expect(serverErrors).toEqual([]);
});
