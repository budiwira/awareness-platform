import { expect, test, type Locator, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'child_process';
import { mkdirSync, readFileSync, rmSync } from 'fs';

let fixture: Record<string, string | number>;
const evidenceDir = 'report_artifacts/ctf-flagship-3h-b';
const e2eEnv = {
  ...process.env,
  APP_ENV: 'e2e',
  DB_DATABASE: 'awareness_e2e',
  DB_OWNER_DATABASE: 'awareness_e2e',
  CTF_FLAG_VERIFICATION_KEY_V1: 'ctf-e2e-verification-key-v1-only-32-bytes',
};

async function login(page: Page) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(String(fixture.eventAdminEmail));
  await page.locator('input[type="password"]').fill(String(fixture.password));
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function prepareEvidence(page: Page) {
  await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'light'));
  await page.locator('#nprogress').waitFor({ state: 'detached', timeout: 5_000 }).catch(() => undefined);
  await page.mouse.move(0, 0);
  return page.addStyleTag({
    content: '#nprogress, .toast-region { display: none !important; } header.sticky { position: relative !important; top: auto !important; }',
  });
}

async function capturePage(page: Page, filename: string) {
  const path = `${evidenceDir}/${filename}`;
  const styles = await prepareEvidence(page);
  rmSync(path, { force: true });
  await page.screenshot({ path, fullPage: true });
  await styles.evaluate(element => element.remove());
}

async function captureSection(page: Page, section: Locator, filename: string) {
  const path = `${evidenceDir}/${filename}`;
  const styles = await prepareEvidence(page);
  await section.scrollIntoViewIfNeeded();
  rmSync(path, { force: true });
  await section.screenshot({ path });
  await styles.evaluate(element => element.remove());
}

