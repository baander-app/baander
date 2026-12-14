import { test, expect, spaNavigate } from '../fixtures'
import { main, untilLoaded } from '../selectors'

const openTab = async (page: Parameters<typeof spaNavigate>[0], tab: string) => {
  await spaNavigate(page)(`/admin?tab=${tab}`)
  await untilLoaded(main(page)).catch(() => {})
}

test.describe('Admin - Overview tabs', () => {
  test('shows the overview heading and the tab list', async ({ asAdmin: page }) => {
    await openTab(page, 'dashboard')

    await expect(main(page).getByRole('heading', { name: 'Overview', level: 1 })).toBeVisible()
    for (const name of ['Dashboard', 'Jobs', 'Scheduler', 'Rate Limits']) {
      await expect(main(page).getByRole('tab', { name })).toBeVisible()
    }
  })

  test('Dashboard tab shows the anomaly and health sections', async ({ asAdmin: page }) => {
    await openTab(page, 'dashboard')

    await expect(main(page).getByText('Anomalies')).toBeVisible()
    await expect(main(page).getByText('System Health')).toBeVisible()
  })

  test('Jobs tab shows the status overview and the jobs table or its empty state', async ({ asAdmin: page }) => {
    await openTab(page, 'jobs')

    for (const label of ['Queued', 'Running', 'Finished', 'Failed', 'Cancelled', 'Active', 'Throughput']) {
      await expect(main(page).getByText(label, { exact: true }).first()).toBeVisible()
    }
    await expect(main(page).getByRole('heading', { name: 'Jobs', level: 2 })).toBeVisible()
    await expect(
      main(page).getByText('No jobs found').or(main(page).getByText('Queue', { exact: true })).first(),
    ).toBeVisible()
  })

  test('Scheduler tab lists the schedule columns', async ({ asAdmin: page }) => {
    await openTab(page, 'scheduler')

    await expect(main(page).getByText('Expression', { exact: true })).toBeVisible()
    await expect(main(page).getByText('Next Run', { exact: true })).toBeVisible()
  })

  test('Rate Limits tab lists the limiter columns', async ({ asAdmin: page }) => {
    await openTab(page, 'rate-limits')

    await expect(main(page).getByText('Policy', { exact: true })).toBeVisible()
    await expect(main(page).getByText('Interval', { exact: true })).toBeVisible()
  })

  test('Diagnostics tab shows the workers and runtime sections to a super admin', async ({ asAdmin: page }) => {
    await openTab(page, 'diagnostics')

    await expect(main(page).getByRole('tab', { name: 'Diagnostics' })).toBeVisible()
    await expect(main(page).getByText('Workers', { exact: true })).toBeVisible()
    await expect(main(page).getByText('Runtime', { exact: true })).toBeVisible()
  })
})

test.describe('Admin - Redirects from the old paths', () => {
  const redirects: Array<[string, string]> = [
    ['/admin/monitor', '/admin?tab=jobs'],
    ['/admin/rate-limiters', '/admin?tab=rate-limits'],
    ['/admin/diagnostics', '/admin?tab=diagnostics'],
    ['/admin/configuration', '/admin/settings?tab=config-health'],
  ]

  for (const [from, to] of redirects) {
    test(`${from} lands on ${to}`, async ({ asAdmin: page }) => {
      await page.evaluate((href) => {
        history.pushState(null, '', href)
        dispatchEvent(new PopStateEvent('popstate', { state: null }))
      }, from)

      await expect(page).toHaveURL((url) => url.pathname + url.search === to)
      await expect(main(page)).toBeVisible()
    })
  }
})
