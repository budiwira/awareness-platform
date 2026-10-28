import { expect, test, type Locator, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', 'base64');
const mp4 = Buffer.from([0, 0, 0, 24, 0x66, 0x74, 0x79, 0x70, 0x69, 0x73, 0x6f, 0x6d, 0, 0, 2, 0, 0x69, 0x73, 0x6f, 0x6d, 0x69, 0x73, 0x6f, 0x32]);
const webm = Buffer.from([0x1a, 0x45, 0xdf, 0xa3, 0x9f, 0x42, 0x86, 0x81]);
const vtt = Buffer.from('WEBVTT\n\n00:00.000 --> 00:02.000\nKonten aman.\n');

async function noOverflow(page: Page) {
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
}

async function noSeriousAxe(page: Page) {
  await page.waitForTimeout(300);
  const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(result.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
}

async function addModule(page: Page, title: string) {
  await page.getByRole('button', { name: 'Add Module' }).first().click();
  const dialog = page.getByRole('dialog', { name: 'Add Module' });
  await dialog.getByLabel('Judul modul').fill(title);
  await dialog.getByLabel('Deskripsi').fill(`Deskripsi ${title}`);
  await dialog.getByRole('button', { name: 'Simpan Module' }).click();
  await expect(page.getByRole('heading', { name: title, exact: true })).toBeVisible();
}

function moduleCard(page: Page, title: string): Locator {
  return page.locator('article.card').filter({ has: page.getByRole('heading', { name: title, exact: true }) });
}

function itemCard(module: Locator, title: string): Locator {
  return module.locator('article').filter({ hasText: title }).first();
}

test('Platform Admin completes the Course Builder journey across themes and responsive sizes', async ({ page, context, isMobile }) => {
  test.skip(isMobile, 'The full responsive matrix is exercised explicitly in the desktop project.');
  test.setTimeout(180_000);
  page.setDefaultTimeout(7_000);

  const browserErrors: string[] = [];
  let expectingUploadValidationError = false;
  page.on('console', message => {
    if (message.type() !== 'error') return;
    if (expectingUploadValidationError && message.text().includes('422 (Unprocessable Entity)')) return;
    browserErrors.push(`console: ${message.text()}`);
  });
  page.on('pageerror', error => browserErrors.push(`pageerror: ${error.message}`));
  page.on('response', response => { if (response.status() >= 500) browserErrors.push(`${response.status()} ${response.url()}`); });
  page.on('requestfailed', request => {
    if (request.failure()?.errorText !== 'net::ERR_ABORTED') browserErrors.push(`failed: ${request.url()}`);
  });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/platform/courses');
  await expect(page.getByRole('heading', { level: 2, name: 'Courses' })).toBeVisible();
  await expect(page.getByRole('link', { name: 'Modul Training' })).toHaveCount(0);
  await noOverflow(page);

  for (const theme of ['light', 'dark']) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) await page.getByRole('button', { name: 'Ganti tema' }).click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    await page.waitForTimeout(250);
    for (const width of [1440, 768, 390]) {
      await page.setViewportSize({ width, height: 900 });
      await noOverflow(page);
      await expect(page.getByRole('heading', { level: 2, name: 'Courses' })).toBeVisible();
    }
    await noSeriousAxe(page);
  }
  await page.setViewportSize({ width: 1440, height: 900 });

  const createTrigger = page.getByRole('button', { name: 'Create Course' }).first();
  await createTrigger.click();
  await expect(page.getByRole('dialog', { name: 'Create Course' })).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(page.getByRole('dialog', { name: 'Create Course' })).not.toBeVisible();
  await expect(createTrigger).toBeFocused();
  await createTrigger.click();

  const create = page.getByRole('dialog', { name: 'Create Course' });
  await expect(create.getByText('Kode Course dibuat otomatis oleh server.')).toBeVisible();
  await create.getByLabel('Judul').fill('Course Builder QA');
  await create.getByLabel('Deskripsi').fill('Course authoring end-to-end yang aman.');
  await create.getByLabel('Estimasi durasi (menit)').fill('30');
  await create.getByRole('textbox', { name: 'Objective 1', exact: true }).fill('Memahami praktik keamanan dasar');
  await create.getByRole('button', { name: 'Create Course', exact: true }).click();
  await expect(page).toHaveURL(/\/platform\/courses\/\d+$/);
  await page.setViewportSize({ width: 390, height: 844 });
  await noOverflow(page);
  await expect(page.getByRole('heading', { name: 'Course Builder QA' })).toBeVisible();
  await expect(page.getByText(/^crs-\d{6}(?:-[a-z0-9]{8})?$/)).toBeVisible();
  await page.setViewportSize({ width: 1440, height: 900 });

  await page.getByLabel('Judul').fill('Course Builder QA Terverifikasi');
  await page.getByRole('tab', { name: 'Curriculum' }).click();
  const overviewDecision = page.getByRole('dialog', { name: 'Tinggalkan perubahan Overview?' });
  await overviewDecision.getByRole('button', { name: 'Tetap di sini' }).click();
  await expect(page).toHaveURL(/\/platform\/courses\/\d+$/);
  await page.getByRole('button', { name: 'Simpan Overview' }).click();
  await expect(page.getByText('Overview tersimpan.').first()).toBeVisible();
  await expect(page.getByRole('button', { name: 'Simpan Overview' })).toBeDisabled();
  await page.getByRole('tab', { name: 'Governance' }).click();
  await page.locator('section[aria-labelledby="owner-heading"] input[type="radio"]').first().check();
  const reviewedOn = new Date(); reviewedOn.setDate(reviewedOn.getDate() - 1);
  const reviewDueOn = new Date(); reviewDueOn.setFullYear(reviewDueOn.getFullYear() + 1);
  await page.getByLabel('Last Reviewed').fill(reviewedOn.toISOString().slice(0, 10));
  await page.getByLabel('Review Due').fill(reviewDueOn.toISOString().slice(0, 10));
  await page.getByRole('button', { name: 'Add Reference' }).click();
  await page.getByLabel('Label').fill('Kebijakan keamanan internal');
  await page.getByRole('button', { name: 'Save Changes' }).click();
  await expect(page.getByText('Governance Course berhasil diperbarui.')).toBeVisible();
  await page.getByRole('tab', { name: 'Curriculum' }).click();
  await expect(page).toHaveURL(/\/curriculum$/);

  await addModule(page, 'Modul Utama');
  await addModule(page, 'Modul Penutup');
  const primary = moduleCard(page, 'Modul Utama');
  const closing = moduleCard(page, 'Modul Penutup');
  await Promise.all([
    page.waitForResponse(response => response.url().includes('/modules/reorder') && response.status() < 400),
    primary.getByRole('button', { name: 'Move Down' }).click(),
  ]);
  await page.waitForLoadState('networkidle');
  await expect(page.locator('article.card').filter({ has: page.getByRole('heading', { level: 3 }) }).first()).toContainText('Modul Penutup');
  await Promise.all([
    page.waitForResponse(response => response.url().includes('/modules/reorder') && response.status() < 400),
    primary.getByRole('button', { name: 'Move Up' }).click(),
  ]);
  await page.waitForLoadState('networkidle');

  await primary.getByRole('button', { name: 'Article', exact: true }).click();
  let editor = page.getByRole('dialog', { name: 'Add article' });
  await editor.getByLabel('Judul item').fill('Artikel Aman');
  await editor.getByLabel('Estimasi durasi (detik)').fill('180');
  const articleBody = editor.getByRole('textbox', { name: 'Konten artikel' });
  await articleBody.fill('Gunakan autentikasi multifaktor untuk melindungi akun.');
  await expect(editor.getByLabel('Gaya paragraf')).toBeVisible();
  await expect(editor.getByLabel('Perataan blok')).toContainText('Rata kiri-kanan');
  await expect(editor.getByLabel('Gaya callout')).toContainText(/Info.*Tip.*Peringatan.*Ingat/);
  for (const control of ['Bold', 'Italic', 'Underline', 'Undo', 'Redo', 'Daftar angka', 'Daftar poin', 'Tautan', 'Garis']) {
    await expect(editor.getByRole('button', { name: control, exact: true })).toBeVisible();
  }
  expect((await editor.boundingBox())?.width).toBeGreaterThan(1000);
  await editor.locator('input[type="file"][accept*="image/png"]').setInputFiles({ name: 'article.png', mimeType: 'image/png', buffer: png });
  const imagePanel = page.getByRole('dialog', { name: 'Tambahkan gambar' });
  await expect(imagePanel.getByText('Preview gambar')).toBeVisible();
  await expect(imagePanel.locator('.image-preview img')).toBeVisible();
  await imagePanel.getByLabel('Teks alternatif').fill('Diagram autentikasi multifaktor');
  await imagePanel.getByLabel('Caption (opsional)').fill('Alur autentikasi');
  await imagePanel.getByLabel('Perataan').selectOption('align-right');
  await imagePanel.getByLabel('Ukuran').selectOption('media-size-medium');
  await noSeriousAxe(page);
  await imagePanel.getByRole('button', { name: 'Simpan gambar' }).click();
  await expect(editor.getByText('Gambar dan metadata berhasil disimpan.').first()).toBeVisible();
  await editor.getByRole('button', { name: 'Simpan article' }).click();
  await expect(primary.getByRole('heading', { name: 'Artikel Aman' })).toBeVisible();

  await itemCard(primary, 'Artikel Aman').getByRole('button', { name: 'Edit' }).click();
  editor = page.getByRole('dialog', { name: 'Edit article' });
  const persistedImage = editor.getByRole('textbox', { name: 'Konten artikel' }).locator('figure img');
  await expect(persistedImage).toHaveAttribute('alt', 'Diagram autentikasi multifaktor');
  await expect(persistedImage).toHaveClass(/media-size-medium/);
  await expect(persistedImage.locator('..')).toHaveClass(/align-right/);
  await expect(editor.locator('figcaption')).toHaveText('Alur autentikasi');
  await persistedImage.click();
  await editor.getByRole('button', { name: 'Edit gambar' }).click();
  const editImagePanel = page.getByRole('dialog', { name: 'Edit gambar' });
  await editImagePanel.getByLabel('Caption (opsional)').fill('Alur MFA yang aman');
  await editImagePanel.getByRole('button', { name: 'Simpan gambar' }).click();
  await editor.getByRole('button', { name: 'Tutup editor' }).click();
  await page.getByRole('dialog', { name: 'Tinggalkan perubahan?' }).getByRole('button', { name: 'Tetap di sini' }).click();
  await expect(editor).toBeVisible();
  await editor.getByRole('button', { name: 'Simpan article' }).click();
  await expect(primary.getByRole('heading', { name: 'Artikel Aman' })).toBeVisible();

  const [preview] = await Promise.all([
    context.waitForEvent('page'),
    page.getByTestId('preview-draft').click(),
  ]);
  await preview.waitForLoadState('networkidle');
  await preview.getByRole('button', { name: 'Lanjutkan Preview' }).click();
  const previewImage = preview.locator('.course-article-content figure img');
  await expect(previewImage).toHaveAttribute('alt', 'Diagram autentikasi multifaktor');
  await expect(previewImage).toHaveClass(/media-size-medium/);
  await expect(preview.locator('.course-article-content figcaption')).toHaveText('Alur MFA yang aman');
  const imageResponse = await preview.request.get(new URL(await previewImage.getAttribute('src') ?? '', preview.url()).toString());
  expect(imageResponse.status()).toBe(200);
  await preview.close();

  await primary.getByRole('button', { name: 'Video', exact: true }).click();
  editor = page.getByRole('dialog', { name: 'Add video' });
  await editor.getByLabel('Judul item').fill('Video Privat');
  await editor.getByLabel('Estimasi durasi (detik)').fill('120');
  await editor.getByLabel('Durasi video (detik)').fill('100');
  await page.route('**/platform/courses/*/versions/*/media', route => route.fulfill({
    status: 422,
    contentType: 'application/json',
    body: JSON.stringify({ message: 'File media tidak valid.', errors: { file: ['Isi file tidak cocok dengan format media yang diizinkan.'] } }),
  }));
  expectingUploadValidationError = true;
  await editor.getByLabel('File video privat').setInputFiles({ name: 'rusak.mp4', mimeType: 'video/mp4', buffer: Buffer.from('bukan-video') });
  await expect(editor.getByRole('alert')).toContainText('Isi file tidak cocok dengan format media yang diizinkan.');
  expectingUploadValidationError = false;
  await expect(editor.getByLabel('File video privat')).toBeEnabled();
  await page.unroute('**/platform/courses/*/versions/*/media');
  let releaseCancelledUpload: (() => void) | undefined;
  const cancelledUploadGate = new Promise<void>(resolve => { releaseCancelledUpload = resolve; });
  await page.route('**/platform/courses/*/versions/*/media', async route => {
    await cancelledUploadGate;
    await route.abort('aborted');
  });
  await editor.getByLabel('File video privat').setInputFiles({ name: 'dibatalkan.mp4', mimeType: 'video/mp4', buffer: mp4 });
  await expect(editor.getByRole('progressbar', { name: 'Progres upload' })).toBeVisible();
  await expect(editor.getByRole('button', { name: 'Menunggu upload…' })).toBeDisabled();
  await expect(editor.getByLabel('Poster opsional')).toBeDisabled();
  await editor.getByRole('button', { name: 'Batalkan upload' }).click();
  releaseCancelledUpload?.();
  await expect(editor.getByRole('alert')).toContainText('Upload dibatalkan. File saat ini tidak berubah.');
  await page.unroute('**/platform/courses/*/versions/*/media');
  await editor.getByLabel('File video privat').setInputFiles({ name: 'secure.mp4', mimeType: 'video/mp4', buffer: mp4 });
  await expect(editor.getByText('Video selesai diunggah. Simpan perubahan untuk menerapkannya.').first()).toBeVisible();
  await expect(editor.getByText('Pengganti siap disimpan:')).toContainText('secure.mp4');
  await editor.getByLabel('Poster opsional').setInputFiles({ name: 'poster.png', mimeType: 'image/png', buffer: png });
  await expect(editor.getByText('Poster selesai diunggah. Simpan perubahan untuk menerapkannya.').first()).toBeVisible();
  await expect(editor.getByText('Poster pengganti siap disimpan:')).toContainText('poster.png');
  await editor.getByRole('button', { name: 'Simpan video' }).click();
  await expect(primary.getByRole('heading', { name: 'Video Privat' })).toBeVisible();

  await itemCard(primary, 'Video Privat').getByRole('button', { name: 'Edit' }).click();
  editor = page.getByRole('dialog', { name: 'Edit video' });
  await expect(editor.getByText('File saat ini:')).toContainText('secure.mp4');
  await editor.getByLabel('File video privat').setInputFiles({ name: 'pengganti.webm', mimeType: 'video/webm', buffer: webm });
  await expect(editor.getByText('Pengganti siap disimpan:')).toContainText('pengganti.webm');
  await editor.getByRole('button', { name: 'Simpan video' }).click();
  await itemCard(primary, 'Video Privat').getByRole('button', { name: 'Edit' }).click();
  editor = page.getByRole('dialog', { name: 'Edit video' });
  await expect(editor.getByText('File saat ini:')).toContainText('pengganti.webm');
  await editor.getByLabel('File WebVTT').setInputFiles({ name: 'id.vtt', mimeType: 'text/vtt', buffer: vtt });
  await editor.getByLabel('Nama caption').fill('Bahasa Indonesia');
  await editor.getByLabel('Jadikan caption utama').check();
  await editor.getByRole('button', { name: 'Tambah caption' }).click();
  await expect(editor.getByText('Bahasa Indonesia', { exact: true })).toBeVisible();
  await editor.getByRole('button', { name: 'Simpan video' }).click();

  await primary.getByRole('button', { name: 'Quiz', exact: true }).click();
  editor = page.getByRole('dialog', { name: 'Add quiz' });
  await editor.getByLabel('Judul Quiz').fill('Evaluasi Keamanan');
  await editor.getByLabel('Estimasi durasi (detik)').fill('300');
  await editor.getByLabel('Tujuan Quiz').selectOption('knowledge_check');
  await expect(editor.getByText('Asesmen formatif singkat untuk memperkuat materi yang baru dipelajari.')).toBeVisible();
  await editor.getByLabel('Batas percobaan').fill('3');
  await editor.getByLabel('Nilai lulus (%)').fill('80');
  await editor.getByLabel('Durasi Quiz (menit)').fill('5');
  await editor.getByRole('button', { name: 'Simpan quiz' }).click();
  await expect(primary.getByRole('heading', { name: 'Evaluasi Keamanan' })).toBeVisible();

  await itemCard(primary, 'Evaluasi Keamanan').getByRole('button', { name: 'Edit' }).click();
  editor = page.getByRole('dialog', { name: 'Edit quiz' });
  await editor.getByLabel('Pertanyaan').fill('Apa tindakan paling aman?');
  await editor.getByRole('textbox', { name: 'Pilihan 1', exact: true }).fill('Aktifkan MFA');
  await editor.getByRole('textbox', { name: 'Pilihan 2', exact: true }).fill('Bagikan kata sandi');
  await editor.getByLabel('Jadikan pilihan 1 jawaban benar').check();
  await editor.getByRole('button', { name: 'Tambah pertanyaan', exact: true }).click();
  await expect(editor.getByRole('heading', { name: 'Apa tindakan paling aman?' })).toBeVisible();
  await editor.getByLabel('Pertanyaan').fill('Apa yang dilakukan saat menerima tautan mencurigakan?');
  await editor.getByRole('textbox', { name: 'Pilihan 1', exact: true }).fill('Klik segera');
  await editor.getByRole('textbox', { name: 'Pilihan 2', exact: true }).fill('Laporkan');
  await editor.getByLabel('Jadikan pilihan 2 jawaban benar').check();
  await editor.getByRole('button', { name: 'Tambah pertanyaan', exact: true }).click();
  await expect(editor.getByRole('heading', { name: 'Apa yang dilakukan saat menerima tautan mencurigakan?' })).toBeVisible();
  await Promise.all([
    page.waitForResponse(response => response.url().includes('/questions/reorder') && response.status() < 400),
    editor.locator('article').filter({ hasText: 'Apa tindakan paling aman?' }).getByRole('button', { name: 'Turun' }).click(),
  ]);
  await page.waitForLoadState('networkidle');
  await editor.getByRole('button', { name: 'Simpan quiz' }).click();

  await closing.getByRole('button', { name: 'Article', exact: true }).click();
  editor = page.getByRole('dialog', { name: 'Add article' });
  await editor.getByLabel('Judul item').fill('Ringkasan');
  await editor.getByLabel('Estimasi durasi (detik)').fill('60');
  await editor.getByRole('textbox', { name: 'Konten artikel' }).fill('Ringkasan akhir Course.');
  await editor.getByRole('button', { name: 'Simpan article' }).click();
  await expect(closing.getByRole('heading', { name: 'Ringkasan' })).toBeVisible();

  await Promise.all([
    page.waitForResponse(response => response.url().includes('/items/reorder') && response.status() < 400),
    itemCard(primary, 'Artikel Aman').getByRole('button', { name: 'Move Down' }).click(),
  ]);
  await page.waitForLoadState('networkidle');
  const deleteTrigger = itemCard(primary, 'Artikel Aman').getByRole('button', { name: 'Delete' });
  await deleteTrigger.click();
  await expect(page.getByRole('dialog', { name: 'Konfirmasi delete' })).toContainText('Artikel Aman');
  await page.keyboard.press('Escape');
  await expect(page.getByRole('dialog', { name: 'Konfirmasi delete' })).not.toBeVisible();

  await page.setViewportSize({ width: 768, height: 900 });
  await page.getByRole('button', { name: 'Add Module' }).first().click();
  await expect(page.getByRole('dialog', { name: 'Add Module' })).toBeVisible();
  await noOverflow(page);
  await page.keyboard.press('Escape');
  for (const theme of ['light', 'dark']) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) await page.getByRole('button', { name: 'Ganti tema' }).click();
    await page.waitForTimeout(250);
    for (const width of [768, 390]) {
      await page.setViewportSize({ width, height: 900 });
      await noOverflow(page);
      await expect(page.getByRole('heading', { name: 'Course Curriculum' })).toBeVisible();
    }
    await itemCard(primary, 'Artikel Aman').getByRole('button', { name: 'Edit' }).click();
    await expect(page.getByRole('dialog', { name: 'Edit article' })).toBeVisible();
    await noOverflow(page);
    await noSeriousAxe(page);
    await page.keyboard.press('Escape');
  }
  await itemCard(primary, 'Evaluasi Keamanan').getByRole('button', { name: 'Edit' }).click();
  await expect(page.getByRole('dialog', { name: 'Edit quiz' })).toBeVisible();
  await noOverflow(page);
  await page.keyboard.press('Escape');

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.getByRole('tab', { name: 'Settings' }).click();
  await expect(page.getByRole('heading', { name: 'Metadata Course' })).toBeVisible();
  await page.getByRole('tab', { name: 'Audience & Topics' }).click();
  await page.locator('section[aria-labelledby="audience-heading"] input[type="checkbox"]').first().check();
  await page.locator('section[aria-labelledby="topics-heading"] label:has(input[type="checkbox"])').first().click();
  await page.getByRole('button', { name: 'Simpan Audience & Topics' }).click();
  await expect(page.getByText('Audience dan Awareness Topics berhasil diperbarui.')).toBeVisible();

  await page.getByRole('tab', { name: 'Readiness' }).click();
  await expect(page.getByRole('heading', { name: 'Publication Blockers' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Publish Course' })).toBeEnabled();
  await page.getByRole('button', { name: 'Publish Course' }).click();
  const publish = page.getByRole('dialog', { name: 'Konfirmasi publikasi' });
  await expect(publish).toContainText('immutable');
  await publish.getByRole('button', { name: 'Publish Course' }).click();
  await expect(page.getByText('Published v1').first()).toBeVisible();
  await expect(page.getByText('Published version is immutable')).toBeVisible();
  await page.getByRole('button', { name: 'Create Draft to Edit' }).click();
  await expect(page.getByText('Draft v2').first()).toBeVisible();
  await page.getByRole('tab', { name: 'Curriculum' }).click();
  const draftPrimary = moduleCard(page, 'Modul Utama');
  await itemCard(draftPrimary, 'Artikel Aman').getByRole('button', { name: 'Edit' }).click();
  editor = page.getByRole('dialog', { name: 'Edit article' });
  const removableImage = editor.getByRole('textbox', { name: 'Konten artikel' }).locator('figure img');
  await removableImage.click();
  await editor.getByRole('button', { name: 'Hapus gambar' }).click();
  await page.getByRole('dialog', { name: 'Hapus gambar dari artikel?' }).getByRole('button', { name: 'Hapus gambar' }).click();
  await expect(removableImage).toHaveCount(0);
  await editor.getByRole('button', { name: 'Simpan article' }).click();
  await itemCard(draftPrimary, 'Artikel Aman').getByRole('button', { name: 'Edit' }).click();
  editor = page.getByRole('dialog', { name: 'Edit article' });
  await expect(editor.getByRole('textbox', { name: 'Konten artikel' }).locator('figure img')).toHaveCount(0);
  await page.keyboard.press('Escape');

  await page.getByRole('link', { name: 'Kembali ke Courses' }).click();
  await page.setViewportSize({ width: 390, height: 844 });
  await expect(page.getByRole('heading', { name: 'Course Builder QA Terverifikasi' })).toBeVisible();
  await noOverflow(page);
  await noSeriousAxe(page);
  expect(browserErrors).toEqual([]);
});
