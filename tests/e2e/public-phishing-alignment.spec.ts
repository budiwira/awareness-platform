import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

const password = 'password';
const viewports = [
  { width: 390, height: 844 },
  { width: 768, height: 1024 },
  { width: 1440, height: 900 },
] as const;

test.use({ storageState: { cookies: [], origins: [] } });

async function login(page: Page, email = 'admin@e2e.local') {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

async function expectNoOverflow(page: Page) {
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
}

async function expectNoSeriousAxeViolations(page: Page) {
  await page.emulateMedia({ reducedMotion: 'reduce' });
  const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
  expect(result.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
}

async function mockInertiaNavigation(
  page: Page,
  startPath: string,
  targetPath: string,
  trigger: () => Promise<void>,
  transform: (data: Record<string, any>) => void,
) {
  await page.goto(startPath);
  await page.route(`**${targetPath}`, async route => {
    const response = await route.fetch();
    const data = await response.json();
    transform(data);
    await route.fulfill({ response, json: data });
  }, { times: 1 });
  await Promise.all([
    page.waitForResponse(response => `${new URL(response.url()).pathname}${new URL(response.url()).search}` === targetPath),
    trigger(),
  ]);
}

async function renderTeachingPage(page: Page, remedialAssigned = true) {
  await mockInertiaNavigation(
    page,
    '/',
    '/login?view=signup',
    () => page.getByRole('link', { name: 'Get Started' }).first().click(),
    data => {
      data.component = 'Public/PhishingTeaching';
      data.props = { campaignTitle: 'Simulasi Kesadaran Q4', remedialAssigned };
    },
  );
}

test('landing exposes only truthful Trial and footer affordances across responsive themes', async ({ page }) => {
  for (const theme of ['light', 'dark'] as const) {
    await page.addInitScript(value => localStorage.setItem('theme', value), theme);
    await page.goto('/');
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);

    const trialLinks = page.getByRole('link', { name: 'Get Started', exact: true });
    await expect(trialLinks).toHaveCount(6);
    for (const link of await trialLinks.all()) await expect(link).toHaveAttribute('href', '/login?view=signup');
    await expect(page.getByText('Contact Admin', { exact: true })).toHaveCount(0);
    await expect(page.getByRole('img', { name: /Facebook|Instagram|LinkedIn|TikTok/ })).toHaveCount(0);
    await expect(page.locator('a[href="mailto:ptisisi@sisi.co.id"]')).toHaveText('ptisisi@sisi.co.id');

    for (const viewport of viewports) {
      await page.setViewportSize(viewport);
      await expectNoOverflow(page);
    }
    await trialLinks.first().focus();
    await expect(trialLinks.first()).toBeFocused();
    await expectNoSeriousAxeViolations(page);
  }
});

test('public phishing teaching keeps warning and positive education semantics in both themes', async ({ page }) => {
  await renderTeachingPage(page);
  await expect(page.getByRole('heading', { level: 1, name: 'Ini Adalah Simulasi Keamanan' })).toBeVisible();
  await expect(page.getByText('Kampanye: Simulasi Kesadaran Q4')).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Pelatihan Tambahan Tersedia' })).toBeVisible();
  await expect(page.locator('input')).toHaveCount(0);

  for (const theme of ['light', 'dark'] as const) {
    await page.evaluate(value => { document.documentElement.dataset.theme = value; }, theme);
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    const warningColor = await page.locator('.warning-icon').evaluate(element => getComputedStyle(element).color);
    const successColor = await page.locator('.success-icon').first().evaluate(element => getComputedStyle(element).color);
    expect(warningColor).not.toBe(successColor);
    for (const viewport of viewports) {
      await page.setViewportSize(viewport);
      await expectNoOverflow(page);
    }
    await page.getByRole('link', { name: 'Kembali ke SecurAware' }).focus();
    await expect(page.getByRole('link', { name: 'Kembali ke SecurAware' })).toBeFocused();
    await expect(page.getByRole('link', { name: 'Kembali ke SecurAware' })).toHaveAttribute('href', '/');
    await expectNoSeriousAxeViolations(page);
  }
});

test('tenant phishing history and detail remain readable without creation or delivery actions', async ({ page }) => {
  test.setTimeout(120_000);
  await login(page);
  await expect(page.getByText('Total Kampanye Tercatat', { exact: true })).toBeVisible();
  await expect(page.getByText('Klik Tercatat', { exact: true })).toBeVisible();
  await expect(page.getByText('Pengguna dengan Klik Tercatat', { exact: true })).toBeVisible();
  await expect(page.getByText('Rata-rata Click Rate', { exact: true })).toHaveCount(0);
  await expect(page.getByText('Pengguna Berisiko', { exact: true })).toHaveCount(0);
  await mockInertiaNavigation(
    page,
    '/tenant/dashboard',
    '/tenant/phishing',
    () => page.getByRole('link', { name: 'Lihat riwayat', exact: true }).click(),
    data => {
      data.component = 'Tenant/Phishing/Index';
      data.props.campaigns = [
        { id: 99101, title: 'Simulasi Draft', sender_name: 'Tim Security', subject: 'Verifikasi Akun', status: 'draft', targets_count: 3, creator: { name: 'Tenant Admin' }, created_at: '2026-10-13T00:00:00Z' },
        { id: 99102, title: 'Simulasi Berjalan', sender_name: 'Tim Security', subject: 'Pembaruan Akses', status: 'running', targets_count: 8, creator: { name: 'Tenant Admin' }, created_at: '2026-10-12T00:00:00Z' },
        { id: 99103, title: 'Simulasi Selesai', sender_name: 'Tim Security', subject: 'Dokumen Bersama', status: 'completed', targets_count: 5, creator: { name: 'Tenant Admin' }, created_at: '2026-10-11T00:00:00Z' },
      ];
    },
  );

  for (const label of ['Draft', 'Berjalan', 'Selesai']) await expect(page.getByText(label, { exact: true })).toBeVisible();
  await expect(page.getByRole('link', { name: 'Buat Kampanye' })).toHaveCount(0);
  await expect(page.getByText('Pembuatan dan pengiriman kampanye baru telah dinonaktifkan.')).toBeVisible();
  const campaignLink = page.getByRole('link', { name: /Simulasi Draft/ });
  await campaignLink.focus();
  await expect(campaignLink).toBeFocused();
  for (const theme of ['light', 'dark'] as const) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) await page.getByRole('button', { name: 'Ganti tema' }).click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    for (const viewport of viewports) {
      await page.setViewportSize(viewport);
      await expectNoOverflow(page);
    }
    await expectNoSeriousAxeViolations(page);
  }

  await page.setViewportSize(viewports[2]);
  await mockInertiaNavigation(
    page,
    '/tenant/dashboard',
    '/tenant/phishing',
    () => page.getByRole('link', { name: 'Lihat riwayat', exact: true }).click(),
    data => {
      data.component = 'Tenant/Phishing/Show';
      data.props.campaign = { id: 99201, title: 'Simulasi Aman', status: 'draft', sender_name: 'Security Team', subject: 'Uji kesadaran', body_template: 'Konten simulasi {{link}}' };
      data.props.targets = [{ id: 1, user_name: 'Target Satu', user_email: 'target@example.test', status: 'sent', clicked_at: null }];
      data.props.stats = { total: 1, recorded_clicks: 0 };
    },
  );
  await expect(page.getByRole('button', { name: 'Kirim Sekarang' })).toHaveCount(0);
  await expect(page.getByText('Draft historis hanya-baca')).toBeVisible();
  await expect(page.getByText('Belum dikirim', { exact: true })).toBeVisible();
  await expect(page.getByText('Click Rate', { exact: true })).toHaveCount(0);
  await expect(page.getByText('Klik Tercatat', { exact: true })).toBeVisible();
  await expect(page.getByRole('link', { name: 'Kembali', exact: true })).toHaveAttribute('href', /\/tenant\/phishing$/);
  for (const viewport of viewports) {
    await page.setViewportSize(viewport);
    await expectNoOverflow(page);
  }
  await expectNoSeriousAxeViolations(page);
});

