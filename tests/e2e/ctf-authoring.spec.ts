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

test.beforeEach(async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'authenticated', 'One deterministic mutable authoring journey runs in the desktop project.');
  fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/ctf.json', 'utf-8'));
  await login(page, String(fixture.platformAdminEmail));
});

test('platform authoring publishes replacement consumed by learner and archives without secret exposure', async ({ page }) => {
  test.setTimeout(90_000);
  const consoleErrors: string[] = [];
  const serverErrors: string[] = [];
  page.on('console', message => { if (message.type() === 'error') consoleErrors.push(message.text()); });
  page.on('response', response => { if (response.status() >= 500) serverErrors.push(`${response.status()} ${response.url()}`); });

  const suffix = Date.now();
  const title = `CTF Authoring Browser ${suffix}`;
  const candidate = `FLAG{authoring_browser_${suffix}}`;

  await page.goto('/platform/ctf');
  await expect(page.getByRole('heading', { name: 'Kelola challenge tanpa mengubah riwayat' })).toBeVisible();
  for (const width of [390, 768, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  }

  await page.getByRole('link', { name: 'Buat challenge' }).click();
  await page.getByLabel('Judul').fill(title);
  await page.getByLabel('Deskripsi tantangan').fill('Challenge browser untuk membuktikan lifecycle authoring canonical.');
  await page.getByLabel('Kategori').selectOption('web');
  await page.getByLabel('Kesulitan').selectOption('intermediate');
  await page.getByLabel('Poin').fill('250');
  await page.getByLabel('Petunjuk (opsional)').fill('Periksa artefak web.');
  await page.getByRole('button', { name: 'Buat Draft v1' }).click();
  await expect(page.getByText('Flag belum dikonfigurasi.')).toBeVisible();

  await page.getByLabel('Flag rahasia').fill(candidate);
  await page.getByRole('button', { name: 'Simpan Draft' }).click();
  await expect(page.getByText('Flag sudah dikonfigurasi.')).toBeVisible();
  expect(await page.content()).not.toContain(candidate);

  await page.emulateMedia({ reducedMotion: 'reduce' });
  for (const theme of ['light', 'dark']) {
    await page.evaluate(value => document.documentElement.setAttribute('data-theme', value), theme);
    await expectAccessible(page);
  }
  await page.getByRole('button', { name: 'Terbitkan Draft' }).click();
  await expect(page.getByRole('dialog')).toContainText('Versi ini akan dibekukan');
  await page.getByRole('dialog').getByRole('button', { name: 'Terbitkan versi' }).click();
  await expect(page.getByText('Versi v1 sudah terbit dan hanya-baca.')).toBeVisible();

  await login(page, String(fixture.learnerEmail));
  await page.goto('/me/ctf');
  const card = page.getByRole('article').filter({ has: page.getByRole('heading', { name: title }) });
  await expect(page.getByRole('heading', { name: title })).toBeVisible();
  await card.getByPlaceholder('FLAG{...}').fill('FLAG{incorrect}');
  await card.getByRole('button', { name: 'Submit', exact: true }).click();
  await expect(card.getByRole('alert')).toContainText('Flag salah');
  await card.getByPlaceholder('FLAG{...}').fill(candidate);
  await card.getByRole('button', { name: 'Submit', exact: true }).click();
  await expect(card.getByText(/Selesai.*\+250 poin/)).toBeVisible();

  await login(page, String(fixture.platformAdminEmail));
  await page.goto('/platform/ctf');
  await page.getByRole('row', { name: new RegExp(title) }).getByRole('link', { name: 'Buka' }).click();
  await page.getByRole('button', { name: 'Buat Draft baru' }).click();
  await expect(page.getByText('Anda sedang mengedit Draft v2.')).toBeVisible();
  await page.getByLabel('Poin').fill('275');
  await page.getByLabel('Deskripsi tantangan').fill('Versi kedua dengan perubahan konten dan poin.');
  await Promise.all([
    page.waitForResponse(response => response.request().method() !== 'GET' && new URL(response.url()).pathname.includes('/versions/')),
    page.getByRole('button', { name: 'Simpan Draft' }).click(),
  ]);
  await page.getByRole('button', { name: 'Terbitkan Draft' }).click();
  await page.getByRole('dialog').getByRole('button', { name: 'Terbitkan versi' }).click();
  await expect(page.getByText('Versi v2 sudah terbit dan hanya-baca.')).toBeVisible();

  await login(page, String(fixture.learnerEmail));
  await page.goto('/me/ctf');
  const solvedCard = page.getByRole('article').filter({ has: page.getByRole('heading', { name: title }) });
  await expect(solvedCard.getByText(/Selesai.*\+250 poin/)).toBeVisible();
  await expect(solvedCard.getByPlaceholder('FLAG{...}')).toHaveCount(0);

  await login(page, String(fixture.secondLearnerEmail));
  await page.goto('/me/ctf');
  const currentCard = page.getByRole('article').filter({ has: page.getByRole('heading', { name: title }) });
  await expect(currentCard.getByText(/275 poin/)).toBeVisible();
  await currentCard.getByPlaceholder('FLAG{...}').fill(candidate);
  await currentCard.getByRole('button', { name: 'Submit', exact: true }).click();
  await expect(currentCard.getByText(/Selesai.*\+275 poin/)).toBeVisible();

  await login(page, String(fixture.platformAdminEmail));
  await page.goto('/platform/ctf');
  await page.getByRole('row', { name: new RegExp(title) }).getByRole('link', { name: 'Buka' }).click();
  await page.getByRole('button', { name: 'Arsipkan challenge' }).click();
  await expect(page.getByRole('dialog')).toContainText('Hasil, attempt, dan riwayat versi tetap tersimpan');
  await page.getByRole('dialog').getByRole('button', { name: 'Arsipkan challenge' }).click();
  await expect(page).toHaveURL(/\/platform\/ctf$/);

  expect(consoleErrors).toEqual([]);
  expect(serverErrors).toEqual([]);
});
