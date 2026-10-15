import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';

const fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/course.json', 'utf-8'));

async function assertPreviewQuality(page: Page) {
  await page.waitForTimeout(300);
  await expect(page.locator('h1')).toHaveCount(1);
  for (const width of [390, 768, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  }
  const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(axe.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
}

async function setTheme(page: Page, theme: 'light' | 'dark') {
  if (await page.locator('html').getAttribute('data-theme') !== theme) {
    await page.getByRole('button', { name: 'Ganti tema' }).click();
  }
  await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
  await page.waitForTimeout(250);
}

async function acceleratePreviewVideo(page: Page) {
  return page.evaluate(async ({ courseId, versionId, videoItemId, quizItemId }) => {
    const key = `course-preview:${courseId}:${versionId}`;
    let previewState = window.sessionStorage.getItem(key);
    if (!previewState) throw new Error('Preview state was not retained by the browser.');
    const session = await window.axios.post(`/platform/courses/${courseId}/versions/${versionId}/preview/items/${videoItemId}/video/session`, { preview_state: previewState });
    previewState = session.data.preview_state;
    const eventUrl = `/platform/courses/${courseId}/versions/${versionId}/preview/items/${videoItemId}/video/events`;
    const anchor = await window.axios.post(eventUrl, {
      preview_state: previewState,
      session_id: session.data.session_id,
      sequence: 1,
      from_seconds: 0,
      to_seconds: 0,
      client_elapsed_ms: 0,
      player_state: 'playing',
    });
    await new Promise(resolve => window.setTimeout(resolve, 4_700));
    const completed = await window.axios.post(eventUrl, {
      preview_state: anchor.data.preview_state,
      session_id: session.data.session_id,
      sequence: 2,
      from_seconds: 0,
      to_seconds: 9,
      client_elapsed_ms: 4_700,
      player_state: 'ended',
    });
    window.sessionStorage.setItem(key, completed.data.preview_state);
    window.sessionStorage.setItem(`${key}:item`, String(quizItemId));

    return completed.data;
  }, { courseId: fixture.courseId, versionId: fixture.previewVersionId, videoItemId: fixture.previewVideoItemId, quizItemId: fixture.previewQuizItemId });
}

test('Platform Admin completes and resets an ephemeral Course Preview without learner persistence', async ({ page, isMobile }) => {
  test.skip(isMobile, 'The dedicated Preview matrix controls all required viewport widths.');
  test.setTimeout(180_000);
  const browserErrors: string[] = [];
  page.on('pageerror', error => browserErrors.push(`pageerror: ${error.message}`));
  page.on('response', response => { if (response.status() >= 500) browserErrors.push(`${response.status()} ${response.url()}`); });
  page.on('requestfailed', request => { if (request.failure()?.errorText !== 'net::ERR_ABORTED') browserErrors.push(`failed: ${request.url()}`); });

  await page.goto('/platform/courses');
  await expect(page.getByRole('heading', { level: 2, name: 'Courses' })).toBeVisible();
  await page.goto(`/platform/courses/${fixture.courseId}`);
  const previewLink = page.getByTestId('preview-draft');
  await expect(previewLink).toContainText('Preview Draft');
  expect(execFileSync('php', ['artisan', 'course:e2e-fixture', '--capture-preview-baseline'], {
    cwd: process.cwd(),
    env: { ...process.env, APP_ENV: 'e2e', DB_DATABASE: 'awareness_e2e', DB_OWNER_DATABASE: 'awareness_e2e' },
    encoding: 'utf-8',
  })).toContain('baseline captured');
  const popupPromise = page.waitForEvent('popup');
  await previewLink.click();
  const preview = await popupPromise;
  await preview.waitForLoadState('domcontentloaded');

  await expect(preview.getByTestId('preview-banner')).toContainText('Preview sebagai Learner');
  await expect(preview.getByRole('heading', { level: 1, name: 'Course Keamanan E2E' })).toBeVisible();
  await expect(preview.getByRole('heading', { name: 'Tentang Course ini' })).toBeVisible();
  for (const theme of ['light', 'dark']) {
    await setTheme(preview, theme as 'light' | 'dark');
    await assertPreviewQuality(preview);
  }

  await preview.getByRole('button', { name: /Lanjutkan: Kenali Risiko/ }).click();
  await expect(preview.getByRole('heading', { name: 'Kenali Risiko', exact: true })).toBeVisible();
  await expect(preview.locator('.course-article-content .callout-tip')).toContainText('Verifikasi melalui kanal resmi.');
  await expect(preview.locator('.course-article-content img')).toHaveAttribute('alt', 'Diagram verifikasi pengirim');
  await expect(preview.locator('.course-article-content figcaption')).toHaveText('Alur verifikasi aman');
  await assertPreviewQuality(preview);
  await preview.getByRole('button', { name: 'Tandai sebagai selesai' }).click();
  await preview.getByRole('button', { name: 'Lanjutkan: Respons Aman' }).click();
  await expect(preview.getByRole('heading', { name: 'Respons Aman' })).toBeVisible();
  await assertPreviewQuality(preview);

  const accelerated = await acceleratePreviewVideo(preview);
  expect(accelerated.completed).toBe(true);
  expect(accelerated.coverage_percent).toBe(90);
  await preview.reload();
  await expect(preview.getByRole('heading', { name: 'Evaluasi Akhir', exact: true })).toBeVisible();
  await assertPreviewQuality(preview);

  await preview.getByRole('button', { name: 'Mulai Quiz' }).click();
  const unsafeAnswer = preview.getByRole('radio', { name: 'Klik segera' });
  await unsafeAnswer.focus();
  await preview.keyboard.press('Space');
  await expect(unsafeAnswer).toBeChecked();
  await preview.getByRole('button', { name: 'Kirim Quiz' }).click();
  await preview.getByRole('dialog', { name: 'Kirim jawaban Quiz?' }).getByRole('button', { name: 'Kirim jawaban Quiz' }).click();
  await expect(preview.getByRole('heading', { name: 'Quiz belum lulus' })).toBeVisible();
  await preview.getByRole('button', { name: 'Coba lagi' }).click();
  const safeAnswer = preview.getByRole('radio', { name: 'Verifikasi pengirim dan laporkan' });
  await safeAnswer.focus();
  await preview.keyboard.press('Space');
  await expect(safeAnswer).toBeChecked();
  await preview.getByRole('button', { name: 'Kirim Quiz' }).click();
  await preview.getByRole('dialog', { name: 'Kirim jawaban Quiz?' }).getByRole('button', { name: 'Kirim jawaban Quiz' }).click();
  await expect(preview.getByRole('heading', { name: 'Quiz lulus' })).toBeVisible();
  await preview.getByRole('button', { name: 'Course Overview' }).click();
  await expect(preview.getByRole('heading', { name: /Selamat,/ })).toBeVisible();
  await expect(preview.getByText('Tidak ada assignment, audit lifecycle, atau sertifikat yang dibuat.')).toBeVisible();
  await assertPreviewQuality(preview);

  await preview.getByRole('button', { name: 'Reset Preview' }).click();
  await preview.getByRole('dialog', { name: 'Reset progres Preview?' }).getByRole('button', { name: 'Reset progres Preview' }).click();
  await expect(preview.getByText('0 / 3 wajib')).toBeVisible();
  await expect(preview.getByRole('heading', { name: 'Tentang Course ini' })).toBeVisible();

  await preview.getByRole('button', { name: /Lanjutkan: Kenali Risiko/ }).click();
  await preview.getByRole('button', { name: 'Tandai sebagai selesai' }).click();
  await preview.getByRole('button', { name: 'Lanjutkan: Respons Aman' }).click();
  await acceleratePreviewVideo(preview);
  await preview.reload();
  await preview.getByRole('button', { name: 'Mulai Quiz' }).click();
  await preview.getByRole('radio', { name: 'Klik segera' }).check();
  await preview.getByRole('button', { name: 'Kirim Quiz' }).click();
  await preview.getByRole('dialog', { name: 'Kirim jawaban Quiz?' }).getByRole('button', { name: 'Kirim jawaban Quiz' }).click();
  await preview.getByRole('button', { name: 'Coba lagi' }).click();
  await preview.getByRole('radio', { name: 'Klik segera' }).check();
  await preview.getByRole('button', { name: 'Kirim Quiz' }).click();
  await preview.getByRole('dialog', { name: 'Kirim jawaban Quiz?' }).getByRole('button', { name: 'Kirim jawaban Quiz' }).click();
  await expect(preview.getByText(/Admin Organisasi perlu memberi satu attempt tambahan/)).toBeVisible();
  await preview.reload();
  await expect(preview.getByRole('heading', { name: 'Quiz memerlukan perhatian' })).toBeVisible();
  await expect(preview.getByText(/Reset Preview untuk mengulang simulasi tanpa membuat grant/)).toBeVisible();
  await assertPreviewQuality(preview);

  await preview.getByRole('button', { name: 'Reset Preview' }).click();
  await preview.getByRole('dialog', { name: 'Reset progres Preview?' }).getByRole('button', { name: 'Reset progres Preview' }).click();
  await expect(preview.getByText('0 / 3 wajib')).toBeVisible();
  await preview.getByRole('link', { name: 'Keluar Preview' }).click();
  await expect(preview).toHaveURL(new RegExp(`/platform/courses/${fixture.courseId}$`));

  const verification = execFileSync('php', ['artisan', 'course:e2e-fixture', '--verify-preview'], {
    cwd: process.cwd(),
    env: { ...process.env, APP_ENV: 'e2e', DB_DATABASE: 'awareness_e2e', DB_OWNER_DATABASE: 'awareness_e2e' },
    encoding: 'utf-8',
  });
  expect(verification).toContain('counts remain unchanged');
  expect(browserErrors).toEqual([]);
});
