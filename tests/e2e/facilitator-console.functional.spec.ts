import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFileSync } from 'child_process';
import { readFileSync } from 'fs';
import { resolve, dirname } from 'path';
import { fileURLToPath } from 'url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = dirname(__filename);
const metadata = JSON.parse(readFileSync(resolve(__dirname, '.fixtures/ttx.json'), 'utf-8'));

test.afterAll(() => {
  execFileSync('php', ['artisan', 'ttx:e2e-fixture'], {
    cwd: resolve(__dirname, '../..'),
    env: {
      ...process.env,
      APP_ENV: 'e2e',
      DB_DATABASE: 'awareness_e2e',
      DB_OWNER_DATABASE: 'awareness_e2e',
    },
    stdio: 'inherit',
  });
});

async function waitForConsoleLoad(page: Page) {
  await page.waitForSelector('.console-header', { state: 'visible', timeout: 15_000 });
}

async function loginParticipant(browser: Browser) {
  const context = await browser.newContext({
    baseURL: 'http://127.0.0.1:8001',
    storageState: { cookies: [], origins: [] },
  });
  const page = await context.newPage();
  await page.goto('/login');
  await page.getByLabel('Email').fill(metadata.actors.participant);
  await page.locator('input[type="password"]').fill('password');
  await page.locator('button[type="submit"]').click();
  await page.waitForURL('**/dashboard');
  return { context, page };
}

async function openEditableResponse(page: Page) {
  await expect(page.getByRole('form', { name: 'Respons Tim' })).toBeVisible();
  const editButton = page.getByRole('button', { name: 'Edit Keputusan Tim' });
  if (await editButton.count()) await editButton.click();
  await expect(page.getByLabel('Keputusan Tim')).toBeEnabled();
}

async function fillRequiredResponse(page: Page, suffix: string) {
  await page.getByLabel('Keputusan Tim').fill(`Keputusan ${suffix}`);
  await page.getByLabel('Alasan Keputusan').fill(`Alasan ${suffix}`);
  await page.getByLabel('Tindakan Segera').fill(`Tindakan ${suffix}`);
  await page.getByLabel('Koordinasi / Handoff').fill(`Koordinasi ${suffix}`);
}

test('facilitator and participant complete the authoritative READY to DEBRIEF lifecycle', async ({ page, browser }) => {
  test.setTimeout(90_000);
  const sessionId = metadata.readySessionId;
  await page.goto(`/ttx/sessions/${sessionId}/console`);
  await waitForConsoleLoad(page);
  await expect(page.getByText('Siap untuk dimulai')).toBeVisible();
  await page.getByRole('button', { name: 'Mulai Exercise' }).click();
  await expect(page.locator('.console-header')).toHaveAttribute('data-status', 'in_progress');

  const participant = await loginParticipant(browser);
  try {
    await participant.page.goto(`/ttx/sessions/${sessionId}/workspace`);
    for (let index = 1; index <= 3; index += 1) {
      await openEditableResponse(participant.page);
      await fillRequiredResponse(participant.page, `inject ${index}`);
      const saveResponse = participant.page.waitForResponse((response) =>
        response.url().includes(`/ttx/sessions/${sessionId}/responses`) &&
        ['POST', 'PUT'].includes(response.request().method()),
      );
      await participant.page.getByRole('button', { name: /Kirim Keputusan Tim|Perbarui Keputusan Tim/ }).click();
      expect([200, 201]).toContain((await saveResponse).status());
      await expect(participant.page.getByText('Keputusan tim berhasil dikirim.').last()).toBeVisible();

      await page.getByRole('button', { name: 'Segarkan' }).click();
      await expect(page.getByText('1 dari 1 tim sudah merespons')).toBeVisible();
      const advance = page.getByRole('button', {
        name: index === 3 ? 'Selesaikan Exercise & Buka Debrief' : 'Lanjut ke Inject Berikutnya',
      });
      await expect(advance).toBeEnabled();
      await advance.click();
      if (index < 3) {
        await expect(page.getByText('Inject berhasil dilanjutkan.').last()).toBeVisible();
        await participant.page.reload();
      } else {
        await page.waitForURL(`**/ttx/sessions/${sessionId}/debrief`);
      }
    }

    await expect(page.getByText('Debrief & Evaluasi')).toBeVisible();
    await expect(page.getByRole('button', { name: /Lanjut ke Inject|Selesaikan Exercise/ })).toHaveCount(0);
    await expect(participant.page.getByRole('button', { name: /Kirim Keputusan|Perbarui Keputusan/ })).toHaveCount(0);
  } finally {
    await participant.context.close();
  }
});

