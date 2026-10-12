import AxeBuilder from '@axe-core/playwright';
import { test, expect } from '@playwright/test';
import { readFileSync } from 'fs';
import { resolve, dirname } from 'path';
import { fileURLToPath } from 'url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = dirname(__filename);

const metadata = JSON.parse(
  readFileSync(resolve(__dirname, '.fixtures/ttx.json'), 'utf-8'),
);

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/** Wait until the facilitator console header is visible (data loaded). */
async function waitForConsoleLoad(page: import('@playwright/test').Page) {
  await page.waitForSelector('.console-header', {
    state: 'visible',
    timeout: 15_000,
  });
}

/**
 * Assert there is no horizontal scrollbar (document width <= viewport width
 * plus a small tolerance for sub-pixel rounding).
 */
async function assertNoHorizontalOverflow(page: import('@playwright/test').Page) {
  const scrollWidth = await page.evaluate(() => document.documentElement.scrollWidth);
  const clientWidth = await page.evaluate(() => document.documentElement.clientWidth);
  expect(
    scrollWidth,
    `Horizontal overflow detected: scrollWidth=${scrollWidth} > clientWidth=${clientWidth}`,
  ).toBeLessThanOrEqual(clientWidth + 2);
}

async function expectNoSeriousAxeViolations(page: import('@playwright/test').Page) {
  const results = await new AxeBuilder({ page })
    .withTags(['wcag2a', 'wcag2aa'])
    .analyze();
  expect(results.violations.filter((violation) =>
    violation.impact === 'critical' || violation.impact === 'serious',
  )).toEqual([]);
}

function collectUnexpectedBrowserErrors(page: import('@playwright/test').Page) {
  const errors: string[] = [];
  page.on('console', (message) => {
    if (message.type() === 'error') errors.push(`console: ${message.text()}`);
  });
  page.on('requestfailed', (request) => errors.push(`requestfailed: ${request.method()} ${request.url()}`));
  page.on('response', (response) => {
    if (response.status() >= 500) errors.push(`response: ${response.status()} ${response.url()}`);
  });
  return errors;
}

async function loginParticipant(
  browser: import('@playwright/test').Browser,
  viewport?: { width: number; height: number },
) {
  const context = await browser.newContext({
    baseURL: 'http://127.0.0.1:8001',
    storageState: { cookies: [], origins: [] },
    viewport,
  });
  const page = await context.newPage();
  await page.goto('/login');
  await page.getByLabel('Email').fill(metadata.actors.participant);
  await page.locator('input[type="password"]').fill('password');
  await page.locator('button[type="submit"]').click();
  await page.waitForURL('**/dashboard');
  return { context, page };
}

// ===========================================================================
// SCENARIO 1 - RESPONSIVE / THEME QUALITY
// ===========================================================================

const viewports = [
  { name: 'Mobile 390x844', width: 390, height: 844 },
  { name: 'Tablet 768x1024', width: 768, height: 1024 },
  { name: 'Desktop 1440x900', width: 1440, height: 900 },
] as const;