test('tenant phishing frozen creation and empty history states explain the read-only contract', async ({ page }) => {
  await login(page);

  await page.goto('/tenant/phishing/create');
  await expect(page.getByRole('heading', { name: 'Pembuatan kampanye tidak tersedia' })).toBeVisible();
  await expect(page.getByRole('link', { name: 'Kembali ke riwayat kampanye' })).toHaveAttribute('href', /\/tenant\/phishing$/);
  await expect(page.locator('form')).toHaveCount(0);
  await expectNoOverflow(page);
  await expectNoSeriousAxeViolations(page);

  await mockInertiaNavigation(
    page,
    '/tenant/dashboard',
    '/tenant/phishing',
    () => page.getByRole('link', { name: 'Lihat riwayat', exact: true }).click(),
    data => {
      data.component = 'Tenant/Phishing/Index';
      data.props.campaigns = [];
    },
  );
  await expect(page.getByRole('heading', { name: 'Belum ada catatan kampanye' })).toBeVisible();
  await expect(page.getByText('Organisasi ini belum memiliki kampanye phishing historis untuk ditinjau.')).toBeVisible();
  await expect(page.getByRole('link', { name: 'Buat Kampanye' })).toHaveCount(0);
});

test('FeatureLocked remains informative and exposes no unavailable phishing operation', async ({ page }) => {
  await login(page);
  await mockInertiaNavigation(
    page,
    '/tenant/dashboard',
    '/tenant/phishing',
    () => page.getByRole('link', { name: 'Lihat riwayat', exact: true }).click(),
    data => {
      data.component = 'Shared/FeatureLocked';
      data.props = {
        ...data.props,
        title: 'Fitur Simulasi Phishing Terkunci',
        message: 'Organisasi Anda belum mengaktifkan fitur Simulasi Phishing.',
        cta: 'Hubungi admin organisasi untuk upgrade',
      };
    },
  );

  await expect(page.getByRole('heading', { name: 'Fitur Simulasi Phishing Terkunci' })).toBeVisible();
  await expect(page.getByRole('link', { name: 'Kembali ke Dashboard', exact: true })).toHaveAttribute('href', /\/dashboard$/);
  await expect(page.getByRole('button', { name: /Kirim|Buat Kampanye/ })).toHaveCount(0);
  for (const theme of ['light', 'dark'] as const) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) await page.getByRole('button', { name: 'Ganti tema' }).click();
    for (const viewport of viewports) {
      await page.setViewportSize(viewport);
      await expectNoOverflow(page);
    }
    await expectNoSeriousAxeViolations(page);
  }
});
