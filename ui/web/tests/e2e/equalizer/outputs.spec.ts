import { expect, test } from '@playwright/test'
import { authenticatedGet, withFixtureRun } from '../live-updates/capacity-fixtures'
import { spaNavigate } from '../fixtures'
import { applyWorkingSettings, assignNamedOutput, createProfile, openInstallations, readWorkingSettings } from './fixtures'

interface Assignment {
  publicId: string
  devicePublicId: string
  outputKey: string
  label: string
  profilePublicId: string
}

test.setTimeout(180_000)

test('named outputs restore separate corrections after reload and remain visible on another installation', async ({ browser, baseURL }) => {
  await withFixtureRun(async (manifest) => {
    const [first] = await openInstallations(browser, baseURL, manifest.users[0], ['Desk browser'])
    const observers: Awaited<ReturnType<typeof openInstallations>> = []
    try {
      await spaNavigate(first.page)('/equalizer')
      await applyWorkingSettings(first.page, { preampDb: -3 })
      const headphones = await createProfile(first.page, 'Headphones')
      await applyWorkingSettings(first.page, { preampDb: -8 })
      const speakers = await createProfile(first.page, 'Speakers')
      const outputPanel = first.page.getByRole('region', { name: 'Output profiles' })
      await assignNamedOutput(first.page, 'Desk headphones', headphones.publicId)
      await assignNamedOutput(first.page, 'Living room speakers', speakers.publicId)
      await expect.poll(async () => (await readWorkingSettings(first.page)).preampDb).toBe(-8)
      const assignments = outputPanel.getByRole('list', { name: 'Account output assignments' })
      await assignments.getByRole('listitem').filter({ hasText: 'Desk headphones' })
        .getByRole('button', { name: 'Use output', exact: true }).click()
      await expect.poll(async () => (await readWorkingSettings(first.page)).preampDb).toBe(-3)
      const beforeReload = await authenticatedGet<{ data: { assignments: Assignment[] } }>(first.page, '/api/user/eq-output-assignments/')
      await first.page.reload()
      await expect.poll(async () => (await readWorkingSettings(first.page)).preampDb).toBe(-3)
      await assignments.getByRole('listitem').filter({ hasText: 'Living room speakers' })
        .getByRole('button', { name: 'Use output', exact: true }).click()
      await expect.poll(async () => (await readWorkingSettings(first.page)).preampDb).toBe(-8)

      const [second] = await openInstallations(browser, baseURL, manifest.users[0], ['Other browser'])
      observers.push(second)
      const secondBefore = await readWorkingSettings(second.page)
      await spaNavigate(second.page)('/equalizer')
      const remoteAssignments = second.page.getByRole('list', { name: 'Account output assignments' })
      await expect(remoteAssignments.getByRole('listitem')).toHaveCount(2)
      await expect(remoteAssignments.getByRole('button', { name: 'Use output', exact: true })).toHaveCount(0)
      expect(await readWorkingSettings(second.page)).toEqual(secondBefore)
      const stored = await authenticatedGet<{ data: { assignments: Assignment[] } }>(first.page, '/api/user/eq-output-assignments/')
      expect(stored.data.assignments.map(item => item.profilePublicId).sort()).toEqual([headphones.publicId, speakers.publicId].sort())
      expect(stored.data.assignments.every(item => item.outputKey.length > 0)).toBe(true)
      expect(new Set(stored.data.assignments.map(item => item.outputKey)).size).toBe(2)
      const byId = (left: Assignment, right: Assignment) => left.publicId.localeCompare(right.publicId)
      expect([...stored.data.assignments].sort(byId)).toEqual([...beforeReload.data.assignments].sort(byId))
    } finally {
      await Promise.all(observers.map(observer => observer.context.close()))
      await first.context.close()
    }
  })
})