test('participant optimistic concurrency returns a real 409 and preserves the stale draft', async ({ browser }) => {
  const sessionId = metadata.conflictSessionId;
  const actorA = await loginParticipant(browser);
  const actorB = await loginParticipant(browser);
  try {
    await actorA.page.goto(`/ttx/sessions/${sessionId}/workspace`);
    await actorB.page.goto(`/ttx/sessions/${sessionId}/workspace`);
    await openEditableResponse(actorA.page);
    await openEditableResponse(actorB.page);
    await actorA.page.getByLabel('Keputusan Tim').fill('Draf stale peserta A');
    await actorB.page.getByLabel('Keputusan Tim').fill('Keputusan otoritatif peserta B');

    const updateB = actorB.page.waitForResponse((response) =>
      response.url().includes(`/ttx/sessions/${sessionId}/responses`) && response.request().method() === 'PUT',
    );
    await actorB.page.getByRole('button', { name: 'Perbarui Keputusan Tim' }).click();
    expect((await updateB).status()).toBe(200);

    const updateA = actorA.page.waitForResponse((response) =>
      response.url().includes(`/ttx/sessions/${sessionId}/responses`) && response.request().method() === 'PUT',
    );
    await actorA.page.getByRole('button', { name: 'Perbarui Keputusan Tim' }).click();
    expect((await updateA).status()).toBe(409);
    await expect(actorA.page.getByText('Keputusan tim telah berubah')).toBeVisible();
    await expect(actorA.page.getByLabel('Keputusan Tim')).toHaveValue('Draf stale peserta A');
    await actorA.page.getByRole('button', { name: 'Muat Versi Tim Terbaru' }).click();
    await expect(actorA.page.getByText('Keputusan otoritatif peserta B')).toBeVisible();
  } finally {
    await actorA.context.close();
    await actorB.context.close();
  }
});

test('participant dirty draft blocks refresh and history navigation without mutation', async ({ browser }) => {
  const sessionId = metadata.dirtySessionId;
  const participant = await loginParticipant(browser);
  try {
    await participant.page.goto(`/ttx/sessions/${sessionId}/workspace`);
    await openEditableResponse(participant.page);
    let mutations = 0;
    await participant.page.route('**/ttx/sessions/*/responses**', (route) => {
      if (['POST', 'PUT'].includes(route.request().method())) mutations += 1;
      return route.continue();
    });
    await participant.page.getByLabel('Keputusan Tim').fill('Draf lokal belum dikirim');
    await participant.page.locator('.released-list button').first().click();
    await expect(participant.page.getByText('Simpan keputusan sebelum berpindah situation update.')).toBeVisible();
    await participant.page.getByRole('button', { name: 'Segarkan' }).click();
    await expect(participant.page.getByText('Simpan keputusan atau muat versi tim terbaru sebelum menyegarkan halaman.')).toBeVisible();
    await expect(participant.page.getByLabel('Keputusan Tim')).toHaveValue('Draf lokal belum dikirim');
    expect(mutations).toBe(0);
  } finally {
    await participant.context.close();
  }
});

test('pause survives refresh and makes participant response read-only until resume', async ({ page, browser }) => {
  test.setTimeout(75_000);
  const sessionId = metadata.pauseSessionId;
  await page.goto(`/ttx/sessions/${sessionId}/console`);
  await waitForConsoleLoad(page);
  await page.getByRole('button', { name: 'Jeda Session' }).click();
  await page.getByLabel('Alasan jeda (opsional)').fill('Koordinasi browser QA');
  await page.getByRole('button', { name: 'Jeda Session' }).last().click();
  await expect(page.locator('.console-header')).toHaveAttribute('data-status', 'paused');
  await page.reload();
  await expect(page.getByText('Pertahankan bukti pause resume.')).toBeVisible();

  const participant = await loginParticipant(browser);
  try {
    await participant.page.goto(`/ttx/sessions/${sessionId}/workspace`);
    await expect(participant.page.getByText('Session sedang dijeda')).toBeVisible();
    await expect(participant.page.getByRole('button', { name: /Kirim Keputusan|Perbarui Keputusan/ })).toHaveCount(0);
    await page.getByRole('button', { name: 'Lanjutkan Session' }).click();
    await expect(page.locator('.console-header')).toHaveAttribute('data-status', 'in_progress');
    await participant.page.reload();
    await expect(participant.page.getByText('Session sedang dijeda')).toHaveCount(0);
    await openEditableResponse(participant.page);
  } finally {
    await participant.context.close();
  }
});