for (const vp of viewports) {
  test.describe(`Responsive - ${vp.name}`, () => {
    test.use({ viewport: { width: vp.width, height: vp.height } });

    test(`console renders without horizontal overflow at ${vp.width}x${vp.height}`, async ({ page }) => {
      await page.goto(`/ttx/sessions/${metadata.readySessionId}/console`);
      await waitForConsoleLoad(page);

      // Verify key UI elements are visible
      await expect(page.locator('.console-header')).toBeVisible();
      await expect(page.getByRole('button', { name: 'Segarkan' })).toBeVisible();
      await expect(page.getByText('Fasilitator', { exact: true })).toBeVisible();
      await expect(page.locator('.console-header')).toHaveAttribute('data-status', 'ready');

      const headerTargetHeights = await page.locator('.console-header a, .console-header button').evaluateAll(
        (elements) => elements.map((element) => element.getBoundingClientRect().height),
      );
      expect(headerTargetHeights.every((height) => height >= 44)).toBe(true);

      // Timeline sidebar is visible
      await expect(page.locator('.inject-timeline')).toBeVisible();

      // No horizontal overflow
      await assertNoHorizontalOverflow(page);
    });

    test(`timeline and inject card are usable at ${vp.width}x${vp.height}`, async ({ page }) => {
      await page.goto(`/ttx/sessions/${metadata.readySessionId}/console`);
      await waitForConsoleLoad(page);

      // Click on a timeline item
      const timelineBtn = page.locator('.timeline-btn').first();
      await expect(timelineBtn).toBeVisible();
      await expect(timelineBtn).toHaveAttribute('data-status', /pending|active|locked/);
      expect(await timelineBtn.evaluate((element) => element.getBoundingClientRect().height)).toBeGreaterThanOrEqual(44);
      await timelineBtn.click();

      // Inject card should be visible
      await expect(page.locator('.inject-card')).toBeVisible();

      // No horizontal overflow after interaction
      await assertNoHorizontalOverflow(page);
    });

    test(`participant dirty-draft feedback does not overflow at ${vp.width}x${vp.height}`, async ({ browser }) => {
      const participant = await loginParticipant(browser, { width: vp.width, height: vp.height });
      try {
        await participant.page.goto(`/ttx/sessions/${metadata.dirtySessionId}/workspace`);
        const editButton = participant.page.getByRole('button', { name: 'Edit Keputusan Tim' });
        if (await editButton.isVisible()) await editButton.click();
        await participant.page.getByLabel('Keputusan Tim').fill('Draf perubahan untuk test responsif');
        await participant.page.getByRole('button', { name: 'Segarkan' }).click();
        await expect(participant.page.getByText('Simpan keputusan atau muat versi tim terbaru sebelum menyegarkan halaman.')).toBeVisible();
        await assertNoHorizontalOverflow(participant.page);
      } finally {
        await participant.context.close();
      }
    });

    test(`viewport adaptation does not require page refresh at ${vp.width}x${vp.height}`, async ({ page }) => {
      // Start at desktop viewport
      await page.setViewportSize({ width: 1440, height: 900 });
      await page.goto(`/ttx/sessions/${metadata.readySessionId}/console`);
      await waitForConsoleLoad(page);

      // Verify desktop layout: 2-column grid
      await expect(page.locator('.inject-timeline')).toBeVisible();

      // Resize to target viewport without refresh
      await page.setViewportSize({ width: vp.width, height: vp.height });

      // Console should still be functional
      await expect(page.locator('.console-header')).toBeVisible();
      await expect(page.getByRole('button', { name: 'Segarkan' })).toBeVisible();

      // No horizontal overflow after resize
      await assertNoHorizontalOverflow(page);
    });
  });
}

// ===========================================================================
// SCENARIO 2
// ===========================================================================

