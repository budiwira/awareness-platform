import { expect, test, type Locator, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync } from 'fs';

const fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/course.json', 'utf-8'));

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(fixture.password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function noOverflow(page: Page) {
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
}

async function verifyResponsiveSurface(page: Page) {
  for (const width of [390, 768, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    await noOverflow(page);
  }
}

async function noSeriousAxe(page: Page) {
  await page.waitForTimeout(300);
  const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(result.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
}

async function verifyDialogFocusTrap(page: Page, dialog: Locator) {
  for (let index = 0; index < 6; index += 1) {
    await page.keyboard.press('Tab');
    expect(await dialog.evaluate(element => element.contains(document.activeElement))).toBe(true);
  }
}

test('Tugaskan Course CTA opens prerequisite guidance when no learner or entitled Course exists', async ({ page, isMobile }) => {
  test.skip(isMobile, 'The dedicated responsive matrix runs in the desktop project.');
  await login(page, fixture.emptyAdminEmail);
  await page.goto('/tenant/course-assignments');

  const assignTrigger = page.getByRole('button', { name: 'Tugaskan Course', exact: true });
  await expect(assignTrigger).toBeEnabled();
  await assignTrigger.click();

  const assign = page.getByRole('dialog', { name: 'Tugaskan Course' });
  await expect(assign).toBeVisible();
  await expect(assign.getByText('Belum ada Course yang dapat ditugaskan.', { exact: true })).toBeVisible();
  await expect(assign.getByText('Pastikan Package organisasi memiliki Course aktif yang sudah dipublikasikan.', { exact: true })).toBeVisible();
  await expect(assign.getByText('Belum ada learner aktif yang dapat menerima Course.', { exact: true })).toBeVisible();
  await expect(assign.getByText('Buat atau aktifkan akun learner terlebih dahulu.', { exact: true })).toBeVisible();
  await expect(assign.getByRole('button', { name: 'Tugaskan Course', exact: true })).toHaveCount(0);
  await noSeriousAxe(page);
});

test('Tenant Admin and learner complete the secure Course journey through certificate', async ({ page, isMobile }) => {
  test.skip(isMobile, 'The dedicated responsive matrix runs in the desktop project.');
  test.setTimeout(180_000);
  const browserErrors: string[] = [];
  page.on('pageerror', error => browserErrors.push(`pageerror: ${error.message}`));
  page.on('response', response => { if (response.status() >= 500) browserErrors.push(`${response.status()} ${response.url()}`); });
  page.on('requestfailed', request => { if (request.failure()?.errorText !== 'net::ERR_ABORTED') browserErrors.push(`failed: ${request.url()}`); });

  await login(page, fixture.adminEmail);
  await page.goto('/tenant/course-assignments');
  await verifyResponsiveSurface(page);
  const assignTrigger = page.getByRole('button', { name: 'Tugaskan Course' });
  await assignTrigger.click();
  const assign = page.getByRole('dialog', { name: 'Tugaskan Course' });
  await verifyResponsiveSurface(page);
  await noSeriousAxe(page);
  await verifyDialogFocusTrap(page, assign);
  await page.keyboard.press('Escape');
  await expect(assign).not.toBeVisible();
  await expect(assignTrigger).toBeFocused();
  await assignTrigger.click();
  await assign.getByLabel('Learner aktif').selectOption({ label: 'E2E Course Learner — course-learner@e2e.local' });
  await assign.getByLabel('Course yang tersedia').selectOption({ label: 'Course Keamanan E2E — v1' });
  await assign.getByRole('button', { name: 'Tugaskan Course', exact: true }).click();
  await expect(assign).not.toBeVisible();
  await expect(page.getByText('Course berhasil ditugaskan.', { exact: true })).toBeVisible();
  await expect(page.getByRole('cell', { name: 'E2E Course Learner' })).toBeVisible();

  await assignTrigger.click();
  await assign.getByLabel('Learner aktif').selectOption({ label: 'E2E Course Learner — course-learner@e2e.local' });
  await assign.getByLabel('Course yang tersedia').selectOption({ label: 'Course Keamanan E2E — v1' });
  await assign.getByRole('button', { name: 'Tugaskan Course', exact: true }).click();
  await expect(assign.locator('#assign-course-error')).toContainText('Course sudah pernah ditugaskan dan belum dibatalkan.');
  await expect(assign).toBeVisible();
  await page.keyboard.press('Escape');

  await login(page, fixture.learnerEmail);
  await page.goto('/me/courses');
  const courseCard = page.locator('article').filter({ hasText: 'Course Keamanan E2E' });
  const continueLink = courseCard.getByRole('link', { name: /Lanjutkan belajar/ });
  const href = await continueLink.getAttribute('href');
  const assignmentId = Number(href?.match(/courses\/(\d+)\//)?.[1]);
  expect(assignmentId).toBeGreaterThan(0);
  await continueLink.click();
  await expect(page.getByRole('heading', { name: 'Kenali Risiko', exact: true })).toBeVisible();
  await expect(page.locator('.course-article-content .callout-tip')).toContainText('Verifikasi melalui kanal resmi.');
  await expect(page.locator('.course-article-content img')).toHaveAttribute('alt', 'Diagram verifikasi pengirim');
  await expect(page.locator('.course-article-content figcaption')).toHaveText('Alur verifikasi aman');
  await verifyResponsiveSurface(page);
  await noSeriousAxe(page);
  await page.getByRole('button', { name: 'Tandai sebagai selesai' }).click();
  await page.getByRole('link', { name: /Lanjutkan: Respons Aman/ }).click();
  await expect(page.getByRole('heading', { name: 'Respons Aman' })).toBeVisible();
  await verifyResponsiveSurface(page);
  await noSeriousAxe(page);
  const accelerated = await page.evaluate(async ({ assignmentId, videoItemId }) => {
    const response = await window.axios.post(`/me/courses/${assignmentId}/items/${videoItemId}/video/e2e-complete`);

    return { status: response.status, data: response.data };
  }, { assignmentId, videoItemId: fixture.videoItemId });
  expect(accelerated.status, JSON.stringify(accelerated.data)).toBe(200);
  await page.reload();
  await expect(page.getByText('90.00%')).toBeVisible();
  await page.getByRole('link', { name: 'Materi berikutnya' }).click();
  await page.getByRole('button', { name: 'Mulai Quiz' }).click();
  await verifyResponsiveSurface(page);
  await noSeriousAxe(page);
  const unsafeAnswer = page.getByRole('radio', { name: 'Klik segera' });
  await unsafeAnswer.focus();
  await page.keyboard.press('Space');
  await expect(unsafeAnswer).toBeChecked();
  await page.getByRole('button', { name: 'Kirim Quiz' }).click();
  await page.getByRole('dialog', { name: 'Kirim jawaban Quiz?' }).getByRole('button', { name: 'Kirim jawaban Quiz' }).click();
  await expect(page.getByRole('heading', { name: 'Quiz belum lulus' })).toBeVisible();
  await verifyResponsiveSurface(page);
  await noSeriousAxe(page);

  await login(page, fixture.adminEmail);
  await page.goto('/tenant/course-assignments/needs-attention');
  const blockedRow = page.getByRole('row').filter({ hasText: 'E2E Course Learner' });
  await expect(blockedRow).toContainText('1 / 1');
  await verifyResponsiveSurface(page);
  const grantTrigger = blockedRow.getByRole('button', { name: 'Beri 1 attempt' });
  await grantTrigger.click();
  const grant = page.getByRole('dialog', { name: 'Beri 1 attempt tambahan' });
  await verifyResponsiveSurface(page);
  await noSeriousAxe(page);
  await verifyDialogFocusTrap(page, grant);
  await page.keyboard.press('Escape');
  await expect(grant).not.toBeVisible();
  await expect(grantTrigger).toBeFocused();
  await grantTrigger.click();
  await grant.getByLabel('Alasan pemberian attempt').fill('Learner telah menyelesaikan remediasi terarah.');
  await grant.getByRole('button', { name: 'Konfirmasi +1 attempt' }).click();
  await expect(page.getByText('Tidak ada Quiz yang terblokir')).toBeVisible();

  await login(page, fixture.learnerEmail);
  await page.goto(`/me/courses/${assignmentId}/items/${fixture.quizItemId}`);
  await page.getByRole('button', { name: 'Mulai Quiz' }).click();
  const safeAnswer = page.getByRole('radio', { name: 'Verifikasi pengirim dan laporkan' });
  await safeAnswer.focus();
  await page.keyboard.press('Space');
  await expect(safeAnswer).toBeChecked();
  await page.getByRole('button', { name: 'Kirim Quiz' }).click();
  await page.getByRole('dialog', { name: 'Kirim jawaban Quiz?' }).getByRole('button', { name: 'Kirim jawaban Quiz' }).click();
  await expect(page.getByRole('heading', { name: 'Quiz lulus' })).toBeVisible();
  await verifyResponsiveSurface(page);
  await noSeriousAxe(page);
  await page.goto(`/me/courses/${assignmentId}`);
  await expect(page.getByRole('heading', { name: /Selamat, E2E Course Learner/ })).toBeVisible();
  await verifyResponsiveSurface(page);
  await noSeriousAxe(page);
  await page.getByRole('link', { name: 'Lihat sertifikat' }).click();
  await expect(page.getByRole('heading', { name: 'Sertifikat Penyelesaian' })).toBeVisible();
  const certificate = page.getByRole('article');
  await expect(certificate.getByText('E2E Course Learner', { exact: true })).toBeVisible();
  await expect(certificate.getByText('Course Keamanan E2E', { exact: true })).toBeVisible();
  await verifyResponsiveSurface(page);
  await page.emulateMedia({ media: 'print' });
  await noOverflow(page);
  await page.emulateMedia({ media: 'screen' });
  await noSeriousAxe(page);
  expect(browserErrors).toEqual([]);
});

test('Course production surfaces reflow at 390, 768 and 1440 in light and dark modes', async ({ page, isMobile }) => {
  test.skip(isMobile, 'Viewport coverage is explicitly controlled by this test.');
  test.setTimeout(120_000);
  await login(page, fixture.adminEmail);
  const paths = ['/tenant/course-assignments', '/tenant/course-assignments/needs-attention', `/tenant/course-assignments/${fixture.existingAssignmentId}`];
  for (const theme of ['light', 'dark']) {
    for (const path of paths) {
      await page.goto(path);
      if (await page.locator('html').getAttribute('data-theme') !== theme) await page.getByRole('button', { name: 'Ganti tema' }).click();
      for (const width of [390, 768, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        await noOverflow(page);
      }
      await noSeriousAxe(page);
    }
  }

  await page.goto(`/tenant/course-assignments/${fixture.existingAssignmentId}`);
  const cancelTrigger = page.getByRole('button', { name: 'Batalkan penugasan' });
  await cancelTrigger.click();
  const cancelDialog = page.getByRole('dialog', { name: 'Batalkan penugasan?' });
  await verifyResponsiveSurface(page);
  await noSeriousAxe(page);
  await verifyDialogFocusTrap(page, cancelDialog);
  await page.keyboard.press('Escape');
  await expect(cancelDialog).not.toBeVisible();
  await expect(cancelTrigger).toBeFocused();

  await login(page, 'course-existing@e2e.local');
  for (const theme of ['light', 'dark']) {
    for (const path of ['/me/courses', `/me/courses/${fixture.existingAssignmentId}`]) {
      await page.goto(path);
      if (await page.locator('html').getAttribute('data-theme') !== theme) await page.getByRole('button', { name: 'Ganti tema' }).click();
      for (const width of [390, 768, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        await noOverflow(page);
      }
      await noSeriousAxe(page);
    }
  }
});
