import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Locator, type Page } from '@playwright/test';

const viewports = [
  { name: 'mobile', width: 390, height: 844 },
  { name: 'tablet', width: 768, height: 1024 },
  { name: 'desktop', width: 1440, height: 1000 },
];

async function expectNoSeriousAxe(page: Page) {
  await expect(page.locator('.fade-in')).toHaveCSS('opacity', '1');
  const results = await new AxeBuilder({ page }).analyze();
  expect(results.violations.filter(({ impact }) => impact === 'serious' || impact === 'critical')).toEqual([]);
}

async function expectNoHorizontalOverflow(page: Page) {
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1)).toBeTruthy();
}

async function expectTargetSize(locator: Locator) {
  const box = await locator.boundingBox();
  expect(box).not.toBeNull();
  expect(Math.round(box!.width)).toBeGreaterThanOrEqual(44);
  expect(Math.round(box!.height)).toBeGreaterThanOrEqual(44);
}

test('Quiz index is responsive, themed, and accessible with populated data', async ({ page }) => {
  test.setTimeout(90_000);

  for (const viewport of viewports) {
    for (const theme of ['light', 'dark']) {
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      await page.goto('/platform/quizzes');
      await page.evaluate(value => {
        localStorage.setItem('theme', value);
        document.documentElement.dataset.theme = value;
      }, theme);
      await page.reload();

      await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
      await expect(page.getByRole('heading', { name: 'Quiz authoring' })).toBeVisible();
      await expect(page.getByRole('button', { name: 'Buat Quiz' })).toBeVisible();
      if (viewport.width < 768) {
        await expect(page.locator('.quiz-mobile-card').first()).toBeVisible();
      } else {
        await expect(page.getByRole('table')).toBeVisible();
      }
      await expectNoHorizontalOverflow(page);
      await expectNoSeriousAxe(page);
    }
  }
});

test('Quiz authoring remains usable across responsive and theme matrices', async ({ page }) => {
  test.setTimeout(90_000);

  for (const viewport of viewports) {
    for (const theme of ['light', 'dark']) {
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      await page.goto('/platform/quizzes');
      const authoringLink = viewport.width < 768
        ? page.locator('.quiz-mobile-card').first().getByRole('link', { name: 'Buka authoring' })
        : page.getByRole('table').getByRole('link', { name: 'Buka authoring' }).first();
      await authoringLink.click();
      await expect(page).toHaveURL(/\/platform\/quizzes\/\d+$/);
      await page.evaluate(value => {
        localStorage.setItem('theme', value);
        document.documentElement.dataset.theme = value;
      }, theme);
      await page.reload();

      await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
      await expect(page.getByRole('heading', { name: 'Pertanyaan Quiz' })).toBeVisible();
      await expect(page.getByRole('heading', { name: 'Tambah pertanyaan' })).toBeVisible();
      await expect(page.getByRole('textbox', { name: 'Pertanyaan' })).toBeVisible();
      await expect(page.getByRole('radio').first()).toBeAttached();
      await expectNoHorizontalOverflow(page);
      await expectNoSeriousAxe(page);
    }
  }
});

test('Quiz index exposes the established empty state without inventing actions', async ({ page }) => {
  await page.goto('/platform/quizzes');
  await page.getByRole('link', { name: 'Buka authoring' }).first().click();

  await page.route('**/platform/quizzes', async route => {
    if (!route.request().headers()['x-inertia']) {
      await route.continue();
      return;
    }
    const response = await route.fetch();
    const payload = await response.json();
    payload.props.quizzes = [];
    await route.fulfill({ response, json: payload });
  });

  await page.getByRole('link', { name: 'Kembali ke daftar Quiz' }).click();
  await expect(page.getByRole('heading', { name: 'Belum ada Quiz legacy' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Buat Quiz pertama' })).toBeVisible();
  await expectNoSeriousAxe(page);
});

test('Platform Admin can create a Quiz and author a validated question', async ({ page }) => {
  test.setTimeout(60_000);
  await page.goto('/platform/quizzes');

  const createTrigger = page.getByRole('button', { name: 'Buat Quiz' });
  await expectTargetSize(createTrigger);
  await createTrigger.focus();
  await page.keyboard.press('Enter');
  await expect(page.getByLabel('Modul training')).toBeFocused();
  await page.getByLabel('Modul training').selectOption({ index: 1 });
  await page.getByLabel('Tujuan Quiz').selectOption('practice');
  await page.getByLabel('Judul Quiz').fill(`Quiz Browser ${Date.now()}`);
  await page.getByLabel('Passing score (%)').fill('75');
  await expectTargetSize(page.getByRole('button', { name: 'Simpan Quiz' }));
  await page.getByRole('button', { name: 'Simpan Quiz' }).click();

  await expect(page).toHaveURL(/\/platform\/quizzes\/\d+$/);
  await expect(page.getByRole('heading', { name: 'Belum ada pertanyaan' })).toBeVisible();
  await expect(page.getByText('Platform Admin', { exact: true }).last()).toBeVisible();

  const longQuestion = 'Seorang karyawan menerima permintaan mendesak untuk membagikan kode autentikasi melalui kanal yang tidak biasa. Tindakan apa yang paling tepat untuk menjaga keamanan akun dan proses verifikasi organisasi?';
  await page.getByRole('textbox', { name: 'Pertanyaan' }).fill(longQuestion);
  const optionA = page.getByRole('textbox', { name: 'Pilihan A', exact: true });
  await optionA.evaluate((input: HTMLInputElement) => input.removeAttribute('required'));
  await page.getByRole('textbox', { name: 'Pilihan B', exact: true }).fill('Mengirim kode karena permintaan terlihat mendesak');
  await page.getByRole('button', { name: 'Simpan pertanyaan' }).click();
  await expect(page.getByRole('alert').first()).toBeVisible();

  await optionA.fill('Memverifikasi permintaan melalui kanal resmi dan menolak membagikan kode');
  await page.getByRole('button', { name: 'Tambah pilihan' }).click();
  await page.getByRole('textbox', { name: 'Pilihan C', exact: true }).fill('Meneruskan permintaan kepada rekan tanpa verifikasi');
  await page.getByLabel('Jadikan pilihan A kunci jawaban').check();
  await expectTargetSize(page.locator('label.correct-control').first());
  await expectTargetSize(page.getByRole('button', { name: 'Hapus pilihan C' }));
  await page.getByRole('button', { name: 'Simpan pertanyaan' }).click();

  const questionCard = page.getByRole('article').filter({ hasText: longQuestion });
  await expect(questionCard).toBeVisible();
  await expect(questionCard.getByText('Kunci jawaban', { exact: true })).toBeVisible();
  await expect(questionCard.getByText('Memverifikasi permintaan melalui kanal resmi dan menolak membagikan kode')).toBeVisible();
  await expectNoHorizontalOverflow(page);
  await expectNoSeriousAxe(page);
});
