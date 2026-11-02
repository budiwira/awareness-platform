import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'child_process';
import { mkdirSync, readFileSync, rmSync } from 'fs';

let fixture: Record<string, string | number>;
const evidenceDir = 'report_artifacts/ctf-flagship-3h-a';
const captureEnabled = process.env.CTF_CAPTURE_EVIDENCE !== '0';
const e2eEnv = {
  ...process.env,
  APP_ENV: 'e2e',
  DB_DATABASE: 'awareness_e2e',
  DB_OWNER_DATABASE: 'awareness_e2e',
  CTF_FLAG_VERIFICATION_KEY_V1: 'ctf-e2e-verification-key-v1-only-32-bytes',
};

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(String(fixture.password));
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function captureEvidence(page: Page, filename: string) {
  if (!captureEnabled) return;

  const path = `${evidenceDir}/${filename}`;
  await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'light'));
  await page.locator('#nprogress').waitFor({ state: 'detached', timeout: 5_000 }).catch(() => undefined);
  await page.mouse.move(0, 0);
  const styles = await page.addStyleTag({
    content: '#nprogress, .toast-region { display: none !important; } header.sticky { position: relative !important; top: auto !important; }',
  });
  rmSync(path, { force: true });
  await page.screenshot({ path, fullPage: true });
  await styles.evaluate(element => element.remove());
}