async function assertResponsiveAccessible(page: Page) {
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

function sectionFor(page: Page, heading: string) {
  return page.getByRole('heading', { name: heading, exact: true }).locator('xpath=ancestor::section[1]');
}

test.beforeEach(async ({}, testInfo) => {
  test.skip(testInfo.project.name !== 'authenticated', 'Matriks viewport dijalankan eksplisit pada satu browser deterministik.');
  execFileSync('php', ['artisan', 'ctf:e2e-fixture'], { env: e2eEnv, stdio: 'pipe' });
  fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/ctf.json', 'utf-8'));
  mkdirSync(evidenceDir, { recursive: true });
});

test('Tenant Admin Event analytics proves Individual Team historical state responsive and accessibility contracts', async ({ page }) => {
  test.setTimeout(180_000);
  const consoleErrors: string[] = [];
  const serverErrors: string[] = [];
  page.on('console', message => {
    if (message.type() === 'error') consoleErrors.push(message.text());
  });
  page.on('response', response => {
    if (response.status() >= 500) serverErrors.push(`${response.status()} ${response.url()}`);
  });

  await login(page);

  await page.goto(`/tenant/ctf/events/${fixture.activeIndividualEventId}`);
  const analyticsLink = page.getByRole('link', { name: 'Analytics', exact: true });
  await analyticsLink.focus();
  await expect(analyticsLink).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(new RegExp(`/tenant/ctf/events/${fixture.activeIndividualEventId}/analytics$`));
  await expect(page.getByRole('heading', { name: 'Event Aktif: Investigasi Individu' })).toBeVisible();

  const individualEngagement = sectionFor(page, 'Unit kompetisi yang terlibat');
  await expect(individualEngagement).toContainText('Eligible Participant');
  await expect(individualEngagement).toContainText('3');
  await expect(individualEngagement).toContainText('Engaged Participant');
  await expect(individualEngagement).toContainText('2');
  await expect(individualEngagement).toContainText('66,67%');

  const individualChallenges = sectionFor(page, 'Performa Challenge');
  const individualChallengeRow = individualChallenges.getByRole('row', { name: /Investigasi Phishing Event/ });
  await expect(individualChallengeRow).toContainText('phishing');
  await expect(individualChallengeRow).toContainText('advanced');
  await expect(individualChallengeRow).toContainText('375');
  await expect(individualChallengeRow).toContainText('1 / 3');
  await expect(individualChallengeRow).toContainText('33,33%');
  await expect(individualChallengeRow).toContainText('2');
  await expect(page.getByText('Investigasi Phishing Event Versi Baru')).toHaveCount(0);

  const individualCategories = sectionFor(page, 'Performa kategori');
  await expect(individualCategories.getByRole('row', { name: /phishing/ })).toContainText('33,33%');
  const individualStandings = sectionFor(page, '20 peringkat teratas Event');
  await expect(individualStandings.getByRole('row')).toHaveCount(4);
  await expect(individualStandings).toContainText('Learner Tanpa Hasil');
  await expect(individualStandings).toContainText('CTF E2E Learner');

  await assertResponsiveAccessible(page);
  await capturePage(page, '01-individual-event-analytics.png');
  await captureSection(page, individualChallenges, '02-individual-challenge-breakdown.png');
  await captureSection(page, individualCategories, '03-individual-category-breakdown.png');
  await captureSection(page, individualStandings, '04-individual-standings.png');

  await page.goto(`/tenant/ctf/events/${fixture.activeTeamEventId}`);
  await page.getByRole('link', { name: 'Analytics', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Event Aktif: Respons Team' })).toBeVisible();
  const teamEngagement = sectionFor(page, 'Unit kompetisi yang terlibat');
  await expect(teamEngagement).toContainText('Eligible Team');
  await expect(teamEngagement).toContainText('4');
  await expect(teamEngagement).toContainText('Engaged Team');
  await expect(teamEngagement).toContainText('3');
  await expect(teamEngagement).toContainText('75%');

  const teamChallenges = sectionFor(page, 'Performa Challenge');
  const teamChallengeRow = teamChallenges.getByRole('row', { name: /Investigasi Phishing Event/ });
  await expect(teamChallengeRow).toContainText('2 / 4');
  await expect(teamChallengeRow).toContainText('50%');
  await expect(teamChallengeRow).toContainText('1');
  const teamCategories = sectionFor(page, 'Performa kategori');
  await expect(teamCategories.getByRole('row', { name: /phishing/ })).toContainText('50%');
  const teamStandings = sectionFor(page, '20 peringkat teratas Event');
  await expect(teamStandings.getByRole('row')).toHaveCount(5);
  await expect(teamStandings).toContainText('Tim Garuda');
  await expect(teamStandings).toContainText('Tim Nusa');

  await assertResponsiveAccessible(page);
  await capturePage(page, '05-team-event-analytics.png');
  await captureSection(page, teamChallenges, '06-team-challenge-breakdown.png');
  await captureSection(page, teamCategories, '07-team-category-breakdown.png');
  await captureSection(page, teamStandings, '08-team-standings.png');

  await page.goto(`/tenant/ctf/events/${fixture.scheduledEventId}/analytics`);
  await expect(page.getByText('Event belum dimulai. Aktivitas dan standings masih nol.')).toBeVisible();
  await expect(sectionFor(page, 'Unit kompetisi yang terlibat')).toContainText('—');
  await capturePage(page, '09-scheduled-analytics.png');

  await page.goto(`/tenant/ctf/events/${fixture.cancelledEventId}/analytics`);
  await expect(page.getByText('Cancelled. Evidence sebelum pembatalan tetap dipertahankan.')).toBeVisible();
  await expect(sectionFor(page, 'Cakupan dan aktivitas')).toContainText('1');
  await expect(sectionFor(page, 'Performa Challenge').getByRole('row', { name: /Investigasi Phishing Event/ })).toContainText('1 / 3');
  await capturePage(page, '10-cancelled-analytics.png');

  expect(consoleErrors).toEqual([]);
  expect(serverErrors).toEqual([]);
});
