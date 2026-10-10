import { defineConfig } from '@playwright/test';

export default defineConfig({
  testDir: './tests/e2e',
  testMatch: 'public-auth.quality.spec.ts',
  fullyParallel: false,
  workers: 1,
  reporter: 'list',
  use: {
    baseURL: 'http://127.0.0.1:8002',
    browserName: 'chromium',
    trace: 'on-first-retry',
  },
  webServer: [
    {
      command: 'npm run dev -- --host=127.0.0.1',
      url: 'http://127.0.0.1:5173/@vite/client',
      reuseExistingServer: true,
      timeout: 30_000,
    },
    {
      command: 'php artisan serve --host=127.0.0.1 --port=8002',
      url: 'http://127.0.0.1:8002',
      reuseExistingServer: false,
      timeout: 30_000,
      env: {
        APP_ENV: 'testing',
        DB_DATABASE: 'awareness_testing',
        DB_OWNER_DATABASE: 'awareness_testing',
        MAIL_MAILER: 'array',
      },
    },
  ],
});
