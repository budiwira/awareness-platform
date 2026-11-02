import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

const password = 'password';
const viewports = [
  { width: 390, height: 844, columns: 1 },
  { width: 768, height: 1024, columns: 2 },
  { width: 1440, height: 900, columns: 3 },
] as const;

const visualScenarios = [
  { id: 99001, title: 'Visual QA Draft', status: 'draft', capability_codes: ['EX-1'], published_revision_number: null, draft_revision_number: 1, updated_at: '2026-10-12T00:00:00Z' },
  { id: 99002, title: 'Visual QA Published', status: 'published', capability_codes: ['EX-1', 'EX-2'], published_revision_number: 1, draft_revision_number: null, updated_at: '2026-10-12T00:00:00Z' },
  { id: 99003, title: 'Visual QA Published With Draft', status: 'published', capability_codes: ['EX-2'], published_revision_number: 2, draft_revision_number: 3, updated_at: '2026-10-12T00:00:00Z' },
  { id: 99004, title: 'Visual QA Archived', status: 'archived', capability_codes: [], published_revision_number: 1, draft_revision_number: null, updated_at: '2026-10-12T00:00:00Z' },
];

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function scenarioResponse(page: Page, transform: (props: Record<string, any>) => void) {
  await page.goto('/platform/dashboard');
  await page.route('**/platform/ttx/scenarios', async route => {
    const response = await route.fetch();
    const data = await response.json();
    transform(data.props);
    await route.fulfill({ response, json: data });
  });
  const navigation = page.getByRole('button', { name: 'Buka menu navigasi' });
  if (await navigation.isVisible()) await navigation.click();
  await page.getByRole('button', { name: 'Content', exact: true }).click();
  await page.getByRole('link', { name: 'Tabletop Scenarios', exact: true }).click();
}

async function expectNoOverflow(page: Page) {
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
}

async function expectNoSeriousAxeViolations(page: Page) {
  const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(result.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
}

test('platform catalog follows the approved palette across responsive themes', async ({ page }, testInfo) => {
  const failures: string[] = [];
  page.on('pageerror', error => failures.push(`pageerror: ${error.message}`));
  page.on('response', response => { if (response.status() >= 500) failures.push(`${response.status()} ${response.url()}`); });
  page.on('requestfailed', request => { if (request.failure()?.errorText !== 'net::ERR_ABORTED') failures.push(`failed: ${request.url()}`); });
  await page.addInitScript(() => localStorage.setItem('theme', 'light'));
  await page.setViewportSize(viewports[2]);
  await scenarioResponse(page, props => { props.scenarios = visualScenarios; });

  const shell = page.locator('.app-shell');
  await expect(shell).toHaveAttribute('data-surface', 'platform');
  await expect(shell).toHaveCSS('background-color', 'rgb(230, 240, 255)');
  await expect(page.locator('.app-shell > aside')).toHaveCSS('background-color', 'rgb(255, 255, 255)');
  await expect(page.locator('.app-shell > div > header')).toHaveCSS('background-color', 'rgb(255, 255, 255)');
  await expect(page.getByRole('link', { name: 'Tabletop Scenarios', exact: true })).toHaveCSS('background-color', 'rgb(230, 240, 255)');
  await expect(page.getByRole('link', { name: 'Buat Skenario' })).toHaveCSS('background-color', 'rgb(18, 100, 232)');
  await expect(page.getByRole('link', { name: 'Buat Skenario' })).toHaveCSS('color', 'rgb(255, 255, 255)');

  const draft = page.locator('article').filter({ hasText: 'Visual QA Draft' });
  const published = page.locator('article').filter({ hasText: 'Visual QA Published' }).filter({ hasNotText: 'With Draft' });
  const publishedWithDraft = page.locator('article').filter({ hasText: 'Visual QA Published With Draft' });
  const archived = page.locator('article').filter({ hasText: 'Visual QA Archived' });
  await expect(draft.locator('.badge')).toHaveCSS('background-color', 'rgb(230, 240, 255)');
  await expect(draft.locator('.badge')).toHaveCSS('color', 'rgb(6, 77, 191)');
  await expect(published.locator('.badge')).toHaveCSS('background-color', 'rgb(191, 215, 255)');
  await expect(published.locator('.badge')).toHaveCSS('color', 'rgb(6, 59, 140)');
  await expect(archived.locator('.badge')).toHaveCSS('background-color', 'rgb(209, 213, 219)');
  await expect(archived.locator('.badge')).toHaveCSS('color', 'rgb(55, 65, 81)');
  await expect(draft).toHaveCSS('background-color', 'rgb(255, 255, 255)');
  await expect(draft).toHaveCSS('border-radius', '24px');
  await expect(page.getByRole('link', { name: 'Buat Skenario' })).toHaveCSS('min-height', '44px');
  await page.getByRole('link', { name: 'Buat Skenario' }).focus();
  await expect(page.getByRole('link', { name: 'Buat Skenario' })).toBeFocused();
  await expect(draft.getByRole('button', { name: 'Lanjutkan edit' })).toBeVisible();
  await expect(draft.getByRole('button', { name: 'Lanjutkan edit' })).toHaveCSS('min-height', '44px');
  await expect(published.getByRole('button', { name: 'Buat Draft' })).toBeVisible();
  await expect(publishedWithDraft.getByRole('button', { name: 'Lanjutkan edit' })).toBeVisible();
  await expect(publishedWithDraft.getByRole('button', { name: 'Buat Draft' })).toHaveCount(0);
  await expect(archived.getByRole('button', { name: 'Lihat riwayat' })).toBeVisible();
  await expect(archived.getByRole('button', { name: 'Arsipkan' })).toHaveCount(0);
  await page.screenshot({ path: testInfo.outputPath('platform-ttx-catalog-light-1440.png'), fullPage: true });

  await page.setViewportSize(viewports[0]);
  const mobileNavigation = page.getByRole('button', { name: 'Buka menu navigasi' });
  await mobileNavigation.click();
  await expect(page.getByRole('dialog', { name: 'SecurAware' })).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(page.getByRole('dialog', { name: 'SecurAware' })).toHaveCount(0);
  await expect(mobileNavigation).toBeFocused();

  for (const theme of ['light', 'dark'] as const) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) await page.getByRole('button', { name: 'Ganti tema' }).click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    await page.waitForTimeout(250);
    if (theme === 'dark') await expect(shell).not.toHaveCSS('background-color', 'rgb(230, 240, 255)');
    const expectedStatusColors = theme === 'light'
      ? {
          draft: ['rgb(230, 240, 255)', 'rgb(6, 77, 191)'],
          published: ['rgb(191, 215, 255)', 'rgb(6, 59, 140)'],
          archived: ['rgb(209, 213, 219)', 'rgb(55, 65, 81)'],
        }
      : {
          draft: ['rgb(23, 36, 58)', 'rgb(197, 216, 255)'],
          published: ['rgb(36, 75, 132)', 'rgb(230, 240, 255)'],
          archived: ['rgb(55, 65, 81)', 'rgb(243, 244, 246)'],
        };
    await expect(draft.locator('.badge')).toHaveCSS('background-color', expectedStatusColors.draft[0]);
    await expect(draft.locator('.badge')).toHaveCSS('color', expectedStatusColors.draft[1]);
    await expect(published.locator('.badge')).toHaveCSS('background-color', expectedStatusColors.published[0]);
    await expect(published.locator('.badge')).toHaveCSS('color', expectedStatusColors.published[1]);
    await expect(archived.locator('.badge')).toHaveCSS('background-color', expectedStatusColors.archived[0]);
    await expect(archived.locator('.badge')).toHaveCSS('color', expectedStatusColors.archived[1]);
    for (const viewport of viewports) {
      await page.setViewportSize(viewport);
      await expectNoOverflow(page);
      const columns = await page.locator('.scenario-catalog > .grid').first().evaluate(element => getComputedStyle(element).gridTemplateColumns.split(' ').length);
      expect(columns).toBe(viewport.columns);
      await expectNoSeriousAxeViolations(page);
    }
  }
  expect(failures).toEqual([]);
});

