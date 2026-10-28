import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync } from 'node:fs';

const fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/course.json', 'utf8'));

function collectBrowserErrors(page: Page) {
  const errors: string[] = [];
  page.on('console', message => { if (message.type() === 'error') errors.push(`console: ${message.text()}`); });
  page.on('pageerror', error => errors.push(`pageerror: ${error.message}`));
  page.on('response', response => { if (response.status() >= 500) errors.push(`${response.status()} ${response.url()}`); });
  page.on('requestfailed', request => { if (request.failure()?.errorText !== 'net::ERR_ABORTED') errors.push(`failed: ${request.url()}`); });
  return errors;
}

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(fixture.password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function expectNoOverflow(page: Page) {
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
}

async function expectNoSeriousAxe(page: Page) {
  const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(result.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
}

async function switchReportView(page: Page, button: string, view: string, heading: string) {
  const responsePromise = page.waitForResponse(response => response.url().includes('/tenant/reports?') && response.url().includes(`view=${view}`));
  await page.getByRole('button', { name: button, exact: true }).click();
  const response = await responsePromise;
  await expect(page.getByRole('heading', { name: heading })).toBeVisible();
  return response;
}

test('Tenant Admin reviews deterministic Course F1 metrics and drilldown', async ({ page }) => {
  test.setTimeout(180_000);
  const browserErrors = collectBrowserErrors(page);
  await login(page, fixture.adminEmail);
  await page.goto('/tenant/reports');
  await expect(page.getByRole('heading', { name: 'Kinerja pembelajaran yang dapat ditelusuri' })).toBeVisible();

  await page.getByLabel('Dari').fill(fixture.reportingFrom);
  await page.getByLabel('Sampai').fill(fixture.reportingTo);
  await page.getByRole('button', { name: 'Terapkan' }).click();
  await expect(page).toHaveURL(new RegExp(`from=${fixture.reportingFrom}.*to=${fixture.reportingTo}`));

  const overview = page.locator('section[aria-labelledby="overview-title"]');
  const cycles = overview.locator('article').filter({ hasText: 'Siklus ditugaskan' });
  const completion = overview.locator('article').filter({ hasText: 'Penyelesaian cohort' });
  const volume = overview.locator('article').filter({ hasText: 'Course selesai' });
  await expect(cycles).toContainText('6');
  await expect(cycles).toContainText('5 learner unik');
  await expect(completion).toContainText('2 / 5 · 40.0%');
  await expect(volume).toContainText('2');

  await page.getByText('Lihat data tren dalam tabel').click();
  const januaryTrend = page.getByRole('row').filter({ hasText: 'Jan 2026' });
  await expect(januaryTrend).toContainText('6');
  await expect(januaryTrend).toContainText('2');

  await page.getByRole('button', { name: 'Course', exact: true }).click();
  const courseRow = page.getByRole('row').filter({ hasText: fixture.reportingCourseTitle });
  await expect(courseRow).toContainText('6');
  await expect(courseRow).toContainText('5');
  await expect(courseRow).toContainText('2 / 5 · 40.0%');
  await courseRow.getByRole('button', { name: 'Lihat detail' }).click();
  await expect(page.getByRole('heading', { name: fixture.reportingCourseTitle })).toBeVisible();
  await expect(page.getByText('Learner Laporan F1 1', { exact: true })).toHaveCount(2);
  await expect(page.getByText(`${fixture.reportingCourseTitle} · v1`, { exact: true })).toHaveCount(6);

  await page.getByLabel('Status saat ini').selectOption('completed');
  await expect(page.getByText('Learner Laporan F1 1', { exact: true })).toHaveCount(2);
  await expect(page.getByText('Learner Laporan F1 5', { exact: true })).toBeVisible();

  await expect(page.getByText('Pengguna Berisiko', { exact: true })).toHaveCount(0);
  await expect(page.getByText('Tingkat Risiko', { exact: true })).toHaveCount(0);
  await expect(page.getByText('Skor Kesadaran', { exact: true })).toHaveCount(0);

  for (const theme of ['light', 'dark']) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) {
      await page.getByRole('button', { name: 'Ganti tema' }).click();
    }
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await expectNoOverflow(page);
    }
    await page.waitForTimeout(250);
    await expectNoSeriousAxe(page);
  }

  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.setViewportSize({ width: 390, height: 900 });
  const apply = page.getByRole('button', { name: 'Terapkan' });
  await apply.focus();
  await expect(apply).toBeFocused();
  await expectNoOverflow(page);
  expect(browserErrors).toEqual([]);
});

