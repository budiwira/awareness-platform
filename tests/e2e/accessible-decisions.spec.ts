import { expect, test, type Locator, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFileSync } from 'node:fs';

const metadata = JSON.parse(readFileSync('tests/e2e/.fixtures/ttx.json', 'utf-8'));
const password = 'password';

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function mockInertiaNavigation(
  page: Page,
  startPath: string,
  targetPath: string,
  linkName: string,
  transform: (data: Record<string, any>) => void,
) {
  await page.goto(startPath);
  await page.route(`**${targetPath}`, async route => {
    const response = await route.fetch();
    const data = await response.json();
    transform(data);
    await route.fulfill({ response, json: data });
  }, { times: 1 });
  const targetLink = page.getByRole('link', { name: linkName, exact: true });
  if (!(await targetLink.isVisible())) {
    const contentToggle = page.getByRole('button', { name: 'Content', exact: true });
    if (await contentToggle.isVisible()) await contentToggle.click();
  }
  await expect(targetLink).toBeVisible();
  await Promise.all([
    page.waitForResponse(response => new URL(response.url()).pathname === targetPath),
    targetLink.click(),
  ]);
}

async function noSeriousAxe(page: Page) {
  await page.emulateMedia({ reducedMotion: 'reduce' });
  const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(result.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
}

async function expectTargetSize(locator: Locator) {
  const box = await locator.boundingBox();
  expect(box, 'interactive target must be rendered').not.toBeNull();
  expect(box?.height).toBeGreaterThanOrEqual(44);
  expect(box?.width).toBeGreaterThanOrEqual(44);
}

test('destructive archive decision preserves cancel, keyboard, focus, and single-submit behavior', async ({ page, isMobile }) => {
  test.skip(isMobile, 'Responsive coverage is controlled explicitly.');
  test.setTimeout(180_000);

  await page.goto('/platform/ctf');
  await page.getByRole('link', { name: 'Buka', exact: true }).first().click();
  await page.waitForURL(/\/platform\/ctf\/\d+\/edit$/);
  const challengeId = new URL(page.url()).pathname.split('/')[3];

  let requests = 0;
  page.on('request', request => {
    if (new URL(request.url()).pathname === `/platform/ctf/${challengeId}/archive`) requests += 1;
  });
  let release!: () => void;
  const pending = new Promise<void>(resolvePending => { release = resolvePending; });
  await page.route(`**/platform/ctf/${challengeId}/archive**`, async route => {
    await pending;
    await route.abort('failed');
  });

  const trigger = page.getByRole('button', { name: 'Arsipkan challenge', exact: true }).first();
  await trigger.focus();
  await expect(trigger).toBeFocused();
  await page.keyboard.press('Enter');
  let dialog = page.getByRole('dialog', { name: 'Arsipkan challenge?' });
  await expect(dialog).toBeVisible();
  await expect(dialog.getByRole('button', { name: 'Batal' })).toBeFocused();
  await page.keyboard.press('Tab');
  await expect(dialog.getByRole('button', { name: 'Arsipkan challenge' })).toBeFocused();
  await page.keyboard.press('Tab');
  await expect(dialog.getByRole('button', { name: 'Batal' })).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(dialog).not.toBeVisible();
  await expect(trigger).toBeFocused();
  expect(requests).toBe(0);

  for (const theme of ['light', 'dark']) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) await page.getByRole('button', { name: 'Ganti tema' }).click();
    await trigger.click();
    dialog = page.getByRole('dialog', { name: 'Arsipkan challenge?' });
    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
      expect((await dialog.boundingBox())?.width ?? width + 1).toBeLessThanOrEqual(width);
    }
    await noSeriousAxe(page);
    await dialog.getByRole('button', { name: 'Batal' }).click();
  }

  await trigger.click();
  dialog = page.getByRole('dialog', { name: 'Arsipkan challenge?' });
  const confirm = dialog.getByRole('button', { name: 'Arsipkan challenge' });
  await Promise.all([
    page.waitForRequest(request => new URL(request.url()).pathname === `/platform/ctf/${challengeId}/archive`),
    confirm.click(),
  ]);
  const processingConfirm = dialog.getByRole('button', { name: 'Mengarsipkan…' });
  await expect(processingConfirm).toBeDisabled();
  await processingConfirm.evaluate((button: HTMLButtonElement) => button.click());
  await page.keyboard.press('Escape');
  await expect(dialog).toBeVisible();
  await expect.poll(() => requests).toBe(1);
  release();
  await expect(dialog.getByRole('button', { name: 'Arsipkan challenge' })).toBeEnabled();
  await expect.poll(() => requests).toBe(1);
});