test.describe('Facilitator Console - Theme Toggle', () => {
  test.use({ viewport: { width: 1440, height: 900 } });

  test('console renders in dark mode (default)', async ({ page }) => {
    await page.goto(`/ttx/sessions/${metadata.readySessionId}/console`);
    await waitForConsoleLoad(page);

    // Default theme should be dark (no data-theme attribute or 'dark')
    const htmlTheme = await page.locator('html').getAttribute('data-theme');
    expect(htmlTheme === 'dark' || htmlTheme === null).toBeTruthy();

    // Verify dark theme CSS variable
    const darkBg = await page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--bg').trim());
    expect(darkBg).toBe('#0A0A0E');

    // Console renders properly
    await expect(page.locator('.console-header')).toBeVisible();
    await assertNoHorizontalOverflow(page);
  });

  test('theme toggle switches to light mode', async ({ page }) => {
    await page.goto(`/ttx/sessions/${metadata.readySessionId}/console`);
    await waitForConsoleLoad(page);

    // Ensure dark mode first
    const initialTheme = await page.locator('html').getAttribute('data-theme');
    if (initialTheme !== 'dark') {
      await page.getByRole('button', { name: 'Ganti tema' }).click();
      await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    }

    // Verify dark before toggle
    const darkBg = await page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--bg').trim());
    expect(darkBg).toBe('#0A0A0E');

    // Click theme toggle
    await page.getByRole('button', { name: 'Ganti tema' }).click();

    // Verify theme switched to light
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');

    // Verify the CSS custom property changed
    const lightBg = await page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--bg').trim());
    expect(lightBg).toBe('#f8fafc');

    // Console still renders properly
    await expect(page.locator('.console-header')).toBeVisible();
    await assertNoHorizontalOverflow(page);

    // Timeline items still visible
    await expect(page.locator('.inject-timeline')).toBeVisible();

    // Theme toggle button still functional
    await expect(page.getByRole('button', { name: 'Ganti tema' })).toBeVisible();
  });

  test('theme toggle switches back to dark mode', async ({ page }) => {
    await page.goto(`/ttx/sessions/${metadata.readySessionId}/console`);
    await waitForConsoleLoad(page);

    // Switch to light
    await page.getByRole('button', { name: 'Ganti tema' }).click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');
    const lightBg = await page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--bg').trim());
    expect(lightBg).toBe('#f8fafc');

    // Switch back to dark
    await page.getByRole('button', { name: 'Ganti tema' }).click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');

    // Verify dark CSS variable restored
    const darkBg = await page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--bg').trim());
    expect(darkBg).toBe('#0A0A0E');

    // No overflow after theme switches
    await assertNoHorizontalOverflow(page);
  });

  test('theme persists across viewport resize', async ({ page }) => {
    await page.goto(`/ttx/sessions/${metadata.readySessionId}/console`);
    await waitForConsoleLoad(page);

    // Switch to light theme
    await page.getByRole('button', { name: 'Ganti tema' }).click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');

    // Verify light theme CSS variable
    const lightBg = await page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--bg').trim());
    expect(lightBg).toBe('#f8fafc');

    // Resize to mobile
    await page.setViewportSize({ width: 390, height: 844 });

    // Theme should persist (no page refresh needed)
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');
    const persistedBg = await page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--bg').trim());
    expect(persistedBg).toBe('#f8fafc');

    // Console still functional
    await expect(page.locator('.console-header')).toBeVisible();
    await assertNoHorizontalOverflow(page);

    // Resize back to desktop
    await page.setViewportSize({ width: 1440, height: 900 });
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');
    const desktopBg = await page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--bg').trim());
    expect(desktopBg).toBe('#f8fafc');
    await assertNoHorizontalOverflow(page);
  });
});

// ===========================================================================
// SCENARIO 3 - DARK + RESPONSIVE COMBINED
// ===========================================================================