test('Tenant Admin reviews Program, historical and current units, and pinned topics in F2', async ({ page }) => {
  test.setTimeout(180_000);
  const browserErrors = collectBrowserErrors(page);
  await login(page, fixture.adminEmail);
  await page.goto('/tenant/reports');
  await page.getByLabel('Dari').fill(fixture.reportingF2From);
  await page.getByLabel('Sampai').fill(fixture.reportingF2To);
  await page.getByRole('button', { name: 'Terapkan' }).click();

  await page.getByRole('button', { name: 'Program', exact: true }).click();
  const programRow = page.getByRole('row').filter({ hasText: fixture.reportingF2ProgramName });
  await expect(programRow).toContainText('3');
  await expect(programRow).toContainText('6');
  await expect(programRow).toContainText('1 / 3');
  await expect(programRow).toContainText('3 / 6');
  await expect(programRow).toContainText('1 resolusi');
  await expect(programRow).toContainText('2');
  await programRow.getByRole('button', { name: 'Detail' }).click();
  await expect(page.getByText('Ayu Program F2', { exact: true })).toBeVisible();
  await expect(page.getByText('Citra Program F2', { exact: true })).toBeVisible();
  await expect(page.getByText('Fondasi Keamanan F2 · v1', { exact: true })).toBeVisible();
  await expectNoSeriousAxe(page);

  const selectedProgramRow = page.getByRole('row').filter({ hasText: fixture.reportingF2ProgramName });
  await selectedProgramRow.getByRole('button', { name: 'Unit historis' }).click();
  await expect(page.getByRole('heading', { name: 'Dua lensa organisasi yang tidak dicampur' })).toBeVisible();
  const historicalRow = page.getByRole('row').filter({ hasText: fixture.reportingF2HistoricalUnitName });
  await expect(historicalRow).toContainText('3');
  await expect(historicalRow).toContainText('1 / 3');
  await expect(page.getByText(fixture.reportingF2CurrentFinanceName, { exact: true })).toHaveCount(0);
  await expectNoSeriousAxe(page);

  await page.getByRole('button', { name: 'Membership saat ini' }).click();
  const operationsRow = page.getByRole('row').filter({ hasText: fixture.reportingF2CurrentOperationsName });
  await expect(operationsRow).toContainText('1');
  await expect(operationsRow).toContainText('2');
  await expect(page.getByText(fixture.reportingF2CurrentFinanceName, { exact: true })).toBeVisible();
  await expectNoSeriousAxe(page);

  await page.getByRole('button', { name: 'Topik', exact: true }).click();
  const topicRow = page.getByRole('row').filter({ hasText: fixture.reportingF2TopicName });
  await expect(topicRow).toContainText('3');
  await expect(topicRow).toContainText('2 / 3');
  await topicRow.getByRole('button', { name: 'Lihat assignment' }).click();
  await expect(page.getByRole('heading', { name: `Assignment topik ${fixture.reportingF2TopicCode}` })).toBeVisible();
  await expect(page.getByText('Ayu Program F2', { exact: true })).toBeVisible();

  for (const theme of ['light', 'dark']) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) {
      await page.getByRole('button', { name: 'Ganti tema' }).click();
    }
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await expectNoOverflow(page);
    }
    await page.waitForTimeout(250);
    await expectNoSeriousAxe(page);
  }

  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.setViewportSize({ width: 390, height: 900 });
  const close = page.getByRole('button', { name: 'Tutup', exact: true });
  await close.focus();
  await expect(close).toBeFocused();
  await expectNoOverflow(page);
  expect(browserErrors).toEqual([]);
});

