import { defineConfig, devices } from '@playwright/test';
import { isolatedE2eEnvironment } from './tests/e2e/test-environment';

const courseQaTests = [
  '**/awareness-program-core.spec.ts',
  '**/awareness-program-recurring.spec.ts',
  '**/course-builder.spec.ts',
  '**/course-awareness-taxonomy.spec.ts',
  '**/course-organization.spec.ts',
  '**/course-governance.spec.ts',
  '**/course-learning-paths.spec.ts',
  '**/course-learning-path-assignments.spec.ts',
  '**/course-targeted-remediation.spec.ts',
  '**/course-reporting.spec.ts',
  '**/course-preview.spec.ts',
  '**/course-retirement-admin.spec.ts',
  '**/course-retirement-continuation.spec.ts',
  '**/course-runtime.spec.ts',
  '**/learner-dashboard.spec.ts',
  '**/my-learning.spec.ts',
  '**/learner-evidence.spec.ts',
  '**/learner-shell.spec.ts',
  '**/zz-case-course.spec.ts',
];

export default defineConfig({
  testDir: './tests/e2e',
  fullyParallel: false,
  workers: 1,
  reporter: 'list',
  globalSetup: './tests/e2e/global-setup',
  use: {
    baseURL: 'http://127.0.0.1:8001',
    trace: 'on-first-retry',
  },
  projects: [
    {
      name: 'authenticated',
      use: {
        ...devices['Desktop Chrome'],
        storageState: 'tests/e2e/.auth/superadmin.json',
      },
      testMatch: ['**/*.spec.ts'],
      testIgnore: ['**/facilitator-*.spec.ts', ...courseQaTests],
    },
    {
      name: 'mobile',
      use: {
        ...devices['Pixel 5'],  // Chromium mobile, bukan WebKit
        storageState: 'tests/e2e/.auth/superadmin.json',
      },
      testMatch: ['**/*.spec.ts'],
      testIgnore: ['**/facilitator-*.spec.ts', '**/zz-legacy-case-containment.spec.ts', ...courseQaTests],
    },
    {
      name: 'facilitator',
      use: {
        ...devices['Desktop Chrome'],
        storageState: 'tests/e2e/.auth/facilitator.json',
      },
      testMatch: ['**/facilitator-*.spec.ts'],
    },
  ],
  webServer: {
    command: 'php artisan serve --host=127.0.0.1 --port=8001',
    port: 8001,
    reuseExistingServer: false,
    env: isolatedE2eEnvironment,
  },
});