async function assertResponsiveAndAccessible(page: Page) {
  await page.emulateMedia({ reducedMotion: 'reduce' });
  for (const width of [390, 768, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  }
  for (const theme of ['light', 'dark']) {
    await page.evaluate(value => document.documentElement.setAttribute('data-theme', value), theme);
    const results = await new AxeBuilder({ page }).include('main').withTags(['wcag2a', 'wcag2aa']).analyze();
    expect(results.violations.filter(item => ['serious', 'critical'].includes(item.impact ?? ''))).toEqual([]);
  }
  await page.emulateMedia({ reducedMotion: 'no-preference' });
  await page.setViewportSize({ width: 1440, height: 900 });
}

test.beforeEach(async ({}, testInfo) => {
  test.skip(testInfo.project.name !== 'authenticated', 'Journey learner Event dijalankan sekali dengan matriks viewport eksplisit.');
  execFileSync('php', ['artisan', 'ctf:e2e-fixture'], { env: e2eEnv, stdio: 'pipe' });
  fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/ctf.json', 'utf-8'));
  if (captureEnabled) mkdirSync(evidenceDir, { recursive: true });
});

test('learner Event journey covers lifecycle, authoritative grading, Team sharing, exact review, responsive and accessibility proof', async ({ page }) => {
  test.setTimeout(180_000);
  const consoleErrors: string[] = [];
  const pageErrors: string[] = [];
  const serverErrors: string[] = [];
  page.on('console', message => {
    if (message.type() === 'error') consoleErrors.push(message.text());
  });
  page.on('response', response => {
    if (response.status() >= 500) serverErrors.push(`${response.status()} ${response.url()}`);
  });
  page.on('pageerror', error => pageErrors.push(error.message));

  await login(page, String(fixture.learnerEmail));
  await page.goto('/me/ctf/events');
  await expect(page.getByRole('heading', { name: 'Event CTF Saya' })).toBeVisible();
  await expect(page.getByRole('article')).toHaveCount(5);
  await expect(page.getByText(String(fixture.eventCandidate), { exact: true })).toHaveCount(0);
  await assertResponsiveAndAccessible(page);
  await captureEvidence(page, '01-event-list.png');

  await page.goto(`/me/ctf/events/${fixture.scheduledEventId}`);
  await expect(page.getByRole('heading', { name: 'Event Terjadwal: Siaga Phishing' })).toBeVisible();
  await expect(page.getByRole('note', { name: 'Event belum dimulai' })).toBeVisible();
  await expect(page.getByText('375 poin', { exact: true })).toBeVisible();
  await captureEvidence(page, '02-scheduled-event-detail.png');

  await page.goto(`/me/ctf/events/${fixture.activeIndividualEventId}`);
  await expect(page.getByRole('heading', { name: 'Event Aktif: Investigasi Individu' })).toBeVisible();
  await expect(page.getByText('Aktif', { exact: true })).toBeVisible();
  await captureEvidence(page, '03-active-individual-detail.png');
  await page.getByRole('link', { name: 'Buka Challenge' }).click();
  await expect(page).toHaveURL(new RegExp(`/me/ctf/events/${fixture.activeIndividualEventId}/challenges/${fixture.activeIndividualEventChallengeId}$`));
  await expect(page.getByRole('heading', { name: 'Investigasi Phishing Event' })).toBeVisible();
  await expect(page.getByText('Tim Keuangan <billing@securaware.example>', { exact: false })).toBeVisible();
  await expect(page.getByText('payments@securaware-pay.example', { exact: false })).toBeVisible();
  await expect(page.getByText('hxxps://securaware-pay.example/session/INV-2048', { exact: false })).toBeVisible();
  await expect(page.getByText('FLAG{contoh.example}', { exact: false })).toBeVisible();
  await expect(page.getByText(String(fixture.eventCandidate), { exact: true })).toHaveCount(0);
  await expect(page.getByText('Hint dinonaktifkan selama Event aktif.')).toBeVisible();
  await expect(page.getByText('Versi Event mengunci artefak')).toHaveCount(0);
  await assertResponsiveAndAccessible(page);
  await captureEvidence(page, '04-active-individual-challenge.png');

  const flagInput = page.getByRole('textbox', { name: 'Flag' });
  await flagInput.focus();
  await expect(flagInput).toBeFocused();
  await flagInput.fill('FLAG{belum_tepat}');
  await page.getByRole('button', { name: 'Kirim flag', exact: true }).click();
  await expect(page.getByText('Flag belum tepat.', { exact: true })).toBeVisible();
  await expect(flagInput).toHaveValue('');
  await captureEvidence(page, '05-individual-wrong-flag.png');

  await flagInput.fill(String(fixture.eventCandidate));
  await page.getByRole('button', { name: 'Kirim flag', exact: true }).click();
  await expect(page.getByRole('status').filter({ hasText: 'Challenge ini sudah diselesaikan.' })).toBeVisible();
  await expect(page.getByText('375 poin dicatat sebagai bukti Event yang sah.', { exact: false })).toBeVisible();
  await expect(page.getByRole('textbox', { name: 'Flag' })).toHaveCount(0);
  await captureEvidence(page, '06-individual-solved.png');
  await page.goto(`/me/ctf/events/${fixture.activeIndividualEventId}#event-leaderboard`);
  await expect(page.getByRole('heading', { name: 'Leaderboard Event' })).toBeVisible();
  await expect(page.getByRole('row', { name: /CTF E2E Learner/ })).toContainText('375');
  await captureEvidence(page, '07-individual-leaderboard.png');

  await page.goto(`/me/ctf/events/${fixture.activeTeamEventId}/challenges/${fixture.activeTeamEventChallengeId}`);
  await expect(page.getByRole('heading', { name: 'Investigasi Phishing Event' })).toBeVisible();
  await captureEvidence(page, '08-team-challenge.png');
  await page.getByRole('textbox', { name: 'Flag' }).fill(String(fixture.eventCandidate));
  await page.getByRole('button', { name: 'Kirim flag', exact: true }).click();
  await expect(page.getByRole('status').filter({ hasText: 'Challenge ini sudah diselesaikan.' })).toBeVisible();

  await login(page, String(fixture.secondLearnerEmail));
  await page.goto(`/me/ctf/events/${fixture.activeTeamEventId}/challenges/${fixture.activeTeamEventChallengeId}`);
  await expect(page.getByRole('status').filter({ hasText: 'Challenge ini sudah diselesaikan.' })).toBeVisible();
  await expect(page.getByRole('textbox', { name: 'Flag' })).toHaveCount(0);
  await captureEvidence(page, '09-team-shared-solved.png');
  await page.goto(`/me/ctf/events/${fixture.activeTeamEventId}#event-leaderboard`);
  await expect(page.getByRole('cell', { name: 'Tim Garuda' })).toBeVisible();
  await expect(page.getByRole('row', { name: /Tim Garuda/ })).toContainText('375');
  await captureEvidence(page, '10-team-leaderboard.png');

  await page.goto(`/me/ctf/events/${fixture.completedEventId}`);
  await expect(page.getByRole('heading', { name: 'Event Selesai: Review Exact Version' })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Event telah selesai' })).toBeVisible();
  await captureEvidence(page, '11-completed-event-detail.png');
  await page.getByRole('link', { name: 'Lihat review' }).click();
  await expect(page.getByRole('heading', { name: 'Review Challenge' })).toBeVisible();
  await expect(page.getByText('Domain tujuan securaware-pay.example berbeda dari domain resmi securaware.example', { exact: false })).toBeVisible();
  await expect(page.getByText('Versi mandiri yang tidak boleh bocor ke Event.')).toHaveCount(0);
  await expect(page.getByRole('textbox', { name: 'Flag' })).toHaveCount(0);
  await assertResponsiveAndAccessible(page);
  await captureEvidence(page, '12-completed-exact-version-review.png');

  await page.goto(`/me/ctf/events/${fixture.cancelledEventId}/challenges/${fixture.cancelledEventChallengeId}`);
  await expect(page.getByText('Event dibatalkan. Gameplay dan review tidak tersedia.')).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Review Challenge' })).toHaveCount(0);
  await expect(page.getByRole('textbox', { name: 'Flag' })).toHaveCount(0);

  expect(consoleErrors).toEqual([]);
  expect(pageErrors).toEqual([]);
  expect(serverErrors).toEqual([]);
});