test('Tenant Admin reviews snapshot Paths, remediation outcomes, and the current Needs Attention queue in F3', async ({ page }) => {
  test.setTimeout(240_000);
  const browserErrors = collectBrowserErrors(page);
  await login(page, fixture.adminEmail);
  await page.setViewportSize({ width: 1440, height: 1000 });
  await page.goto('/tenant/reports');
  await page.getByLabel('Dari').fill(fixture.reportingF3From);
  await page.getByLabel('Sampai').fill(fixture.reportingF3To);
  await page.getByRole('button', { name: 'Terapkan', exact: true }).click();

  let delayPathNavigation = true;
  await page.route('**/tenant/reports?*', async route => {
    if (delayPathNavigation) {
      delayPathNavigation = false;
      await new Promise(resolve => setTimeout(resolve, 350));
    }
    await route.continue();
  });
  const pathResponse = page.waitForResponse(response => response.url().includes('/tenant/reports?') && response.url().includes('view=path'));
  await page.getByRole('button', { name: 'Path Pembelajaran' }).click();
  await expect(page.locator('.skeleton').first()).toBeVisible();
  await pathResponse;
  await page.unroute('**/tenant/reports?*');
  await expect(page.getByRole('heading', { name: 'Kinerja Path berbasis snapshot penugasan' })).toBeVisible();

  const pathRow = page.getByRole('row').filter({ hasText: fixture.reportingF3PathName });
  await expect(pathRow).toContainText('4');
  await expect(pathRow).toContainText('2');
  await expect(pathRow).toContainText('1 / 3 · 33.3%');
  await expect(pathRow).toContainText('1 administrator');
  await pathRow.getByRole('button', { name: 'Lihat assignment' }).click();
  await expect(page.getByRole('heading', { name: 'Assignment Path' })).toBeVisible();
  const historicalPath = page.locator('article').filter({ hasText: 'Learner Path Historis E2' });
  await expect(historicalPath.getByText(fixture.reportingF3PathCurrentName, { exact: true })).toHaveCount(0);
  await expect(historicalPath).toContainText(fixture.reportingF3PathName);
  await expect(historicalPath).toContainText('1 / 1 · 100.0%');
  await expect(historicalPath).toContainText(`${fixture.reportingF3TargetCourseTitle} · v1`);
  const blockedPath = page.locator('article').filter({ hasText: 'Learner Path Perlu Perhatian E2' });
  await expect(blockedPath).toContainText('Perlu perhatian administrator');
  await expectNoSeriousAxe(page);

  await switchReportView(page, 'Remediasi', 'remediation', 'Hasil pembelajaran tambahan terarah');
  const remediationSection = page.locator('section[aria-labelledby="remediation-title"]');
  await expect(remediationSection.locator('article').filter({ has: page.getByText('Diterbitkan', { exact: true }) })).toContainText('4');
  await expect(remediationSection.locator('article').filter({ has: page.getByText('Aktif', { exact: true }) })).toContainText('2');
  await expect(remediationSection.locator('article').filter({ has: page.getByText('Selesai', { exact: true }) })).toContainText('1');
  await expect(remediationSection.locator('article').filter({ has: page.getByText('Dibatalkan', { exact: true }) })).toContainText('1');
  await expect(remediationSection.locator('article').filter({ has: page.getByText('Tingkat selesai', { exact: true }) })).toContainText('1 / 3 · 33.3%');
  const sourceDistribution = remediationSection.locator('section').filter({ has: page.getByRole('heading', { name: 'Course sumber' }) });
  const targetDistribution = remediationSection.locator('section').filter({ has: page.getByRole('heading', { name: 'Course target' }) });
  await expect(sourceDistribution.locator('li').filter({ hasText: fixture.reportingF3SourceCourseTitle })).toContainText('4');
  await expect(targetDistribution.locator('li').filter({ hasText: fixture.reportingF3TargetCourseTitle })).toContainText('4');
  await expect(page.getByText('Catatan internal aktif F3', { exact: false })).toHaveCount(0);
  await expect(page.getByText('Pembatalan deterministik untuk pelaporan F3.', { exact: true })).toHaveCount(0);
  await expectNoSeriousAxe(page);

  await switchReportView(page, 'Perlu perhatian', 'needs_attention', 'Perlu perhatian administrator');
  const attentionRow = page.getByRole('row').filter({ hasText: fixture.reportingF3AttentionLearnerName });
  await expect(attentionRow).toContainText(fixture.reportingF3SourceCourseTitle);
  await expect(attentionRow).toContainText(fixture.reportingF3QuizTitle);
  await expect(attentionRow).toContainText('2 / 2');
  await expect(attentionRow).toContainText('Tambahan percobaan diberikan');
  await expect(attentionRow).toContainText(fixture.reportingF3OperationsUnitName);
  await expect(attentionRow).toContainText('Aktif');
  await expect(attentionRow.getByRole('link', { name: 'Buka assignment' })).toHaveAttribute('href', new RegExp(`/tenant/course-assignments/${fixture.reportingF3AttentionAssignmentId}$`));

  await page.getByRole('combobox', { name: 'Course', exact: true }).selectOption(String(fixture.remediationSourceCourseId));
  await page.getByRole('combobox', { name: 'Unit saat ini', exact: true }).selectOption(String(fixture.reportingF3OperationsUnitId));
  await page.getByRole('combobox', { name: 'Status remediasi', exact: true }).selectOption('active');
  await page.getByRole('button', { name: 'Terapkan filter' }).click();
  await expect.poll(() => new URL(page.url()).searchParams.get('course')).toBe(String(fixture.remediationSourceCourseId));
  expect(new URL(page.url()).searchParams.get('unit')).toBe(String(fixture.reportingF3OperationsUnitId));
  expect(new URL(page.url()).searchParams.get('attention_remediation_state')).toBe('active');
  await expect(page.getByRole('row').filter({ hasText: fixture.reportingF3AttentionLearnerName })).toBeVisible();
  const exportLink = page.getByRole('link', { name: 'Ekspor queue Perlu perhatian sebagai CSV' });
  await expect(exportLink).toBeVisible();
  await expect(exportLink).toHaveAttribute('href', new RegExp(`unit=${fixture.reportingF3OperationsUnitId}`));
  const downloadPromise = page.waitForEvent('download');
  await exportLink.click();
  const download = await downloadPromise;
  expect(download.suggestedFilename()).toMatch(/^course-needs-attention-\d{4}-\d{2}-\d{2}\.csv$/);

  for (const theme of ['light', 'dark']) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) {
      await page.getByRole('button', { name: 'Ganti tema' }).click();
    }
    for (const view of [
      { button: 'Path Pembelajaran', heading: 'Kinerja Path berbasis snapshot penugasan' },
      { button: 'Remediasi', heading: 'Hasil pembelajaran tambahan terarah' },
      { button: 'Perlu perhatian', heading: 'Perlu perhatian administrator' },
    ]) {
      await switchReportView(page, view.button, view.button === 'Path Pembelajaran' ? 'path' : view.button === 'Remediasi' ? 'remediation' : 'needs_attention', view.heading);
      for (const width of [390, 768, 1440]) {
        await page.setViewportSize({ width, height: 1000 });
        await expectNoOverflow(page);
      }
      await expectNoSeriousAxe(page);
    }
  }

  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.setViewportSize({ width: 390, height: 1000 });
  await switchReportView(page, 'Perlu perhatian', 'needs_attention', 'Perlu perhatian administrator');
  const filterButton = page.getByRole('button', { name: 'Terapkan filter' });
  await filterButton.focus();
  await expect(filterButton).toBeFocused();
  await expectNoOverflow(page);
  expect(browserErrors).toEqual([]);
});

