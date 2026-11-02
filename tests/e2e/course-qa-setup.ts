import { chromium, type FullConfig } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { resetCourseTestClock } from './course-fixture-command';

export default async function setup(config: FullConfig) {
  const baseURL = config.projects[0]?.use?.baseURL as string;
  const preflight = execFileSync('php', ['tests/Support/assert-course-test-database.php'], {
    env: process.env,
    encoding: 'utf8',
  });
  console.log(`[course-qa-setup] preflight=${preflight.trim()}`);

  console.log(`[course-qa-setup] clock=${resetCourseTestClock().trim()}`);

  const seeded = execFileSync('php', ['tests/Support/seed-course-qa-e2e.php'], {
    env: process.env,
    encoding: 'utf8',
    stdio: ['ignore', 'pipe', 'inherit'],
  });
  console.log(`[course-qa-setup] seeded=${seeded.trim()}`);

  const retirement = execFileSync('php', ['tests/Support/seed-course-retirement-e2e.php'], {
    env: process.env,
    encoding: 'utf8',
    stdio: ['ignore', 'pipe', 'inherit'],
  });
  console.log(`[course-qa-setup] retirement=${retirement.trim()}`);

  const fixture = JSON.parse(readFileSync('tests/e2e/.fixtures/course.json', 'utf8'));
  for (const field of [
    'courseId',
    'existingAssignmentId',
    'previewVersionId',
    'awarenessCourseId',
    'awarenessVersionId',
    'governanceCourseId',
    'governanceVersionId',
    'historicalGovernanceCourseId',
    'organizationLearnerId',
    'caseBuilderCourseId',
    'caseAssignmentId',
    'retirementCourseId',
    'retirementAssignmentId',
    'retirementItemId',
    'recurringCourseId',
    'recurringVersionId',
    'recurringItemId',
    'programRecurringUnitId',
    'programBlockedUnitId',
    'pathCatalogueId',
    'pathHistoricalAssignmentId',
    'pathRequireFreshAssignmentId',
    'pathBlockedAssignmentId',
    'pathCancelledAssignmentId',
    'remediationSourceAssignmentId',
    'remediationSourceCourseId',
    'remediationSourceItemId',
    'remediationTargetCourseId',
    'remediationBlockedId',
    'reportingF3OperationsUnitId',
    'reportingF3AttentionAssignmentId',
    'reportingF3ActiveRemediationId',
    'reportingF3CompletedRemediationId',
    'reportingF3CancelledRemediationId',
    'reportingF3NoRemediationAssignmentId',
    'reportingCourseId',
    'reportingF2ProgramId',
    'reportingF2HistoricalUnitId',
    'reportingF2CurrentOperationsId',
    'dashboardHistoryAssignmentIds',
  ]) {
    if (!fixture[field]) throw new Error(`Course QA fixture is missing ${field}.`);
  }

  const browser = await chromium.launch();
  const page = await browser.newPage();
  await page.goto(`${baseURL}/login`, { waitUntil: 'domcontentloaded', timeout: 60_000 });
  await page.getByLabel('Work Email').fill('superadmin@platform.local');
  await page.locator('input[type="password"]').fill('password');
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();
  await page.waitForURL('**/dashboard');
  await page.context().storageState({ path: 'tests/e2e/.auth/course-qa-superadmin.json' });
  await browser.close();
}