test.describe('Facilitator Console - Dark Theme + Responsive', () => {
  test.use({ viewport: { width: 390, height: 844 } });

  test('dark theme at 390x844 has no overflow', async ({ page }) => {
    // Force dark theme
    await page.addInitScript(() => {
      document.documentElement.dataset.theme = 'dark';
      localStorage.setItem('theme', 'dark');
    });

    await page.goto(`/ttx/sessions/${metadata.readySessionId}/console`);
    await waitForConsoleLoad(page);

    // Verify dark theme is active
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');

    // Verify dark theme CSS variable
    const darkBg = await page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--bg').trim());
    expect(darkBg).toBe('#0A0A0E');

    // Verify no overflow
    await assertNoHorizontalOverflow(page);

    // Verify key elements are visible
    await expect(page.locator('.console-header')).toBeVisible();
    await expect(page.locator('.inject-timeline')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Segarkan' })).toBeVisible();
  });
});

// ===========================================================================
// SCENARIO 4 - ACCESSIBILITY (WCAG 2.1 A/AA via axe)
// ===========================================================================

test.describe('Facilitator Console - Accessibility (axe WCAG 2.1 A/AA)', () => {
  test.use({ viewport: { width: 1440, height: 900 } });

  test('console page has zero critical/serious axe violations', async ({ page }) => {
    await page.goto(`/ttx/sessions/${metadata.readySessionId}/console`);
    await waitForConsoleLoad(page);

    // Click first inject to populate the main content area
    const timelineBtn = page.locator('.timeline-btn').first();
    await expect(timelineBtn).toBeVisible();
    await timelineBtn.click();
    await expect(page.locator('.inject-card')).toBeVisible();

    const results = await new AxeBuilder({ page })
      .include('.console-header')
      .include('.console-grid')
      .withTags(['wcag2a', 'wcag2aa'])
      .analyze();

    const violations = results.violations.filter(
      (v) => v.impact === 'critical' || v.impact === 'serious',
    );
    expect(
      violations,
      `Axe violations found:\n${violations.map((v) => `  [${v.impact}] ${v.id}: ${v.description}\n    ${v.nodes.map((n) => n.html).join('\n    ')}`).join('\n')}`,
    ).toEqual([]);
  });

  test('participant active response editor has zero critical/serious violations', async ({ browser }) => {
    const participant = await loginParticipant(browser, { width: 1440, height: 900 });
    try {
      await participant.page.goto(`/ttx/sessions/${metadata.conflictSessionId}/workspace`);
      const editButton = participant.page.getByRole('button', { name: 'Edit Keputusan Tim' });
      if (await editButton.isVisible()) await editButton.click();
      await expect(participant.page.getByRole('form', { name: 'Respons Tim' })).toBeVisible();
      await expectNoSeriousAxeViolations(participant.page);
    } finally {
      await participant.context.close();
    }
  });

  test('cancellation modal has zero critical/serious violations', async ({ page }) => {
    await page.goto(`/ttx/sessions/${metadata.readySessionId}/console`);
    await waitForConsoleLoad(page);
    await page.getByRole('button', { name: 'Batalkan Session' }).click();
    await expect(page.getByRole('heading', { name: 'Batalkan Session?' })).toBeVisible();
    await expectNoSeriousAxeViolations(page);
  });
});

// ===========================================================================
// SCENARIO 5 - KEYBOARD / FOCUS NAVIGATION
// ===========================================================================

test.describe('Facilitator Console - Keyboard Navigation', () => {
  test.use({ viewport: { width: 1440, height: 900 } });

  const tabUntilFocused = async (page, locator, maxTabs = 100) => {
    await expect(locator).toBeVisible();

    for (let i = 0; i < maxTabs; i += 1) {
      await page.keyboard.press('Tab');

      const isFocused = await locator.evaluate(
        (element) => element === document.activeElement,
      );

      if (isFocused) {
        return;
      }
    }

    throw new Error(
      `Target was not keyboard reachable within ${maxTabs} Tab presses`,
    );
  };

  const expectKeyboardFocusVisible = async (locator) => {
    await expect(locator).toBeFocused();

    const isFocusVisible = await locator.evaluate(
      (element) => element.matches(':focus-visible'),
    );

    expect(isFocusVisible).toBe(true);
  };

  test('console header actions are keyboard-accessible', async ({ page }) => {
    await page.goto(`/ttx/sessions/${metadata.readySessionId}/console`);
    await waitForConsoleLoad(page);

    const backLink = page.locator('.console-back');

    await tabUntilFocused(page, backLink);
    await expectKeyboardFocusVisible(backLink);

    const refreshBtn = page.getByRole('button', { name: 'Segarkan' });

    await tabUntilFocused(page, refreshBtn);
    await expectKeyboardFocusVisible(refreshBtn);
  });

  test('timeline is keyboard-navigable and selects injects', async ({ page }) => {
    await page.goto(`/ttx/sessions/${metadata.readySessionId}/console`);
    await waitForConsoleLoad(page);

    const firstTimelineBtn = page.locator('.timeline-btn').first();

    await tabUntilFocused(page, firstTimelineBtn);
    await expectKeyboardFocusVisible(firstTimelineBtn);

    await page.keyboard.press('Enter');

    await expect(page.locator('.inject-card')).toBeVisible();
  });

  test('cancellation modal supports Escape and returns focus', async ({ page }) => {
    await page.goto(`/ttx/sessions/${metadata.readySessionId}/console`);
    await waitForConsoleLoad(page);
    const cancelButton = page.getByRole('button', { name: 'Batalkan Session' });
    await cancelButton.click();
    await expect(page.getByRole('heading', { name: 'Batalkan Session?' })).toBeVisible();
    await expect(page.getByLabel('Alasan pembatalan')).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('heading', { name: 'Batalkan Session?' })).not.toBeVisible();
    await expect(cancelButton).toBeFocused();
  });

  test('progression controls are keyboard-accessible without mutating session state', async ({ page }) => {
    await page.goto(`/ttx/sessions/${metadata.readySessionId}/console`);
    await waitForConsoleLoad(page);

    const startBtn = page.getByRole('button', {
      name: 'Mulai Exercise',
    });

    await expect(startBtn).toBeVisible();
    await expect(startBtn).toBeEnabled();

    await tabUntilFocused(page, startBtn);
    await expectKeyboardFocusVisible(startBtn);

    // Deliberately do NOT click Start.
    // This test must not mutate the shared READY fixture.
  });
});


// ===========================================================================
// SCENARIO 6 - MUTATION 403 ACCESS-DENIED UX
// ===========================================================================