test('phishing send requires explicit confirmation and never sends on cancel', async ({ page, isMobile }) => {
  test.skip(isMobile, 'Responsive coverage is controlled explicitly.');
  test.setTimeout(180_000);
  await login(page, 'admin@e2e.local');
  await mockInertiaNavigation(page, '/tenant/dashboard', '/tenant/phishing', 'Phishing', data => {
    data.component = 'Tenant/Phishing/Show';
    data.props.campaign = { id: 99201, title: 'Simulasi Aman', status: 'draft', sender_name: 'Security Team', subject: 'Uji kesadaran', body_template: 'Konten simulasi' };
    data.props.targets = [{ id: 1, name: 'Target Satu', email: 'target@example.test', status: 'pending', clicked_at: null }];
    data.props.stats = { total: 1, clicked: 0, click_rate: 0 };
  });

  let requests = 0;
  let release!: () => void;
  const pending = new Promise<void>(resolvePending => { release = resolvePending; });
  await page.route('**/tenant/phishing/99201/send', async route => {
    requests += 1;
    await pending;
    await route.abort('failed');
  });

  const trigger = page.getByRole('button', { name: 'Kirim Sekarang' });
  await trigger.click();
  let dialog = page.getByRole('dialog', { name: 'Kirim simulasi phishing?' });
  await expect(dialog).toContainText('1 target');
  await dialog.getByRole('button', { name: 'Batal' }).click();
  expect(requests).toBe(0);
  await expect(trigger).toBeFocused();

  await trigger.click();
  dialog = page.getByRole('dialog', { name: 'Kirim simulasi phishing?' });
  await noSeriousAxe(page);
  await dialog.getByRole('button', { name: 'Kirim simulasi' }).click();
  await expect(dialog.getByRole('button', { name: 'Mengirim…' })).toBeDisabled();
  await dialog.getByRole('button', { name: 'Mengirim…' }).evaluate((button: HTMLButtonElement) => button.click());
  await expect.poll(() => requests).toBe(1);
  release();
  await expect(dialog.getByRole('button', { name: 'Kirim simulasi' })).toBeEnabled();
  await expect.poll(() => requests).toBe(1);
});

test('legacy TTX Exercise and Platform Quiz corrected controls expose 44px targets', async ({ page, isMobile }) => {
  test.skip(isMobile, 'Responsive coverage is controlled explicitly.');
  test.setTimeout(120_000);

  await page.goto('/platform/quizzes');
  await expectTargetSize(page.getByRole('button', { name: 'Buat Quiz' }));
  await page.getByRole('button', { name: 'Buat Quiz' }).click();
  await expectTargetSize(page.getByRole('button', { name: 'Simpan Quiz' }));
  await expectTargetSize(page.getByLabel('Modul training'));
  await noSeriousAxe(page);

  await login(page, 'admin@e2e.local');
  await page.goto(`/tenant/ttx/exercises/${metadata.legacyExerciseId}`);
  await expectTargetSize(page.getByRole('button', { name: '+ Tim' }));
  await expectTargetSize(page.getByRole('button', { name: '+ Inject' }));
  await page.getByRole('button', { name: '+ Tim' }).click();
  await expectTargetSize(page.getByPlaceholder('Nama tim'));
  await expectTargetSize(page.getByRole('button', { name: 'Simpan' }).first());
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
});
