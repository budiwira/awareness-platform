import { execFileSync } from 'node:child_process';

type CourseFixtureOption = '--capture-preview-baseline' | '--verify-preview' | '--verify-retirement-precondition' | '--verify-retirement' | '--expire-subscription' | '--reactivate-subscription';

export function runCourseFixtureCommand(option: CourseFixtureOption) {
  const isolated = process.env.COURSE_QA === '1';
  const args = isolated
    ? ['tests/Support/seed-course-qa-e2e.php', option]
    : ['artisan', 'course:e2e-fixture', option];
  const env = isolated
    ? process.env
    : { ...process.env, APP_ENV: 'e2e', DB_DATABASE: 'awareness_e2e', DB_OWNER_DATABASE: 'awareness_e2e' };

  return execFileSync('php', args, {
    cwd: process.cwd(),
    env,
    encoding: 'utf8',
  });
}

export function ageCourseVideoSession(sessionId: string) {
  if (process.env.COURSE_QA !== '1' || !/^[0-9a-f-]{36}$/i.test(sessionId)) {
    throw new Error('Course QA video session aging requires an isolated QA run and a UUID session ID.');
  }

  return execFileSync('php', ['tests/Support/seed-course-qa-e2e.php', `--age-video-session=${sessionId}`], {
    cwd: process.cwd(),
    env: process.env,
    encoding: 'utf8',
  });
}

export function resetCourseTestClock() {
  return runCourseTestClockCommand('--reset');
}

export function advanceCourseTestClock(seconds: number) {
  if (!Number.isInteger(seconds) || seconds < 1 || seconds > 86_400) {
    throw new Error('Course QA clock advancement must be an integer between 1 and 86400 seconds.');
  }

  return runCourseTestClockCommand(`--advance-seconds=${seconds}`);
}

function runCourseTestClockCommand(option: string) {
  if (process.env.COURSE_QA !== '1') {
    throw new Error('Course QA clock control requires an isolated QA run.');
  }

  return execFileSync('php', ['tests/Support/course-e2e-clock.php', option], {
    cwd: process.cwd(),
    env: process.env,
    encoding: 'utf8',
  });
}