test.describe('Facilitator Console - Mutation 403 Access Denied', () => {
  test.use({ viewport: { width: 1440, height: 900 } });

  test('start exercise 403 shows "Akses ditolak" banner (not "Gagal Memuat")', async ({ page }) => {
    await page.goto(`/ttx/sessions/${metadata.readySessionId}/console`);
    await waitForConsoleLoad(page);

    await page.route(
      `**/ttx/sessions/${metadata.readySessionId}/start`,
      (route) =>
        route.fulfill({
          status: 403,
          contentType: 'application/json',
          body: JSON.stringify({
            message: 'Forbidden',
          }),
        }),
    );

    const startBtn = page.getByRole('button', {
      name: 'Mulai Exercise',
    });

    await expect(startBtn).toBeVisible();
    await expect(startBtn).toBeEnabled();

    await startBtn.click();

    await expect(
      page.getByText('Akses ditolak'),
    ).toBeVisible({
      timeout: 10_000,
    });

    await expect(
      page.getByText(
        'Anda tidak memiliki izin untuk melakukan tindakan ini.',
      ),
    ).toBeVisible();

    await expect(
      page.getByText('Gagal Memuat'),
    ).not.toBeVisible();

    await expect(
      page.getByRole('button', { name: 'Coba Lagi' }),
    ).not.toBeVisible();

    await expect(
      page.locator('.console-header'),
    ).toBeVisible();

    await expect(
      page.locator('.inject-timeline'),
    ).toBeVisible();
  });

  test('advance inject 403 shows "Akses ditolak" banner', async ({ page }) => {
    await page.goto(`/ttx/sessions/${metadata.dirtySessionId}/console`);
    await waitForConsoleLoad(page);

    const advanceBtn = page.getByRole('button', {
      name: /Lanjut ke Inject Berikutnya|Selesaikan Exercise/,
    });

    await expect(advanceBtn).toBeVisible();

    await expect(advanceBtn).toBeEnabled({
      timeout: 10_000,
    });

    // Intercept only the progression mutation after the response
    // has been saved successfully.
    await page.route(
      `**/ttx/sessions/${metadata.dirtySessionId}/advance`,
      (route) =>
        route.fulfill({
          status: 403,
          contentType: 'application/json',
          body: JSON.stringify({
            message: 'Forbidden',
          }),
        }),
    );

    await advanceBtn.click();
    const confirmAdvance = page.getByRole('button', { name: 'Tetap Lanjutkan' });
    if (await confirmAdvance.isVisible()) await confirmAdvance.click();

    await expect(
      page.getByText('Akses ditolak'),
    ).toBeVisible({
      timeout: 10_000,
    });

    await expect(
      page.getByText(
        'Anda tidak memiliki izin untuk melakukan tindakan ini.',
      ),
    ).toBeVisible();

    await expect(
      page.getByText('Gagal Memuat'),
    ).not.toBeVisible();
  });
  test('participant response save 403 shows "Akses ditolak" in editor (not "Gagal")', async ({ browser }) => {
    const participant = await loginParticipant(browser, { width: 1440, height: 900 });
    try {
      const page = participant.page;
      await page.goto(`/ttx/sessions/${metadata.dirtySessionId}/workspace`);
      const editButton = page.getByRole('button', { name: 'Edit Keputusan Tim' });
      if (await editButton.isVisible()) await editButton.click();
      await expect(page.getByRole('form', { name: 'Respons Tim' })).toBeVisible();
      await page.getByLabel('Keputusan Tim').fill('Keputusan untuk uji 403');
      await page.getByLabel('Alasan Keputusan').fill('Alasan uji 403');
      await page.getByLabel('Tindakan Segera').fill('Tindakan uji 403');
      await page.getByLabel('Koordinasi / Handoff').fill('Koordinasi uji 403');
      await page.route(`**/ttx/sessions/${metadata.dirtySessionId}/responses**`, (route) => {
        if (['POST', 'PUT', 'PATCH'].includes(route.request().method())) {
          return route.fulfill({ status: 403, contentType: 'application/json', body: JSON.stringify({ message: 'Forbidden' }) });
        }
        return route.continue();
      });
      await page.getByRole('button', { name: /Kirim Keputusan Tim|Perbarui Keputusan Tim/ }).click();
      const editor = page.locator('.response-editor');
      await expect(editor.getByText('Akses ditolak')).toBeVisible({ timeout: 10_000 });
      await expect(editor.getByText('Anda tidak memiliki izin untuk mengubah keputusan ini.')).toBeVisible();
      await expect(editor.locator('.base-alert').filter({ hasText: 'Gagal' })).toHaveCount(0);
    } finally {
      await participant.context.close();
    }
  });
});