test('Tenant Admin crosses every reporting lens without leaking view-specific filters', async ({ page }) => {
  test.setTimeout(240_000);
  const browserErrors = collectBrowserErrors(page);
  await login(page, fixture.adminEmail);
  await page.goto('/tenant/reports');
  await page.getByLabel('Dari').fill(fixture.reportingFrom);
  await page.getByLabel('Sampai').fill(fixture.reportingF3To);
  await page.getByRole('button', { name: 'Terapkan', exact: true }).click();

  await switchReportView(page, 'Course', 'course', 'Kinerja per Course');
  const courseRow = page.getByRole('row').filter({ hasText: fixture.reportingCourseTitle });
  await courseRow.getByRole('button', { name: 'Lihat detail' }).click();
  await page.getByLabel('Status saat ini').selectOption('completed');
  await expect.poll(() => new URL(page.url()).searchParams.get('status')).toBe('completed');
  expect(new URL(page.url()).searchParams.get('course')).toBe(String(fixture.reportingCourseId));

  await switchReportView(page, 'Program', 'program', 'Kinerja Program berbasis snapshot');
  await expect.poll(() => new URL(page.url()).searchParams.get('course') || null).toBeNull();
  let query = new URL(page.url()).searchParams;
  expect(query.get('from')).toBe(fixture.reportingFrom);
  expect(query.get('to')).toBe(fixture.reportingF3To);
  expect(query.get('course') || null).toBeNull();
  expect(query.get('status') || null).toBeNull();
  const programRow = page.getByRole('row').filter({ hasText: fixture.reportingF2ProgramName });
  await programRow.getByRole('button', { name: 'Detail' }).click();
  await expect(page.getByText('Ayu Program F2', { exact: true })).toBeVisible();
  await page.getByRole('row').filter({ hasText: fixture.reportingF2ProgramName }).getByRole('button', { name: 'Unit historis' }).click();
  await expect(page.getByText(fixture.reportingF2HistoricalUnitName, { exact: true })).toBeVisible();
  await page.getByRole('button', { name: 'Membership saat ini' }).click();
  await expect(page.getByText(fixture.reportingF2CurrentOperationsName, { exact: true })).toBeVisible();

  await switchReportView(page, 'Topik', 'topic', 'Cakupan taxonomy pada versi yang dipatok');
  await expect.poll(() => new URL(page.url()).searchParams.get('program') || null).toBeNull();
  query = new URL(page.url()).searchParams;
  expect(query.get('program') || null).toBeNull();
  expect(query.get('organization_mode') || null).toBeNull();
  expect(query.get('unit') || null).toBeNull();
  const topicRow = page.getByRole('row').filter({ hasText: fixture.reportingF2TopicName });
  await topicRow.getByRole('button', { name: 'Lihat assignment' }).click();
  await expect(page.getByRole('heading', { name: `Assignment topik ${fixture.reportingF2TopicCode}` })).toBeVisible();

  await switchReportView(page, 'Path Pembelajaran', 'path', 'Kinerja Path berbasis snapshot penugasan');
  await expect.poll(() => new URL(page.url()).searchParams.get('topic') || null).toBeNull();
  const pathRow = page.getByRole('row').filter({ hasText: fixture.reportingF3PathName });
  await pathRow.getByRole('button', { name: 'Lihat assignment' }).click();
  await expect(page.getByRole('heading', { name: 'Assignment Path' })).toBeVisible();

  await switchReportView(page, 'Remediasi', 'remediation', 'Hasil pembelajaran tambahan terarah');
  await expect.poll(() => new URL(page.url()).searchParams.get('path') || null).toBeNull();
  await page.getByLabel('Status remediasi').selectOption('active');
  await expect.poll(() => new URL(page.url()).searchParams.get('remediation_status')).toBe('active');

  await switchReportView(page, 'Perlu perhatian', 'needs_attention', 'Perlu perhatian administrator');
  await expect.poll(() => new URL(page.url()).searchParams.get('remediation_status') || null).toBeNull();
  await page.getByRole('combobox', { name: 'Course', exact: true }).selectOption(String(fixture.remediationSourceCourseId));
  await page.getByRole('combobox', { name: 'Unit saat ini', exact: true }).selectOption(String(fixture.reportingF3OperationsUnitId));
  await page.getByRole('combobox', { name: 'Status remediasi', exact: true }).selectOption('active');
  await page.getByRole('button', { name: 'Terapkan filter' }).click();
  await expect(page.getByRole('row').filter({ hasText: fixture.reportingF3AttentionLearnerName })).toBeVisible();

  await switchReportView(page, 'Ringkasan', 'overview', 'Ringkasan organisasi');
  await expect.poll(() => new URL(page.url()).searchParams.get('course') || null).toBeNull();
  query = new URL(page.url()).searchParams;
  expect(query.get('from')).toBe(fixture.reportingFrom);
  expect(query.get('to')).toBe(fixture.reportingF3To);
  for (const parameter of ['course', 'unit', 'attention_remediation_state']) {
    expect(query.get(parameter) || null).toBeNull();
  }
  await expect(page.getByText('Siklus ditugaskan', { exact: true })).toBeVisible();
  expect(browserErrors).toEqual([]);
});

