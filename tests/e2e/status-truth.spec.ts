import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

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
  transform: (props: Record<string, any>) => void,
) {
  await page.goto(startPath);
  await page.route(`**${targetPath}`, async route => {
    const response = await route.fetch();
    const data = await response.json();
    transform(data.props);
    await route.fulfill({ response, json: data });
  }, { times: 1 });
  const target = page.getByRole('link', { name: linkName, exact: true });
  if (!await target.isVisible()) await page.getByRole('button', { name: 'Content', exact: true }).click();
  await Promise.all([
    page.waitForResponse(response => response.url().endsWith(targetPath) && response.request().headers()['x-inertia'] === 'true'),
    target.click(),
  ]);
}

function statusBadge(page: Page, label: string) {
  return page.locator('.base-badge').filter({ hasText: label }).first();
}

async function expectSemanticBadge(page: Page, label: string, variant: string) {
  const badge = statusBadge(page, label);
  await expect(badge).toBeVisible();
  await expect(badge).toHaveClass(new RegExp(`base-badge--${variant}(?:\\s|$)`));
}

async function verifyResponsiveThemes(page: Page) {
  await page.emulateMedia({ reducedMotion: 'reduce' });

  for (const theme of ['light', 'dark']) {
    if (await page.locator('html').getAttribute('data-theme') !== theme) {
      const directThemeToggle = page.getByRole('button', { name: 'Ganti tema' });
      if (await directThemeToggle.count()) {
        await directThemeToggle.click();
      } else {
        await page.getByRole('button', { name: 'Buka menu akun' }).click();
        await page.getByRole('menuitem', { name: /Gunakan tema/ }).dispatchEvent('click');
      }
    }
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);

    for (const width of [390, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    }

    const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
    expect(axe.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([]);
  }
}

test('Platform Course and content catalogs expose lifecycle-blue and archived-gray truth', async ({ page, isMobile }) => {
  test.skip(isMobile, 'The responsive matrix is controlled explicitly.');
  test.setTimeout(240_000);

  await mockInertiaNavigation(page, '/platform/dashboard', '/platform/courses', 'Courses', props => {
    props.courses = [
      { id: 99001, code: 'STATUS-DRAFT', title: 'Status Draft', retired: false, draft: { id: 1, version_number: 1 }, published: null, module_count: 0, learning_item_count: 0, updated_at: '2026-10-13T00:00:00Z' },
      { id: 99002, code: 'STATUS-PUBLISHED', title: 'Status Published', retired: false, draft: null, published: { id: 2, version_number: 1 }, module_count: 1, learning_item_count: 1, updated_at: '2026-10-13T00:00:00Z' },
      { id: 99003, code: 'STATUS-RETIRED', title: 'Status Retired', retired: true, draft: null, published: { id: 3, version_number: 1 }, module_count: 1, learning_item_count: 1, updated_at: '2026-10-13T00:00:00Z' },
    ];
    props.meta = { current_page: 1, last_page: 1, per_page: 20, total: 3 };
    props.filters = { search: null, status: null };
  });

  await expectSemanticBadge(page, 'Draft v1', 'draft');
  await expectSemanticBadge(page, 'Published v1', 'published');
  await expectSemanticBadge(page, 'Retired · Published v1', 'archived');
  await verifyResponsiveThemes(page);

  await mockInertiaNavigation(page, '/platform/dashboard', '/platform/ctf', 'CTF', props => {
    props.challenges = [
      { id: 99101, title: 'CTF Draft', lifecycle: 'active', published_version_number: null, draft_version_id: 1, draft_version_number: 1, verifier_algorithm: null, requires_rekey: false, points: null, created_at: '2026-10-13T00:00:00Z' },
      { id: 99102, title: 'CTF Published', lifecycle: 'active', published_version_number: 1, draft_version_id: null, draft_version_number: null, verifier_algorithm: 'hmac-sha256', requires_rekey: false, points: 200, created_at: '2026-10-13T00:00:00Z' },
      { id: 99103, title: 'CTF Archived', lifecycle: 'archived', published_version_number: null, draft_version_id: null, draft_version_number: null, verifier_algorithm: null, requires_rekey: false, points: null, created_at: '2026-10-13T00:00:00Z' },
    ];
  });

  await expectSemanticBadge(page, 'Draft v1', 'draft');
  await expectSemanticBadge(page, 'Terbit v1', 'published');
  await expectSemanticBadge(page, 'Diarsipkan', 'archived');
});

test('Tenant Course assignments distinguish lifecycle, attention, and cancellation', async ({ page, isMobile }) => {
  test.skip(isMobile, 'The responsive matrix is controlled explicitly.');
  test.setTimeout(240_000);
  await login(page, 'admin@e2e.local');

  const statuses = ['assigned', 'in_progress', 'needs_attention', 'completed', 'cancelled'];
  await mockInertiaNavigation(page, '/tenant/dashboard', '/tenant/course-assignments', 'Penugasan Course', props => {
    props.assignments = statuses.map((status, index) => ({
      id: 99200 + index,
      learner: { id: 1, name: `Learner ${status}`, email: `${status}@example.test` },
      course_title: `Course ${status}`,
      version_number: 1,
      status,
      assigned_at: '2026-10-13T00:00:00Z',
      progress: { percentage: 0, required_completed: 0, required_total: 1, optional_completed: 0, optional_total: 0 },
      certificate_available: false,
    }));
    props.filters = { search: '', status: null };
    props.options = { learners: [], courses: [], subscription_active: true };
  });

  await expectSemanticBadge(page, 'Ditugaskan', 'draft');
  await expectSemanticBadge(page, 'Sedang Berjalan', 'active');
  await expectSemanticBadge(page, 'Perlu Perhatian', 'warning');
  await expectSemanticBadge(page, 'Selesai', 'completed');
  await expectSemanticBadge(page, 'Dibatalkan', 'danger');
  await verifyResponsiveThemes(page);
});

test('Learner Course assignments preserve the same explicit semantic states', async ({ page, isMobile }) => {
  test.skip(isMobile, 'The responsive matrix is controlled explicitly.');
  test.setTimeout(240_000);
  await login(page, 'participant@e2e.local');

  const activeStatuses = ['assigned', 'in_progress', 'needs_attention'];
  await mockInertiaNavigation(page, '/me/dashboard', '/me/courses', 'Pembelajaran Saya', props => {
    props.current_learning = activeStatuses.map((status, index) => ({
      id: 99300 + index,
      title: `Course ${status}`,
      version_number: 1,
      status,
      assigned_at: '2026-10-13T00:00:00Z',
      progress: { percentage: 0, required_completed: 0, required_total: 1, optional_completed: 0, optional_total: 0 },
      contexts: [],
      runtime_available: true,
      certificate_available: false,
    }));
    props.completed_history = [{
      id: 99303,
      title: 'Course completed',
      version_number: 1,
      status: 'completed',
      completed_at: '2026-10-14T00:00:00Z',
      progress: { percentage: 100, required_completed: 1, required_total: 1, optional_completed: 0, optional_total: 0 },
      contexts: [],
      runtime_available: true,
      certificate_available: false,
    }];
    props.active_paths = [];
    props.completed_paths = [];
    props.active_remediations = [];
    props.completed_remediations = [];
    props.error = null;
  });

  await expectSemanticBadge(page, 'Siap dimulai', 'draft');
  await expectSemanticBadge(page, 'Sedang dipelajari', 'active');
  await expectSemanticBadge(page, 'Perlu perhatian', 'warning');
  await page.getByRole('tab', { name: /Selesai/ }).click();
  await expectSemanticBadge(page, 'Selesai', 'completed');
  await verifyResponsiveThemes(page);
});
