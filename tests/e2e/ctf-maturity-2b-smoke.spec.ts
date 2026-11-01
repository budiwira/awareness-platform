import { expect, test, type Page } from '@playwright/test';
import { readFileSync } from 'fs';

const fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/ctf.json', 'utf-8'));

async function login(page: Page, email: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.getByLabel('Work Email').fill(email);
  await page.locator('input[type="password"]').fill(String(fixture.password));
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
}

test.beforeEach(async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'authenticated', 'CTF maturity smoke runs once on desktop Chromium.');
  await login(page, String(fixture.learnerEmail));
});

test('learner sees readable category filters, challenge detail, and pinned Event detail', async ({ page }) => {
  const serverErrors: string[] = [];
  page.on('response', response => {
    if (response.status() >= 500) serverErrors.push(`${response.status()} ${response.url()}`);
  });

  await page.goto('/me/ctf');
  await expect(page.getByRole('button', { name: 'Web Security', exact: true })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Security Investigation', exact: true })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'CTF Authoritative E2E' })).toBeVisible();
  await page.getByRole('button', { name: 'Web Security', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'CTF Authoritative E2E' })).toBeVisible();
  await page.getByRole('article').filter({ hasText: 'CTF Authoritative E2E' }).getByRole('link', { name: /challenge|ringkasan/i }).click();
  await expect(page).toHaveURL(new RegExp(`/me/ctf/${fixture.challengeId}$`));
  await expect(page.getByText('Web Security · Versi', { exact: false })).toBeVisible();

  await page.goto('/me/ctf/events');
  await expect(page.getByRole('heading', { name: 'My CTF Events' })).toBeVisible();
  await page.goto(`/me/ctf/events/${fixture.scheduledEventId}`);
  await expect(page.getByRole('heading', { name: 'Event Terjadwal: Siaga Phishing' })).toBeVisible();
  await expect(page.getByText('375 poin', { exact: true })).toBeVisible();
  expect(serverErrors).toEqual([]);
});