test('catalog exposes empty, error, loading, disabled and processing states', async ({ page }) => {
  await page.addInitScript(() => localStorage.setItem('theme', 'light'));
  await scenarioResponse(page, props => { props.scenarios = []; });
  await expect(page.getByText('Belum ada skenario', { exact: true })).toBeVisible();
  await page.unroute('**/platform/ttx/scenarios');

  await scenarioResponse(page, props => { props.scenarios = visualScenarios; props.errors = { scenario: 'Katalog tidak dapat dimuat.' }; });
  await expect(page.getByRole('alert')).toContainText('Katalog tidak dapat dimuat.');
  await page.unroute('**/platform/ttx/scenarios');

  await scenarioResponse(page, props => { props.scenarios = [visualScenarios[1]]; });
  let releaseVisit!: () => void;
  const pendingVisit = new Promise<void>(resolve => { releaseVisit = resolve; });
  await page.route('**/platform/ttx/scenarios/99002/edit', async route => { await pendingVisit; await route.abort('failed'); });
  await page.getByRole('button', { name: 'Kelola' }).click();
  await expect(page.getByRole('status', { name: 'Memuat skenario' })).toBeVisible();
  await expect(page.locator('.skeleton')).toHaveCount(3);
  releaseVisit();
  await expect(page.getByRole('status', { name: 'Memuat skenario' })).toHaveCount(0);

  let releaseDraft!: () => void;
  const pendingDraft = new Promise<void>(resolve => { releaseDraft = resolve; });
  await page.route('**/platform/ttx/scenarios/99002/draft', async route => { await pendingDraft; await route.abort('failed'); });
  await page.getByRole('button', { name: 'Buat Draft' }).click();
  await expect(page.getByRole('button', { name: 'Membuat draft...' })).toBeDisabled();
  releaseDraft();
});

test('platform palette does not leak into tenant, learner or public shells', async ({ page }) => {
  await page.addInitScript(() => localStorage.setItem('theme', 'light'));

  await login(page, 'admin@e2e.local');
  await expect(page.locator('.app-shell')).toHaveAttribute('data-surface', 'default');
  await expect(page.locator('.app-shell')).not.toHaveCSS('background-color', 'rgb(230, 240, 255)');

  await login(page, 'participant@e2e.local');
  await expect(page.locator('.app-shell')).toHaveAttribute('data-surface', 'default');
  await expect(page.locator('.app-shell')).not.toHaveCSS('background-color', 'rgb(230, 240, 255)');

  await page.context().clearCookies();
  await page.goto('/login');
  await expect(page.locator('[data-surface="platform"]')).toHaveCount(0);
  await expect(page.locator('body')).not.toHaveCSS('background-color', 'rgb(230, 240, 255)');
});
