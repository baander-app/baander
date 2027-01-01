import { defineConfig } from '@playwright/test'

const ADDRESS = 'http://localhost:5191'

export default defineConfig({
  testDir: '.',
  testMatch: '**/*.spec.ts',
  workers: 1,
  fullyParallel: false,
  timeout: 45_000,
  // The first page of a run waits until Vite has built its modules.
  expect: { timeout: 15_000 },
  globalTimeout: 600_000,
  retries: 0,
  forbidOnly: !!process.env.CI,
  reporter: [['list']],
  outputDir: '../../../test-results/push',
  use: {
    baseURL: ADDRESS,
    viewport: { width: 1440, height: 900 },
  },
  projects: [
    // The full browser shows notifications, which the headless shell does not.
    { name: 'chromium', use: { browserName: 'chromium', channel: 'chromium' } },
    { name: 'firefox', use: { browserName: 'firefox' } },
    { name: 'webkit', use: { browserName: 'webkit' } },
  ],
  webServer: {
    command: 'yarn vite --config vite.config.ts',
    url: `${ADDRESS}/fixture/state`,
    reuseExistingServer: false,
    timeout: 60_000,
  },
})
