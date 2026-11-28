import { defineConfig } from '@playwright/test'
import base from '../playwright.config'

export default defineConfig({
  ...base,
  testDir: '.',
  testMatch: 'intro-concurrency.drill.ts',
  globalSetup: '../browser-device-setup.ts',
  globalTeardown: '../browser-device-teardown.ts',
  retries: 0,
  projects: [{ name: 'chromium', use: { browserName: 'chromium' } }],
})
