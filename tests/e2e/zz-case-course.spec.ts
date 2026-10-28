import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync } from 'node:fs';
import { runCourseFixtureCommand } from './course-fixture-command';

const fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/course.json', 'utf-8'));

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(fixture.password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function assertQuality(page: Page) {
  await page.waitForFunction(() => document.getAnimations().every(animation => animation.playState === 'finished'));
  for (const width of [390, 768, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
    expect(result.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
  }
}

async function setTheme(page: Page, theme: 'light' | 'dark') {
  if (await page.locator('html').getAttribute('data-theme') !== theme) {
    await page.getByRole('button', { name: 'Ganti tema' }).click();
  }
  await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
  await page.waitForFunction(() => document.getAnimations().every(animation => animation.playState === 'finished'));
}

test('Case Study Builder, Preview, and learner flow stay authoritative and accessible', async ({ page }, testInfo) => {
  test.setTimeout(180_000);
  const browserErrors: string[] = [];
  page.on('pageerror', error => browserErrors.push(`pageerror: ${error.message}`));
  page.on('response', response => { if (response.status() >= 500) browserErrors.push(`${response.status()} ${response.url()}`); });
  page.on('requestfailed', request => { if (request.failure()?.errorText !== 'net::ERR_ABORTED') browserErrors.push(`failed: ${request.url()}`); });

  await page.goto(`/platform/courses/${fixture.caseBuilderCourseId}/curriculum`);
  await page.getByRole('button', { name: 'Case Study', exact: true }).click();
  const newEditor = page.getByRole('dialog', { name: 'Add case_study' });
  await newEditor.getByLabel('Judul item').fill('Draf Persisten E2E');
  await newEditor.getByLabel('Estimasi durasi (detik)').fill('180');
  await newEditor.getByRole('button', { name: 'Simpan case_study' }).click();
  await expect(page.getByRole('heading', { name: 'Draf Persisten E2E' })).toBeVisible();

  await page.getByRole('tab', { name: 'Readiness' }).click();
  await expect(page.getByText('Case Study wajib memiliki sedikitnya satu adegan.').first()).toBeVisible();
  await expect(page.getByRole('button', { name: 'Publish Course' })).toBeDisabled();
  await page.getByRole('tab', { name: 'Curriculum' }).click();
  const persistedDraft = page.getByRole('heading', { name: 'Draf Persisten E2E' }).locator('xpath=ancestor::article[1]');
  await expect(persistedDraft).toBeVisible();
  await persistedDraft.getByRole('button', { name: 'Delete' }).click();
  await page.getByRole('dialog', { name: 'Konfirmasi delete' }).getByRole('button', { name: 'Delete' }).click();
  await expect(page.getByRole('heading', { name: 'Draf Persisten E2E' })).toHaveCount(0);

  const item = page.getByRole('heading', { name: 'Respons Phishing E2E', exact: true }).locator('xpath=ancestor::article[1]');
  await item.getByRole('button', { name: 'Edit', exact: true }).click();
  const editor = page.getByRole('dialog', { name: 'Edit case_study' });
  await expect(editor.getByText('Belum siap terbit')).toBeVisible();
  await editor.getByLabel('Situasi').fill('Email mendesak meminta kata sandi.');
  await editor.getByRole('textbox', { name: 'Opsi 1', exact: true }).fill('Laporkan melalui kanal resmi.');
  await editor.getByRole('textbox', { name: 'Opsi 2', exact: true }).fill('Klik tautan dan kirim kata sandi.');
  await editor.getByRole('textbox', { name: 'Feedback edukatif' }).nth(0).fill('Tindakan paling aman.');
  await editor.getByRole('textbox', { name: 'Feedback edukatif' }).nth(1).fill('Kredensial tidak boleh dibagikan.');
  await editor.getByLabel('Kualitas').selectOption('poor');
  await Promise.all([
    page.waitForResponse(response => response.url().includes('/case-study/scenes') && response.request().method() === 'POST' && response.status() < 400),
    editor.getByRole('button', { name: 'Tambah adegan', exact: true }).click(),
  ]);
  await expect(editor.getByText('Siap terbit')).toBeVisible();
  await expect(editor.getByText('Email mendesak meminta kata sandi.')).toBeVisible();
  await editor.getByRole('button', { name: 'Pindahkan opsi 2 ke atas' }).focus();
  await page.keyboard.press('Enter');
  await expect(editor.getByText('Klik tautan dan kirim kata sandi.')).toBeVisible();

  const importButton = page.getByRole('button', { name: 'Impor Case Study Legacy' });
  await editor.getByRole('button', { name: 'Simpan case_study' }).click();
  await expect(editor).toBeHidden();
  await importButton.press('Enter');
  const importDialog = page.getByRole('dialog', { name: 'Impor Case Study Legacy' });
  await expect(importDialog).toContainText('Riwayat submission, keputusan learner, skor, dan completion legacy tidak ikut dipindahkan.');
  await page.locator('select#legacy-case-study').selectOption(String(fixture.validLegacyCaseStudyId));
  await importDialog.getByRole('button', { name: 'Impor sebagai konten Course' }).click();
  await expect(importDialog).toBeHidden();
  await expect(page.getByRole('heading', { name: 'Legacy Phishing E2E Valid' })).toBeVisible();

  await importButton.click();
  await page.locator('select#legacy-case-study').selectOption(String(fixture.validLegacyCaseStudyId));
  await importDialog.getByRole('button', { name: 'Impor sebagai konten Course' }).click();
  await expect(importDialog.getByText(/sudah pernah di-clone/)).toBeVisible();
  await importDialog.getByRole('button', { name: 'Batal' }).click();
  await expect(page.getByRole('heading', { name: 'Legacy Phishing E2E Valid' })).toHaveCount(1);

  await importButton.click();
  await page.locator('select#legacy-case-study').selectOption(String(fixture.invalidLegacyCaseStudyId));
  await importDialog.getByRole('button', { name: 'Impor sebagai konten Course' }).click();
  await expect(importDialog.getByText(/2 sampai 4 opsi/)).toBeVisible();
  await importDialog.getByRole('button', { name: 'Batal' }).click();
  await expect(page.getByRole('heading', { name: 'Legacy Phishing E2E Invalid' })).toHaveCount(0);

  for (const theme of ['light', 'dark'] as const) {
    await setTheme(page, theme);
    await assertQuality(page);
  }

  expect(runCourseFixtureCommand('--capture-preview-baseline')).toContain('baseline captured');
  await page.goto(`/platform/courses/${fixture.caseBuilderCourseId}/versions/${fixture.caseBuilderVersionId}/preview`);
  await page.getByRole('button', { name: 'Lanjutkan Preview' }).click();
  await expect(page.getByText('Kredensial tidak boleh dibagikan.')).toHaveCount(0);
  const unsafePreview = page.getByRole('radio', { name: 'Klik tautan dan kirim kata sandi.' });
  await unsafePreview.focus();
  await page.keyboard.press('Space');
  await page.getByRole('button', { name: 'Kirim keputusan', exact: true }).click();
  await page.getByRole('dialog', { name: 'Kirim keputusan Case Study?' }).getByRole('button', { name: 'Kirim keputusan', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Review keputusan' })).toBeVisible();
  await expect(page.getByText('Skor pembelajaran')).toContainText('0 / 100');
  await expect(page.getByText('Kredensial tidak boleh dibagikan.')).toBeVisible();
  await expect(page.getByText('tidak ada status lulus atau gagal')).toBeVisible();
  await assertQuality(page);
  await page.getByRole('button', { name: 'Reset Preview' }).click();
  await page.getByRole('dialog', { name: 'Reset progres Preview?' }).getByRole('button', { name: 'Reset progres Preview' }).click();
  await page.getByRole('button', { name: 'Lanjutkan Preview' }).click();
  await expect(page.getByRole('button', { name: 'Kirim keputusan', exact: true })).toBeDisabled();
  expect(runCourseFixtureCommand('--verify-preview')).toContain('remain unchanged');

  await page.goto(`/platform/courses/${fixture.caseBuilderCourseId}/awareness`);
  await page.locator('section[aria-labelledby="audience-heading"] input[type="checkbox"]').first().check();
  await page.locator('section[aria-labelledby="topics-heading"] label:has(input[type="checkbox"])').first().click();
  await page.getByRole('button', { name: 'Simpan Audience & Topics' }).click();
  await expect(page.getByText('Audience dan Awareness Topics berhasil diperbarui.')).toBeVisible();

  await page.goto(`/platform/courses/${fixture.caseBuilderCourseId}/readiness`);
  await expect(page.getByText('Tidak ada blocker. Draft memenuhi syarat publikasi.')).toBeVisible();
  await page.getByRole('button', { name: 'Publish Course' }).click();
  await page.getByRole('dialog', { name: 'Konfirmasi publikasi' }).getByRole('button', { name: 'Publish Course' }).click();
  await expect(page.getByText('Published version is immutable')).toBeVisible();
  await page.getByRole('tab', { name: 'Curriculum' }).click();
  await expect(page.getByText('Published curriculum is immutable')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Case Study', exact: true })).toHaveCount(0);
  await page.getByRole('tab', { name: 'Overview' }).click();
  await page.getByRole('button', { name: 'Create Draft to Edit' }).click();
  await expect(page.getByText('Editing Draft v2 berdasarkan Published v1.')).toBeVisible();
  await page.getByRole('tab', { name: 'Curriculum' }).click();
  await expect(page.getByRole('heading', { name: 'Respons Phishing E2E', exact: true })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Legacy Phishing E2E Valid' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Edit', exact: true }).first()).toBeVisible();

  await login(page, fixture.caseLearnerEmail);
  await page.goto(`/me/courses/${fixture.caseAssignmentId}/items/${fixture.caseRuntimeItemId}`);
  await expect(page.getByText('Token yang terekspos harus segera dicabut.')).toHaveCount(0);
  await expect(page.getByTestId('case-study-experience')).toBeVisible();
  await setTheme(page, 'light');
  await page.setViewportSize({ width: 390, height: 900 });
  await page.screenshot({ path: testInfo.outputPath('imp6-case-study-light-390.png'), fullPage: true });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.screenshot({ path: testInfo.outputPath('imp6-case-study-light-1440.png'), fullPage: true });
  await page.getByRole('radio', { name: 'Biarkan token tetap aktif.' }).check();
  await expect(page.getByRole('radio', { name: 'Biarkan token tetap aktif.' }).locator('xpath=ancestor::label[1]')).toHaveClass(/case-runtime-option-selected/);
  await page.getByRole('button', { name: 'Kirim keputusan', exact: true }).click();
  const confirmation = page.getByRole('dialog', { name: 'Kirim keputusan Case Study?' });
  await expect(confirmation).toContainText('tidak dapat diubah');
  await confirmation.getByRole('button', { name: 'Kirim keputusan', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Review keputusan' })).toBeVisible();
  await expect(page.getByText('Skor pembelajaran')).toContainText('0 / 100');
  await expect(page.getByText('Pilihan Anda')).toBeVisible();
  await expect(page.getByText('Best response')).toBeVisible();
  await assertQuality(page);

  const replay = await page.evaluate(async ({ assignmentId, itemId, sceneId, optionId }) => {
    const { data } = await window.axios.post(`/me/courses/${assignmentId}/items/${itemId}/case-study/submit`, {
      decisions: [{ scene_id: sceneId, selected_option_id: optionId }],
    });
    return data;
  }, { assignmentId: fixture.caseAssignmentId, itemId: fixture.caseRuntimeItemId, sceneId: fixture.caseRuntimeSceneId, optionId: fixture.caseRuntimePoorOptionId });
  expect(replay.state).toBe('completed');
  await page.getByRole('link', { name: 'Keluar Course' }).click();
  await expect(page.getByRole('link', { name: 'Lihat sertifikat' })).toBeVisible();

  await login(page, fixture.learnerEmail);
  const denied = await page.evaluate(async ({ assignmentId, itemId }) => {
    try {
      await window.axios.get(`/me/courses/${assignmentId}/items/${itemId}/case-study`);
      return 200;
    } catch (error: any) {
      return error.response?.status ?? 0;
    }
  }, { assignmentId: fixture.caseAssignmentId, itemId: fixture.caseRuntimeItemId });
  expect(denied).toBe(404);
  expect(browserErrors).toEqual([]);
});

test('Case Study unknown submission outcome reconciles to canonical completion', async ({ page }) => {
  test.setTimeout(90_000);
  await login(page, fixture.caseUnknownLearnerEmail);
  await page.goto(`/me/courses/${fixture.caseUnknownAssignmentId}/items/${fixture.caseRuntimeItemId}`);
  await page.getByRole('radio', { name: 'Biarkan token tetap aktif.' }).check();

  const submitUrl = `**/me/courses/${fixture.caseUnknownAssignmentId}/items/${fixture.caseRuntimeItemId}/case-study/submit`;
  await page.route(submitUrl, async route => {
    await route.fetch();
    await route.abort('failed');
  }, { times: 1 });
  await page.getByRole('button', { name: 'Kirim keputusan', exact: true }).click();
  await page.getByRole('dialog', { name: 'Kirim keputusan Case Study?' }).getByRole('button', { name: 'Kirim keputusan', exact: true }).click();
  await expect(page.getByText('Status pengiriman belum dapat dipastikan.')).toBeVisible();
  await expect(page.getByRole('dialog', { name: 'Kirim keputusan Case Study?' })).toBeHidden();
  await page.getByRole('button', { name: 'Periksa status terbaru' }).click();
  await expect(page.getByRole('heading', { name: 'Review keputusan' })).toBeVisible();
  await page.reload();
  await expect(page.getByRole('heading', { name: 'Review keputusan' })).toBeVisible();
  await page.getByRole('link', { name: 'Keluar Course' }).click();
  await expect(page.getByRole('link', { name: 'Lihat sertifikat' })).toBeVisible();
  await assertQuality(page);
});

test('Case Study completion unlocks the next required item from server state', async ({ page }) => {
  test.setTimeout(90_000);
  await login(page, fixture.caseSequentialLearnerEmail);
  await page.goto(`/me/courses/${fixture.caseSequentialAssignmentId}/items/${fixture.caseSequentialItemId}`);
  await page.getByRole('button', { name: 'Daftar materi' }).click();
  let contentsDrawer = page.getByRole('dialog', { name: 'Daftar materi' });
  const futureItem = contentsDrawer.getByText('Panduan Lanjutan E2E', { exact: true });
  await expect(futureItem.locator('xpath=ancestor::div[@aria-disabled="true"]')).toBeVisible();
  await contentsDrawer.getByRole('button', { name: 'Tutup daftar materi' }).click();
  await page.getByRole('radio', { name: 'Abaikan aktivitas tersebut.' }).check();
  await page.getByRole('button', { name: 'Kirim keputusan', exact: true }).click();
  const confirmation = page.getByRole('dialog', { name: 'Kirim keputusan Case Study?' });
  let submissionRequests = 0;
  let releaseSubmission: (() => void) | undefined;
  const submissionGate = new Promise<void>(resolve => { releaseSubmission = resolve; });
  const submitUrl = `**/me/courses/${fixture.caseSequentialAssignmentId}/items/${fixture.caseSequentialItemId}/case-study/submit`;
  await page.route(submitUrl, async route => {
    submissionRequests += 1;
    await submissionGate;
    await route.continue();
  }, { times: 1 });

  await page.keyboard.press('Escape');
  await expect(confirmation).toBeHidden();
  expect(submissionRequests).toBe(0);

  await page.getByRole('button', { name: 'Kirim keputusan', exact: true }).focus();
  await page.keyboard.press('Enter');
  const confirmSubmit = confirmation.getByRole('button', { name: 'Kirim keputusan', exact: true });
  await confirmSubmit.focus();
  await page.keyboard.press('Enter');
  await expect(confirmation.getByRole('button', { name: 'Mengirim keputusan…' })).toBeDisabled();
  await expect.poll(() => submissionRequests).toBe(1);
  await page.keyboard.press('Escape');
  await expect(confirmation).toBeVisible();
  releaseSubmission?.();
  await expect(page.getByRole('heading', { name: 'Review keputusan' })).toBeVisible();
  await page.reload();
  await page.getByRole('button', { name: 'Daftar materi' }).click();
  contentsDrawer = page.getByRole('dialog', { name: 'Daftar materi' });
  await expect(contentsDrawer.getByRole('link', { name: /Panduan Lanjutan E2E/ })).toHaveAttribute('href', new RegExp(`/items/${fixture.caseSequentialArticleItemId}$`));
  await expect(page.getByRole('link', { name: 'Lihat sertifikat' })).toHaveCount(0);
});
