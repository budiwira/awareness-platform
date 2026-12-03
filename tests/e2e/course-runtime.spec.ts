import { expect, test, type Locator, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync } from 'fs';
import { ageCourseVideoSession, runCourseFixtureCommand } from './course-fixture-command';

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

function parseRgb(color: string): [number, number, number] {
  const channels = color.match(/[\d.]+/g)?.slice(0, 3).map(Number);
  if (!channels || channels.length !== 3) throw new Error(`Unsupported computed color: ${color}`);
  return channels as [number, number, number];
}

function relativeLuminance(color: string): number {
  const channels = parseRgb(color).map(channel => {
    const value = channel / 255;
    return value <= 0.03928 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
  });
  return (0.2126 * channels[0]) + (0.7152 * channels[1]) + (0.0722 * channels[2]);
}

async function expectReadableQuizOption(option: Locator) {
  const colors = await option.evaluate(element => {
    const text = element.querySelector('span:last-child');
    if (!text) throw new Error('Quiz option text is missing.');

    const parseColor = (value: string): [number, number, number, number] => {
      const channels = value.match(/[\d.]+/g)?.map(Number) ?? [];
      return [channels[0] ?? 0, channels[1] ?? 0, channels[2] ?? 0, channels[3] ?? 1];
    };
    const over = (foreground: [number, number, number, number], background: [number, number, number, number]): [number, number, number, number] => {
      const alpha = foreground[3] + (background[3] * (1 - foreground[3]));
      if (alpha === 0) return [0, 0, 0, 0];
      return [
        ((foreground[0] * foreground[3]) + (background[0] * background[3] * (1 - foreground[3]))) / alpha,
        ((foreground[1] * foreground[3]) + (background[1] * background[3] * (1 - foreground[3]))) / alpha,
        ((foreground[2] * foreground[3]) + (background[2] * background[3] * (1 - foreground[3]))) / alpha,
        alpha,
      ];
    };
    let effectiveBackground: [number, number, number, number] = [0, 0, 0, 0];
    for (let current: Element | null = element; current; current = current.parentElement) {
      effectiveBackground = over(effectiveBackground, parseColor(getComputedStyle(current).backgroundColor));
      if (effectiveBackground[3] >= 1) break;
    }

    return {
      background: `rgb(${effectiveBackground.slice(0, 3).map(Math.round).join(', ')})`,
      foreground: getComputedStyle(text).color,
    };
  });
  const lighter = Math.max(relativeLuminance(colors.background), relativeLuminance(colors.foreground));
  const darker = Math.min(relativeLuminance(colors.background), relativeLuminance(colors.foreground));
  const ratio = (lighter + 0.05) / (darker + 0.05);

  expect(ratio, `Quiz option contrast ${JSON.stringify(colors)}`).toBeGreaterThanOrEqual(4.5);
}

