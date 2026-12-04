import { defineConfig } from '@playwright/test';

export default defineConfig({
  testDir: './tests/e2e',
  workers: 1,
  timeout: 120_000,
  // Allow for slow live CAPTCHA solves while staying below the CI job timeout.
  globalTimeout: process.env.CI ? 12 * 60_000 : 0,
  maxFailures: process.env.CI ? 1 : 0,
  reporter: process.env.CI ? 'list' : 'dot',
  expect: { timeout: 10_000 },
  use: {
    browserName: 'chromium',
    baseURL: 'http://localhost:18081',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
  },
});
