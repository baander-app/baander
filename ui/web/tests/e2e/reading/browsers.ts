import { defineConfig } from '@playwright/test'

/**
 * Runs the specs of a reader in the three browser engines. Chromium and Firefox resolve the fixture host to
 * the loopback; WebKit has no such setting, so the spec routes its requests.
 */
export function readerBrowsers(name: 'reading' | 'books', port: number) {
  const host = `${name}.baander.app`

  return defineConfig({
    testMatch: '**/*.spec.ts',
    // Each test has a context and an invented server of its own.
    workers: 2,
    fullyParallel: false,
    timeout: 45_000,
    // The first page of a run waits until Vite has built its modules, which takes a busy machine longer than 5 s.
    expect: { timeout: 15_000 },
    globalTimeout: 900_000,
    retries: 0,
    forbidOnly: !!process.env.CI,
    reporter: [['list']],
    outputDir: `${import.meta.dirname}/../../../test-results/${name}`,
    testDir: `${import.meta.dirname}/../${name}`,
    use: {
      baseURL: `https://${host}:${port}`,
      ignoreHTTPSErrors: true,
      viewport: { width: 1400, height: 900 },
    },
    projects: [
      {
        name: 'chromium',
        use: {
          browserName: 'chromium',
          launchOptions: { args: [`--host-resolver-rules=MAP ${host} 127.0.0.1`, '--no-proxy-server'] },
        },
      },
      {
        name: 'firefox',
        use: {
          browserName: 'firefox',
          launchOptions: {
            firefoxUserPrefs: {
              'network.dns.localDomains': host,
              // Over HTTP/2 some module files of the development server break off, and the page never starts.
              'network.http.http2.enabled': false,
            },
          },
        },
      },
      { name: 'webkit', use: { browserName: 'webkit' } },
    ],
    webServer: {
      command: 'yarn vite --config vite.config.ts',
      url: `https://127.0.0.1:${port}`,
      ignoreHTTPSErrors: true,
      reuseExistingServer: false,
      timeout: 60_000,
    },
  })
}