async function setTheme(page: Page, theme: 'light' | 'dark') {
  if (await page.locator('html').getAttribute('data-theme') === theme) return;

  const directToggle = page.getByRole('button', { name: 'Ganti tema' });
  if (await directToggle.count()) {
    await directToggle.click();
    return;
  }

  await page.getByRole('button', { name: 'Buka menu akun' }).click();
  await page.getByRole('menuitem', { name: theme === 'dark' ? 'Gunakan tema gelap' : 'Gunakan tema terang' }).click();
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

test('learner Video exposes accessible states, playback speed and stable retry after controlled media failure', async ({ page, isMobile }) => {
  test.skip(isMobile, 'The dedicated Video matrix controls all required viewport widths.');
  test.setTimeout(120_000);
  const unexpectedErrors: string[] = [];
  page.on('console', message => {
    if (message.type() === 'error' && !message.text().includes('net::ERR_FAILED')) unexpectedErrors.push(`console: ${message.text()}`);
  });
  page.on('pageerror', error => unexpectedErrors.push(`pageerror: ${error.message}`));
  page.on('response', response => { if (response.status() >= 500) unexpectedErrors.push(`${response.status()} ${response.url()}`); });

  await login(page, 'course-existing@e2e.local');
  await page.goto(`/me/courses/${fixture.existingAssignmentId}/items/${fixture.articleItemId}`);
  const completeArticle = page.getByRole('button', { name: 'Tandai sebagai selesai' });
  if (await completeArticle.isVisible()) {
    const completionResponse = page.waitForResponse(response =>
      response.request().method() === 'POST'
      && response.url().endsWith(`/me/courses/${fixture.existingAssignmentId}/items/${fixture.articleItemId}/complete`),
    );
    await completeArticle.click();
    expect([302, 303]).toContain((await completionResponse).status());
  }

  let mediaAttempts = 0;
  await page.route('**/course-media/*', async route => {
    if (route.request().resourceType() !== 'media') return route.continue();
    mediaAttempts += 1;
    await new Promise(resolve => setTimeout(resolve, mediaAttempts === 1 ? 700 : 2500));
    await route.abort('failed');
  });
  await page.goto(`/me/courses/${fixture.existingAssignmentId}/items/${fixture.videoItemId}`, { waitUntil: 'domcontentloaded' });

  const player = page.getByLabel('Video: Respons Aman');
  await expect(player).toBeVisible();
  await expect(player).toHaveAttribute('aria-describedby', 'course-video-progress course-video-status');
  await expect(player.locator('track[kind="captions"]')).toHaveAttribute('srclang', 'id');
  await expect(page.getByText('Menyiapkan video...', { exact: true })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Video tidak dapat diputar' })).toBeVisible();
  await expect(page.getByText(/course-media|MediaAsset|storage|stack trace/i)).toHaveCount(0);
  await expect(page.getByText('0.00%')).toBeVisible();

  const retry = page.getByRole('button', { name: 'Coba lagi' });
  await retry.focus();
  await expect(retry).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(page.getByText('Menyiapkan video...', { exact: true })).toBeVisible();
  await player.evaluate(element => element.dispatchEvent(new Event('canplay')));

  const rate = page.getByLabel('Kecepatan putar');
  await rate.selectOption('1.5');
  expect(await player.evaluate((element: HTMLVideoElement) => element.playbackRate)).toBe(1.5);
  await rate.focus();
  await expect(rate).toBeFocused();

  await player.evaluate(element => {
    Object.defineProperty(element, 'paused', { configurable: true, get: () => false });
    element.dispatchEvent(new Event('waiting'));
  });
  await expect(page.getByText('Video sedang dimuat...', { exact: true })).toBeVisible();
  await player.evaluate(element => element.dispatchEvent(new Event('playing')));
  await expect(page.locator('#course-video-status')).toHaveText('Sedang diputar');
  await expect(page.getByText('Video sedang dimuat...', { exact: true })).toHaveCount(0);

  for (const theme of ['light', 'dark']) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) await page.getByRole('button', { name: 'Ganti tema' }).click();
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await noOverflow(page);
    }
    await noSeriousAxe(page);
  }
  await page.emulateMedia({ reducedMotion: 'reduce' });
  expect(await rate.evaluate(element => getComputedStyle(element).transitionDuration)).toBe('0s');
  await expect(page.getByRole('heading', { name: 'Video tidak dapat diputar' })).toBeVisible();
  expect(unexpectedErrors).toEqual([]);
});

