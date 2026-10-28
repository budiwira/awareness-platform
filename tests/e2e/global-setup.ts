import { chromium, FullConfig } from '@playwright/test';
import { execSync } from 'child_process';
import { readFileSync } from 'fs';
import { resolve, dirname } from 'path';
import { fileURLToPath } from 'url';
import { isolatedE2eEnvironment } from './test-environment';

const __filename = fileURLToPath(import.meta.url);
const __dirname = dirname(__filename);

const E2E_BASE_URL = 'http://127.0.0.1:8001';
const E2E_ENV = {
  ...process.env,
  ...isolatedE2eEnvironment,
};

async function globalSetup(config: FullConfig) {
  Object.assign(process.env, isolatedE2eEnvironment);
  // ── 1. VERIFY SAFETY GUARD (non-destructive) ──────────────────
  // Prove the command refuses wrong environments without touching the DB.
  console.log('[global-setup] Verifying safety guard (wrong env → refuse) …');
  let guardRefused = false;
  try {
    execSync('php artisan ttx:e2e-fixture', {
      env: { ...E2E_ENV, APP_ENV: 'production' },
      stdio: 'pipe',
      timeout: 15_000,
    });
  } catch {
    guardRefused = true;
  }
  if (!guardRefused) {
    throw new Error('Safety guard did NOT refuse APP_ENV=production — aborting.');
  }
  console.log('[global-setup] Safety guard verified.');

  // ── 2. FIRST FIXTURE RUN (migrate:fresh + seed + fixtures) ─────
  console.log('[global-setup] Running ttx:e2e-fixture (run 1/2) …');
  execSync('php artisan ttx:e2e-fixture', {
    env: E2E_ENV,
    stdio: 'inherit',
    timeout: 60_000,
  });
  console.log('[global-setup] Fixture run 1 complete.');

  // ── 3. REPEATABILITY CHECK (second run proves deterministic) ───
  console.log('[global-setup] Running ttx:e2e-fixture (run 2/2 — repeatability) …');
  execSync('php artisan ttx:e2e-fixture', {
    env: E2E_ENV,
    stdio: 'inherit',
    timeout: 60_000,
  });

  const metadata = JSON.parse(
    readFileSync(resolve(__dirname, '.fixtures/ttx.json'), 'utf-8'),
  );
  if (!metadata.readySessionId || !metadata.conflictSessionId || !metadata.dirtySessionId || !metadata.pauseSessionId || !metadata.recoverySessionId || !metadata.recoveryPauseSessionId || !metadata.recoveryUnknownSessionId || !metadata.recoveryGateSessionId || !metadata.recoveryPreparationSessionId || !metadata.recoveryDebriefSessionId || !metadata.recoveryCompleteSessionId || !metadata.securitySessionId || !metadata.completedSessionId || !metadata.cancelSessionId || !metadata.cancelPausedSessionId || !metadata.cancelDebriefSessionId || !metadata.legacyExerciseId || !metadata.actors || !metadata.prerequisiteActors) {
    throw new Error('Fixture metadata missing required session IDs after repeatability run.');
  }
  console.log(`[global-setup] Repeatability verified. Ready=${metadata.readySessionId} Conflict=${metadata.conflictSessionId} Dirty=${metadata.dirtySessionId}`);

  // Legacy browser specs still exercise the compatibility Module/Quiz surfaces.
  // Seed their deterministic data only under the allowed testing environment,
  // while retaining the disposable awareness_e2e database identity.
  console.log('[global-setup] Provisioning testing-only legacy compatibility data twice for repeatability...');
  const compatibilityEnv = {
    ...E2E_ENV,
    APP_ENV: 'testing',
    DB_USERNAME: E2E_ENV.DB_OWNER_USERNAME,
    DB_PASSWORD: E2E_ENV.DB_OWNER_PASSWORD,
  };
  execSync('php artisan db:seed --class=Database\\Seeders\\DemoSeeder --force', {
    env: compatibilityEnv,
    stdio: 'inherit',
    timeout: 60_000,
  });
  execSync('php artisan db:seed --class=Database\\Seeders\\DemoSeeder --force', {
    env: compatibilityEnv,
    stdio: 'inherit',
    timeout: 60_000,
  });

  console.log('[global-setup] Provisioning Course journey fixtures twice for repeatability…');
  for (const unsafeEnv of [
    { ...E2E_ENV, APP_ENV: 'production' },
    { ...E2E_ENV, DB_DATABASE: 'awareness_testing', DB_OWNER_DATABASE: 'awareness_testing' },
    { ...E2E_ENV, DB_DATABASE: 'awareness_dev', DB_OWNER_DATABASE: 'awareness_dev' },
  ]) {
    let courseGuardRefused = false;
    try {
      execSync('php artisan course:e2e-fixture', { env: unsafeEnv, stdio: 'pipe', timeout: 15_000 });
    } catch {
      courseGuardRefused = true;
    }
    if (!courseGuardRefused) throw new Error('Course fixture safety guard accepted an unsafe environment or database.');
  }

  execSync('php artisan course:e2e-fixture', { env: E2E_ENV, stdio: 'inherit', timeout: 60_000 });
  execSync('php artisan course:e2e-fixture', { env: E2E_ENV, stdio: 'inherit', timeout: 60_000 });
  const courseMetadata = JSON.parse(readFileSync(resolve(__dirname, '.fixtures/course.json'), 'utf-8'));
  if (!courseMetadata.existingAssignmentId || !courseMetadata.articleItemId || !courseMetadata.videoItemId || !courseMetadata.quizItemId || !courseMetadata.previewVersionId || !courseMetadata.previewArticleItemId || !courseMetadata.previewVideoItemId || !courseMetadata.previewQuizItemId || !courseMetadata.caseBuilderCourseId || !courseMetadata.caseBuilderVersionId || !courseMetadata.caseBuilderModuleId || !courseMetadata.caseBuilderItemId || !courseMetadata.caseAssignmentId || !courseMetadata.caseUnknownAssignmentId || !courseMetadata.caseSequentialAssignmentId || !courseMetadata.caseSequentialItemId || !courseMetadata.caseSequentialArticleItemId || !courseMetadata.caseRuntimeItemId || !courseMetadata.caseRuntimeSceneId || !courseMetadata.caseRuntimePoorOptionId || !courseMetadata.validLegacyCaseStudyId || !courseMetadata.invalidLegacyCaseStudyId || !courseMetadata.legacyInProgressLearnerEmail || !courseMetadata.legacyHistoryLearnerEmail || !courseMetadata.legacyInProgressParticipationId || !courseMetadata.legacyHistoryParticipationId || !courseMetadata.legacySceneId) {
    throw new Error('Course fixture metadata is incomplete after repeatability run.');
  }

  console.log('[global-setup] Provisioning CTF authoritative runtime fixture twiceâ€¦');
  execSync('php artisan ctf:e2e-fixture', { env: E2E_ENV, stdio: 'inherit', timeout: 30_000 });
  execSync('php artisan ctf:e2e-fixture', { env: E2E_ENV, stdio: 'inherit', timeout: 30_000 });
  const ctfMetadata = JSON.parse(readFileSync(resolve(__dirname, '.fixtures/ctf.json'), 'utf-8'));
  if (!ctfMetadata.learnerEmail || !ctfMetadata.secondLearnerEmail || !ctfMetadata.challengeId || !ctfMetadata.versionId || !ctfMetadata.candidate || !ctfMetadata.eventCandidate || !ctfMetadata.scheduledEventId || !ctfMetadata.scheduledEventChallengeId || !ctfMetadata.activeIndividualEventId || !ctfMetadata.activeIndividualEventChallengeId || !ctfMetadata.activeTeamEventId || !ctfMetadata.activeTeamEventChallengeId || !ctfMetadata.completedEventId || !ctfMetadata.completedEventChallengeId || !ctfMetadata.cancelledEventId || !ctfMetadata.cancelledEventChallengeId || !ctfMetadata.leaderboardOutsideEmail || !ctfMetadata.leaderboardNoResultEmail || !ctfMetadata.leaderboardOptOutEmail || !ctfMetadata.leaderboardForeignName || !ctfMetadata.leaderboardForeignPoints || !ctfMetadata.analyticsAdminEmail || !ctfMetadata.eventAdminEmail || !ctfMetadata.analyticsEmptyAdminEmail) {
    throw new Error('CTF fixture metadata is incomplete after repeatability run.');
  }

  // ── 4. SUPERADMIN AUTH ────────────────────────────────────────
  // Existing E2E specs depend on superadmin storageState.
  const browser = await chromium.launch();
  const saPage = await browser.newPage();

  await saPage.goto(`${E2E_BASE_URL}/login`);
  await saPage.waitForSelector('input#email', { timeout: 15000 });

  await saPage.fill('input#email', 'superadmin@platform.local');
  await saPage.locator('input[type="password"]').first().fill('password');
  await saPage.click('button[type="submit"]');

  await saPage.waitForURL('**/dashboard', { timeout: 15000 });

  await saPage.context().storageState({ path: 'tests/e2e/.auth/superadmin.json' });
  console.log('[global-setup] SuperAdmin storageState saved.');

  // ── 5. FACILITATOR AUTH ──────────────────────────────────────
  // Deterministic facilitator for facilitator-console E2E tests.
  const facPage = await browser.newPage();

  await facPage.goto(`${E2E_BASE_URL}/login`);
  await facPage.waitForSelector('input#email', { timeout: 15000 });

  await facPage.fill('input#email', 'facilitator@e2e.local');
  await facPage.locator('input[type="password"]').first().fill('password');
  await facPage.click('button[type="submit"]');

  // Facilitator (User role) lands on /me/dashboard after login.
  await facPage.waitForURL('**/dashboard', { timeout: 15000 });

  await facPage.context().storageState({ path: 'tests/e2e/.auth/facilitator.json' });
  console.log('[global-setup] Facilitator storageState saved.');

  await browser.close();
}

export default globalSetup;