test('paused console is responsive, theme-safe, keyboard reachable, and axe clean', async ({ page }) => {
  const sessionId = metadata.pauseSessionId;
  await page.goto(`/ttx/sessions/${sessionId}/console`);
  await waitForConsoleLoad(page);
  if (await page.getByRole('button', { name: 'Jeda Session' }).isVisible()) {
    await page.getByRole('button', { name: 'Jeda Session' }).click();
    await page.getByRole('button', { name: 'Jeda Session' }).last().click();
  }
  await expect(page.getByText('Session sedang dijeda')).toBeVisible();

  for (const viewport of viewports) {
    for (const theme of ['light', 'dark'] as const) {
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      await page.evaluate((selectedTheme) => localStorage.setItem('theme', selectedTheme), theme);
      await page.reload();
      await waitForConsoleLoad(page);
      await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
      await expect(page.locator('.console-header-meta').getByText('Dijeda')).toBeVisible();
      await expect(page.getByText('Session sedang dijeda')).toBeVisible();
      await expect(page.getByRole('button', { name: /Lanjutkan Session/ })).toBeVisible();
      await expect(page.getByRole('button', { name: /Lanjut ke Inject|Selesaikan Exercise/ })).toHaveCount(0);
      await assertNoHorizontalOverflow(page);

      const resumeButton = page.getByRole('button', { name: /Lanjutkan Session/ });
      await resumeButton.focus();
      await expect(resumeButton).toBeFocused();
      expect(await resumeButton.evaluate((element) => element.matches(':focus-visible'))).toBe(true);

      const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
      expect(results.violations.filter((violation) => violation.impact === 'serious' || violation.impact === 'critical')).toEqual([]);
    }
  }

  await page.getByRole('button', { name: /Lanjutkan Session/ }).click();
  await expect(page.locator('.console-header-meta').getByText('Berlangsung')).toBeVisible();
});

for (const viewport of viewports) {
  for (const theme of ['light', 'dark'] as const) {
    test(`participant active runtime is scoped, responsive, and axe clean at ${viewport.name} in ${theme}`, async ({ browser }) => {
      const context = await browser.newContext({
        storageState: { cookies: [], origins: [] },
        viewport: { width: viewport.width, height: viewport.height },
      });
      await context.addInitScript((selectedTheme) => localStorage.setItem('theme', selectedTheme), theme);
      const page = await context.newPage();
      const errors = collectUnexpectedBrowserErrors(page);

      await page.goto('/login');
      await page.getByLabel('Email').fill(metadata.actors.participant);
      await page.locator('input[type="password"]').fill('password');
      await page.locator('button[type="submit"]').click();
      await page.waitForURL('**/dashboard');
      await page.goto(`/ttx/sessions/${metadata.pauseSessionId}/workspace`);

      await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
      await expect(page.locator('.room-header')).toHaveAttribute('data-status', 'in_progress');
      await expect(page.locator('.situation')).toBeVisible();
      await expect(page.locator('.composer')).toBeVisible();
      await expect(page.getByText('Pending', { exact: true })).toHaveCount(0);
      await expect(page.getByText('Alasan pembatalan', { exact: true })).toHaveCount(0);
      await expect(page.getByText('Evaluasi Fasilitator', { exact: true })).toHaveCount(0);
      await expect(page.getByRole('button', { name: 'Batalkan Session' })).toHaveCount(0);

      const editButton = page.getByRole('button', { name: 'Edit Keputusan Tim' });
      if (await editButton.isVisible()) await editButton.click();
      await expect(page.getByLabel('Keputusan Tim')).toBeEnabled();
      expect(await page.getByLabel('Keputusan Tim').evaluate((element) => element.getBoundingClientRect().height)).toBeGreaterThanOrEqual(44);

      await assertNoHorizontalOverflow(page);
      await expectNoSeriousAxeViolations(page);
      expect(errors).toEqual([]);
      await context.close();
    });
  }
}