test('Tenant Admin and learner complete the secure Course journey through certificate', async ({ page, isMobile }, testInfo) => {
  test.skip(isMobile, 'The dedicated responsive matrix runs in the desktop project.');
  test.setTimeout(180_000);
  const browserErrors: string[] = [];
  page.on('console', message => { if (message.type() === 'error') browserErrors.push(`console: ${message.text()} ${message.location().url}`.trim()); });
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
  await assign.getByLabel('Learner aktif').selectOption({ label: `${fixture.runtimeJourneyLearnerName} — ${fixture.runtimeJourneyLearnerEmail}` });
  await assign.getByLabel('Course yang tersedia').selectOption({ label: `${fixture.runtimeJourneyCourseTitle} — v1` });
  await assign.getByRole('button', { name: 'Tugaskan Course', exact: true }).click();
  await expect(assign).not.toBeVisible();
  await expect(page.getByText('Course berhasil ditugaskan.', { exact: true })).toBeVisible();
  await expect(page.getByRole('cell', { name: fixture.runtimeJourneyLearnerName })).toBeVisible();

  await assignTrigger.click();
  await assign.getByLabel('Learner aktif').selectOption({ label: `${fixture.runtimeJourneyLearnerName} — ${fixture.runtimeJourneyLearnerEmail}` });
  await assign.getByLabel('Course yang tersedia').selectOption({ label: `${fixture.runtimeJourneyCourseTitle} — v1` });
  await assign.getByRole('button', { name: 'Tugaskan Course', exact: true }).click();
  await expect(assign.locator('#assign-course-error')).toContainText('Learner masih memiliki penugasan aktif untuk Course ini.');
  await expect(assign).toBeVisible();
  await page.keyboard.press('Escape');

  await login(page, fixture.runtimeJourneyLearnerEmail);
  await page.goto('/me/courses');
  const courseCard = page.locator('article').filter({ hasText: fixture.runtimeJourneyCourseTitle });
  const continueLink = courseCard.getByRole('link', { name: /Mulai belajar|Lanjutkan belajar/ });
  const href = await continueLink.getAttribute('href');
  const assignmentId = Number(href?.match(/courses\/(\d+)\//)?.[1]);
  expect(assignmentId).toBeGreaterThan(0);
  await continueLink.click();
  await expect(page.getByRole('heading', { name: 'Kenali Risiko', exact: true })).toBeVisible();
  await expect(page.locator('.course-article-content .callout-tip')).toContainText('Verifikasi melalui kanal resmi.');
  await expect(page.locator('.course-article-content img')).toHaveAttribute('alt', 'Diagram verifikasi pengirim');
  await expect(page.locator('.course-article-content img')).toHaveJSProperty('naturalWidth', 16);
  await expect(page.locator('.course-article-content figcaption')).toHaveText('Alur verifikasi aman');
  await verifyResponsiveSurface(page);
  await noSeriousAxe(page);
  await expect(page.getByTestId('article-experience')).toBeVisible();
  await setTheme(page, 'light');
  await page.setViewportSize({ width: 390, height: 900 });
  await page.screenshot({ path: testInfo.outputPath('imp6-article-light-390.png'), fullPage: true });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.screenshot({ path: testInfo.outputPath('imp6-article-light-1440.png'), fullPage: true });
  await setTheme(page, 'dark');
  await page.screenshot({ path: testInfo.outputPath('imp6-article-dark-1440.png'), fullPage: true });
  await setTheme(page, 'light');
  const completeJourneyArticle = page.getByRole('button', { name: 'Tandai sebagai selesai' });
  const journeyCompletionResponse = page.waitForResponse(response =>
    response.request().method() === 'POST'
    && new RegExp(`/me/courses/${assignmentId}/items/\\d+/complete$`).test(new URL(response.url()).pathname),
  );
  await completeJourneyArticle.click();
  expect([302, 303]).toContain((await journeyCompletionResponse).status());
  const continueAfterArticle = page.getByRole('link', { name: 'Lanjutkan belajar' });
  await expect(continueAfterArticle).toBeVisible();
  await continueAfterArticle.click();
  await expect(page.getByRole('heading', { name: 'Respons Aman' })).toBeVisible();
  const player = page.getByLabel('Video: Respons Aman');
  await expect(player).toHaveAttribute('preload', 'metadata');
  await expect(player.locator('track[kind="captions"]')).toHaveAttribute('label', 'Bahasa Indonesia');
  await page.getByLabel('Kecepatan putar').selectOption('2');
  expect(await player.evaluate((element: HTMLVideoElement) => element.playbackRate)).toBe(2);
  await verifyResponsiveSurface(page);
  await noSeriousAxe(page);
  await expect(page.getByTestId('video-experience')).toBeVisible();
  await setTheme(page, 'light');
  await page.setViewportSize({ width: 390, height: 900 });
  await page.screenshot({ path: testInfo.outputPath('imp6-video-light-390.png'), fullPage: true });
  await page.setViewportSize({ width: 1440, height: 900 });
  await setTheme(page, 'dark');
  await page.screenshot({ path: testInfo.outputPath('imp6-video-dark-1440.png'), fullPage: true });
  await setTheme(page, 'light');
  const sessionResponse = page.waitForResponse(response => response.request().method() === 'POST' && response.url().endsWith(`/me/courses/${assignmentId}/items/${fixture.runtimeJourneyVideoItemId}/video/session`));
  const anchorResponse = page.waitForResponse(response => response.request().method() === 'POST' && response.url().endsWith(`/me/courses/${assignmentId}/items/${fixture.runtimeJourneyVideoItemId}/video/events`));
  await player.evaluate(element => {
    Object.defineProperty(element, 'currentTime', { configurable: true, writable: true, value: 0 });
    element.dispatchEvent(new Event('play'));
  });
  const sessionId = (await (await sessionResponse).json()).session_id;
  expect((await (await anchorResponse).json()).completed).toBe(false);
  expect(ageCourseVideoSession(sessionId)).toContain('session aged');
  await page.waitForTimeout(9000);
  const completionResponse = page.waitForResponse(async response => {
    if (response.request().method() !== 'POST' || !response.url().endsWith(`/me/courses/${assignmentId}/items/${fixture.runtimeJourneyVideoItemId}/video/events`)) return false;
    return (await response.json()).completed === true;
  });
  await player.evaluate(element => {
    (element as HTMLVideoElement).currentTime = 9;
    element.dispatchEvent(new Event('ended'));
  });
  expect((await (await completionResponse).json()).completed).toBe(true);
  await expect(page.locator('[aria-live="polite"].sr-only')).toContainText('Penyelesaian telah dicatat');
  await expect(page.getByRole('heading', { name: 'Video selesai' })).toBeVisible();
  await page.waitForLoadState('networkidle');
  await expect(page.getByText('90.00%')).toBeVisible();

  expect(runCourseFixtureCommand('--expire-subscription')).toContain('subscription expired');
  try {
    await page.goto('/me/courses');
    const pausedCard = page.locator('article').filter({ hasText: 'Course tersimpan' });
    await expect(pausedCard).toContainText('Dijeda');
    await expect(pausedCard.getByText('Akses belajar sedang dijeda. Progres Anda tetap tersimpan.')).toBeVisible();
    await verifyResponsiveSurface(page);
    await noSeriousAxe(page);
    expect((await page.request.get(`/me/courses/${assignmentId}/items/${fixture.runtimeJourneyQuizItemId}`)).status()).toBe(403);
  } finally {
    expect(runCourseFixtureCommand('--reactivate-subscription')).toContain('subscription reactivated');
  }
  await page.reload();
  const restoredCard = page.locator('article').filter({ hasText: fixture.runtimeJourneyCourseTitle });
  await expect(restoredCard).toContainText('67%');
  const restoredLink = restoredCard.getByRole('link', { name: 'Lanjutkan belajar' });
  await expect(restoredLink).toBeVisible();
  expect(await restoredLink.getAttribute('href')).toMatch(new RegExp(`/me/courses/${assignmentId}/continue$`));
  await page.goto(`/me/courses/${assignmentId}/items/${fixture.runtimeJourneyQuizItemId}`);
  await page.getByRole('button', { name: 'Mulai Quiz' }).click();
  await verifyResponsiveSurface(page);
  await noSeriousAxe(page);
  await expect(page.getByTestId('quiz-experience')).toBeVisible();
  const safeQuizAnswer = page.getByRole('radio', { name: 'Verifikasi pengirim dan laporkan' });
  const unsafeAnswer = page.getByRole('radio', { name: 'Klik segera' });
  const safeOption = safeQuizAnswer.locator('xpath=ancestor::label[1]');
  const unsafeOption = unsafeAnswer.locator('xpath=ancestor::label[1]');

  for (const theme of ['light', 'dark'] as const) {
    await setTheme(page, theme);
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    await page.mouse.move(0, 0);
    await expectReadableQuizOption(unsafeOption);
    await unsafeOption.hover();
    await expectReadableQuizOption(unsafeOption);
    await page.mouse.move(0, 0);
    await unsafeAnswer.focus();
    await expect(unsafeAnswer).toBeFocused();
    await expectReadableQuizOption(unsafeOption);
    await safeQuizAnswer.check();
    await expect(safeOption).toHaveClass(/quiz-option-selected/);
    await expectReadableQuizOption(safeOption);
    await expect(safeQuizAnswer).toBeEnabled();
    await noSeriousAxe(page);
  }

  await setTheme(page, 'light');
  await page.setViewportSize({ width: 390, height: 900 });
  await page.screenshot({ path: testInfo.outputPath('imp6-quiz-light-390.png'), fullPage: true });
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.screenshot({ path: testInfo.outputPath('imp6-quiz-light-1440.png'), fullPage: true });
  await setTheme(page, 'dark');
  await page.screenshot({ path: testInfo.outputPath('imp6-quiz-dark-1440.png'), fullPage: true });
  await setTheme(page, 'light');
  await unsafeAnswer.focus();
  await page.keyboard.press('Space');
  await expect(unsafeAnswer).toBeChecked();
  await expect(unsafeAnswer.locator('xpath=ancestor::label[1]')).toHaveClass(/quiz-option-selected/);
  await page.getByRole('button', { name: 'Kirim Quiz' }).click();
  await page.getByRole('dialog', { name: 'Kirim jawaban Quiz?' }).getByRole('button', { name: 'Kirim jawaban Quiz' }).click();
  await expect(page.getByRole('heading', { name: 'Quiz belum lulus' })).toBeVisible();
  await expect(page.getByRole('link', { name: 'Lihat ringkasan' })).toHaveCount(0);
  await expect(page.getByText('Jawaban benar:', { exact: false })).toHaveCount(0);
  await expect(page.getByText('Verifikasi mencegah interaksi dengan tautan berbahaya.')).toHaveCount(0);
  await verifyResponsiveSurface(page);
  await noSeriousAxe(page);

  await login(page, fixture.adminEmail);
  await page.goto('/tenant/course-assignments/needs-attention');
  const blockedRow = page.getByRole('row').filter({ hasText: fixture.runtimeJourneyLearnerName });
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
  const grantResponse = page.waitForResponse(response =>
    response.request().method() === 'POST'
    && new RegExp(`/tenant/course-assignments/${assignmentId}/items/${fixture.runtimeJourneyQuizItemId}/quiz-attempt-grants$`).test(new URL(response.url()).pathname),
  );
  await grant.getByRole('button', { name: 'Konfirmasi +1 attempt' }).click();
  expect([302, 303]).toContain((await grantResponse).status());
  await expect(page.getByRole('row').filter({ hasText: fixture.runtimeJourneyLearnerName })).toHaveCount(0);

  await login(page, fixture.runtimeJourneyLearnerEmail);
  await page.goto(`/me/courses/${assignmentId}/items/${fixture.runtimeJourneyQuizItemId}`);
  await page.getByRole('button', { name: 'Lanjutkan assessment' }).click();
  const safeAnswer = page.getByRole('radio', { name: 'Verifikasi pengirim dan laporkan' });
  await safeAnswer.focus();
  await page.keyboard.press('Space');
  await expect(safeAnswer).toBeChecked();
  await page.getByRole('button', { name: 'Kirim Quiz' }).click();
  await page.getByRole('dialog', { name: 'Kirim jawaban Quiz?' }).getByRole('button', { name: 'Kirim jawaban Quiz' }).click();
  await expect(page.getByRole('heading', { name: 'Quiz lulus' })).toBeVisible();
  await expect(page.getByRole('link', { name: 'Lihat ringkasan' })).toBeVisible();
  await verifyResponsiveSurface(page);
  await noSeriousAxe(page);
  await page.goto(`/me/courses/${assignmentId}`);
  await expect(page.getByRole('heading', { name: new RegExp(`Selamat, ${fixture.runtimeJourneyLearnerName}`) })).toBeVisible();
  await verifyResponsiveSurface(page);
  await noSeriousAxe(page);

  const historicalTelemetry: string[] = [];
  page.on('request', request => {
    if (request.method() === 'POST' && /\/video\/(?:session|events)$/.test(new URL(request.url()).pathname)) {
      historicalTelemetry.push(request.url());
    }
  });
  await page.goto(`/me/courses/${assignmentId}/items/${fixture.runtimeJourneyVideoItemId}`);
  const historicalPlayer = page.getByLabel('Video: Respons Aman');
  await expect(page.getByRole('heading', { name: 'Video selesai' })).toBeVisible();
  await expect(historicalPlayer).toBeVisible();
  await expect(historicalPlayer.locator('track[kind="captions"]')).toHaveAttribute('label', 'Bahasa Indonesia');
  await expect.poll(() => historicalPlayer.evaluate((element: HTMLVideoElement) => element.currentTime)).toBe(0);
  await page.getByLabel('Kecepatan putar').selectOption('1.5');
  expect(await historicalPlayer.evaluate((element: HTMLVideoElement) => element.playbackRate)).toBe(1.5);
  expect(historicalTelemetry).toEqual([]);

  await page.goto(`/me/courses/${assignmentId}`);
  await page.getByRole('link', { name: 'Lihat sertifikat' }).click();
  await expect(page.getByRole('heading', { name: 'Sertifikat Penyelesaian' })).toBeVisible();
  const certificate = page.getByRole('article');
  await expect(certificate.getByText(fixture.runtimeJourneyLearnerName, { exact: true })).toBeVisible();
  await expect(certificate.getByText(fixture.runtimeJourneyCourseTitle, { exact: true })).toBeVisible();
  await verifyResponsiveSurface(page);
  await page.emulateMedia({ media: 'print' });
  await noOverflow(page);
  await page.emulateMedia({ media: 'screen' });
  await noSeriousAxe(page);

  await login(page, fixture.adminEmail);
  await page.goto('/tenant/course-assignments');
  await page.getByRole('button', { name: 'Tugaskan Course' }).click();
  const recurringAssignmentDialog = page.getByRole('dialog', { name: 'Tugaskan Course' });
  await recurringAssignmentDialog.getByLabel('Learner aktif').selectOption({ label: `${fixture.runtimeJourneyLearnerName} — ${fixture.runtimeJourneyLearnerEmail}` });
  await recurringAssignmentDialog.getByLabel('Course yang tersedia').selectOption({ label: `${fixture.runtimeJourneyCourseTitle} — v1` });
  await recurringAssignmentDialog.getByRole('button', { name: 'Tugaskan Course', exact: true }).click();
  await expect(page.getByText('Course berhasil ditugaskan.', { exact: true })).toBeVisible();

  await login(page, fixture.runtimeJourneyLearnerEmail);
  await page.goto('/me/courses');
  const activeTab = page.getByRole('tab', { name: /Aktif/ });
  const completedTab = page.getByRole('tab', { name: /Selesai/ });
  await expect(page.locator('article').filter({ hasText: fixture.runtimeJourneyCourseTitle })).toHaveCount(1);
  await completedTab.click();
  await expect(page.locator('article').filter({ hasText: fixture.runtimeJourneyCourseTitle })).toHaveCount(1);
  await expect(page.getByRole('link', { name: 'Lihat sertifikat' })).toHaveCount(1);
  await activeTab.click();
  const freshCard = page.locator('article').filter({ hasText: fixture.runtimeJourneyCourseTitle });
  const freshStart = freshCard.getByRole('link', { name: /Mulai belajar|Lanjutkan belajar/ });
  const freshUrl = await freshStart.getAttribute('href');
  const freshAssignmentId = Number(freshUrl?.match(/courses\/(\d+)/)?.[1]);
  expect(freshAssignmentId).toBeGreaterThan(assignmentId);
  await freshStart.click();
  const completeFreshArticle = page.getByRole('button', { name: 'Tandai sebagai selesai' });
  const freshCompletionResponse = page.waitForResponse(response =>
    response.request().method() === 'POST'
    && new RegExp(`/me/courses/${freshAssignmentId}/items/\\d+/complete$`).test(new URL(response.url()).pathname),
  );
  await completeFreshArticle.click();
  expect([302, 303]).toContain((await freshCompletionResponse).status());
  const continueFreshLearning = page.getByRole('link', { name: 'Lanjutkan belajar' });
  await expect(continueFreshLearning).toBeVisible();
  await continueFreshLearning.click();
  const freshPlayer = page.getByLabel('Video: Respons Aman');
  await expect.poll(() => freshPlayer.evaluate((element: HTMLVideoElement) => element.currentTime)).toBe(0);
  await expect(page.getByText('0.00%')).toBeVisible();
  await verifyResponsiveSurface(page);
  await noSeriousAxe(page);
  expect((await page.request.get(`/me/courses/${freshAssignmentId}/items/${fixture.runtimeJourneyQuizItemId}`)).status()).toBe(403);

  await page.goto(`/me/courses/${assignmentId}/items/${fixture.runtimeJourneyVideoItemId}`);
  await expect(page.getByRole('heading', { name: 'Video selesai' })).toBeVisible();
  await expect(page.getByText('90.00%')).toBeVisible();
  expect(historicalTelemetry).toEqual([]);
  expect(browserErrors).toEqual([]);
});

test('Course Detail and focused player separate overview from accessible runtime navigation', async ({ page, isMobile }, testInfo) => {
  test.skip(isMobile, 'Viewport coverage is explicitly controlled by this test.');
  test.setTimeout(120_000);
  const browserErrors: string[] = [];
  page.on('console', message => { if (message.type() === 'error') browserErrors.push(`console: ${message.text()}`); });
  page.on('pageerror', error => browserErrors.push(`pageerror: ${error.message}`));
  page.on('response', response => { if (response.status() >= 500) browserErrors.push(`${response.status()} ${response.url()}`); });

  await login(page, 'course-existing@e2e.local');
  await page.goto(`/me/courses/${fixture.existingAssignmentId}`);
  await expect(page.getByTestId('course-detail')).toBeVisible();
  await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Isi Course' })).toBeVisible();
  await expect(page.getByTestId('learning-player')).toHaveCount(0);

  for (const width of [390, 768, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    await noOverflow(page);
  }
  await page.screenshot({ path: testInfo.outputPath('course-detail-light-1440.png'), fullPage: true });
  await noSeriousAxe(page);

  await page.goto(`/me/courses/${fixture.existingAssignmentId}/items/${fixture.articleItemId}`);
  await expect(page.getByTestId('learning-player')).toBeVisible();
  await expect(page.getByTestId('course-detail')).toHaveCount(0);
  await expect(page.getByRole('link', { name: 'Keluar Course' })).toBeVisible();
  await expect(page.getByRole('navigation', { name: 'Navigasi utama' })).toHaveCount(0);
  await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
  await page.screenshot({ path: testInfo.outputPath('learning-player-light-1440.png'), fullPage: true });

  const contents = page.getByRole('button', { name: 'Daftar materi' });
  await page.setViewportSize({ width: 390, height: 900 });
  await contents.focus();
  await contents.click();
  const drawer = page.getByRole('dialog', { name: 'Daftar materi' });
  await expect(drawer).toBeVisible();
  await page.waitForTimeout(250);
  await page.screenshot({ path: testInfo.outputPath('contents-drawer-light-390.png'), fullPage: true });
  expect(await page.evaluate(() => document.body.style.overflow)).toBe('hidden');
  await verifyDialogFocusTrap(page, drawer);
  await page.keyboard.press('Escape');
  await expect(drawer).not.toBeVisible();
  await expect(contents).toBeFocused();
  expect(await page.evaluate(() => document.body.style.overflow)).toBe('');

  await contents.click();
  await drawer.getByRole('button', { name: 'Tutup daftar materi' }).click();
  await expect(drawer).not.toBeVisible();
  await expect(contents).toBeFocused();

  await contents.click();
  await page.mouse.click((page.viewportSize()?.width ?? 1440) - 5, 100);
  await expect(drawer).not.toBeVisible();
  await expect(contents).toBeFocused();

  for (const theme of ['light', 'dark']) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) await page.getByRole('button', { name: 'Ganti tema' }).click();
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await noOverflow(page);
    }
    await noSeriousAxe(page);
    if (theme === 'dark') await page.screenshot({ path: testInfo.outputPath('learning-player-dark-1440.png'), fullPage: true });
  }
  await page.emulateMedia({ reducedMotion: 'reduce' });
  expect(await contents.evaluate(element => getComputedStyle(element).transitionDuration)).toBe('0s');
  expect(browserErrors).toEqual([]);
});