test('Tenant Admin without F3 data sees empty and validation states without CSV entitlement', async ({ page }) => {
  test.setTimeout(120_000);
  const browserErrors = collectBrowserErrors(page);
  await login(page, fixture.emptyAdminEmail);
  await page.goto('/tenant/reports');

  await page.getByRole('button', { name: 'Path Pembelajaran' }).click();
  await expect(page.getByText('Belum ada Path yang ditugaskan dalam rentang ini.')).toBeVisible();
  await page.getByRole('button', { name: 'Remediasi', exact: true }).click();
  await expect(page.getByText('Belum ada distribusi Course sumber.')).toBeVisible();
  await expect(page.getByText('Belum ada remediasi pada rentang dan status ini.')).toBeVisible();
  await page.getByRole('button', { name: 'Perlu perhatian', exact: true }).click();
  await expect(page.getByText('Tidak ada assignment yang saat ini memerlukan perhatian administrator.')).toBeVisible();
  await expect(page.getByRole('link', { name: 'Ekspor queue Perlu perhatian sebagai CSV' })).toHaveCount(0);

  await page.getByLabel('Dari').fill('2026-02-01');
  await page.getByLabel('Sampai').fill('2026-01-01');
  await page.getByRole('button', { name: 'Terapkan', exact: true }).click();
  await expect(page.getByText('Filter belum dapat diterapkan. Periksa kembali rentang tanggal yang dipilih.')).toBeVisible();
  await expect(page.getByText('Queue belum dapat ditampilkan karena filter tidak valid.')).toBeVisible();
  await expectNoSeriousAxe(page);
  expect(browserErrors).toEqual([]);
});
