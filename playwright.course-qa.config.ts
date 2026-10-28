import { defineConfig, devices } from '@playwright/test';

export default defineConfig({
  testDir: './tests/e2e',
  testMatch: [
    'learner-shell.spec.ts',
    'learner-dashboard.spec.ts',
    'learner-evidence.spec.ts',
    'my-learning.spec.ts',
    'course-runtime.spec.ts',
    'course-learning-path-assignments.spec.ts',
    'course-targeted-remediation.spec.ts',
    'zz-case-course.spec.ts',
  ],
  grepInvert: /Tenant Admin reviews, assigns, inspects, and cancels|Tenant Admin reviews and assigns one targeted remediation|Tenant Admin and learner complete the secure Course journey through certificate|Course production surfaces reflow at 390, 768 and 1440 in light and dark modes|Case Study Builder, Preview, and learner flow stay authoritative and accessible/,
  fullyParallel: false,
  workers: 1,
  reporter: 'list',
  globalSetup: './tests/e2e/course-qa-setup.ts',
  outputDir: 'report_artifacts/course-consol-5/test-results',
  use: {
    ...devices['Desktop Chrome'],
    baseURL: 'http://127.0.0.1:8012',
    storageState: 'tests/e2e/.auth/course-qa-superadmin.json',
    trace: 'on-first-retry',
  },
  webServer: {
    command: 'php artisan serve --host=127.0.0.1 --port=8012',
    port: 8012,
    reuseExistingServer: false,
    env: {
      APP_ENV: 'testing',
      DB_CONNECTION: 'pgsql',
      DB_DATABASE: 'awareness_course_testing',
      DB_OWNER_DATABASE: 'awareness_course_testing',
      DB_URL: '',
      COURSE_TEST_DATABASE: 'awareness_course_testing',
      COURSE_QA: '1',
      SESSION_DRIVER: 'file',
    },
  },
});