test('Course routes deny cross-tenant and wrong-role direct navigation', async ({ page, isMobile }) => {
  test.skip(isMobile, 'The representative authorization checks run in the desktop project.');
  const serverErrors: string[] = [];
  page.on('response', response => { if (response.status() >= 500) serverErrors.push(`${response.status()} ${response.url()}`); });

  await login(page, fixture.emptyAdminEmail);
  const crossTenant = await page.goto(`/tenant/course-assignments/${fixture.existingAssignmentId}`);
  expect([403, 404]).toContain(crossTenant?.status());

  await login(page, fixture.adminEmail);
  const wrongRole = await page.goto(`/platform/courses/${fixture.courseId}`);
  expect([403, 404]).toContain(wrongRole?.status());

  await login(page, fixture.learnerEmail);
  const learnerBuilder = await page.goto(`/platform/courses/${fixture.courseId}`);
  expect([403, 404]).toContain(learnerBuilder?.status());
  await expect(page.getByRole('heading', { name: 'Course Builder QA Terverifikasi' })).toHaveCount(0);

  expect(serverErrors).toEqual([]);
});

test('Course production surfaces reflow at 390, 768 and 1440 in light and dark modes', async ({ page, isMobile }) => {
  test.skip(isMobile, 'Viewport coverage is explicitly controlled by this test.');
  test.setTimeout(120_000);
  await login(page, fixture.adminEmail);
  const paths = ['/tenant/course-assignments', '/tenant/course-assignments/needs-attention', `/tenant/course-assignments/${fixture.existingAssignmentId}`];
  for (const theme of ['light', 'dark']) {
    for (const path of paths) {
      await page.goto(path);
      await setTheme(page, theme as 'light' | 'dark');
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
      await setTheme(page, theme as 'light' | 'dark');
      for (const width of [390, 768, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        await noOverflow(page);
      }
      await noSeriousAxe(page);
    }
  }
});
