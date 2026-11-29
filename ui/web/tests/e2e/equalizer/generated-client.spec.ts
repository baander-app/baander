import { expect, test, type BrowserContext } from '@playwright/test'
import { withFixtureRun } from '../live-updates/capacity-fixtures'
import { openInstallation } from './fixtures'

test.setTimeout(180_000)

test('generated client manages a shared profile and independent output assignments across installations', async ({ browser, baseURL }) => {
  await withFixtureRun(async manifest => {
    const contexts: BrowserContext[] = []
    try {
      const first = await openInstallation(browser, baseURL, manifest.users[0], 'Generated client first installation')
      contexts.push(first.context)
      const second = await openInstallation(browser, baseURL, manifest.users[0], 'Generated client second installation')
      contexts.push(second.context)
      const foreign = await openInstallation(browser, baseURL, manifest.users[1], 'Generated client other account')
      contexts.push(foreign.context)
      const created = await first.page.evaluate(async () => {
        const clientPath = '/src/shared/api-client/gen/endpoints/index.ts'
        const settingsPath = '/src/features/settings/audio-preference-payload.ts'
        const devicePath = '/src/features/session/utils/device-id.ts'
        const client = await import(/* @vite-ignore */ clientPath) as typeof import('../../../src/shared/api-client/gen/endpoints')
        const { defaultEqSettings } = await import(/* @vite-ignore */ settingsPath) as typeof import('../../../src/features/settings/audio-preference-payload')
        const { getDeviceId } = await import(/* @vite-ignore */ devicePath) as typeof import('../../../src/features/session/utils/device-id')
        await client.postDeviceRegister({ deviceId: getDeviceId(), name: 'Generated client first installation' })
        const device = (await client.getDeviceList()).data?.find(item => item.deviceId === getDeviceId())
        if (!device?.publicId) throw new Error('The signed-in installation was not registered')
        const profile = (await client.postEqProfilesCreate({
          name: 'Generated shared correction', icon: 'headphones', payload: defaultEqSettings(),
        })).data
        const saved = (await client.putEqProfilesUpdate(profile.publicId, {
          name: 'Generated shared correction saved',
          payload: { ...defaultEqSettings(), preampDb: -4 },
          baselineRevision: profile.version,
        })).data
        const headphones = (await client.postEqOutputAssignmentsCreate({
          devicePublicId: device.publicId, outputKey: 'manual:generated-headphones',
          label: 'Generated headphones', profilePublicId: saved.publicId,
        })).data
        const speakers = (await client.postEqOutputAssignmentsCreate({
          devicePublicId: device.publicId, outputKey: 'manual:generated-speakers',
          label: 'Generated speakers', profilePublicId: saved.publicId,
        })).data
        const renamed = (await client.putEqOutputAssignmentsUpdate(speakers.publicId, {
          label: 'Generated desk speakers',
        })).data
        return { profile: saved, headphones, speakers: renamed }
      })
      expect(created.profile.version).toBeGreaterThan(1)
      expect(created.profile.payload.preampDb).toBe(-4)
      expect(created.headphones.profilePublicId).toBe(created.profile.publicId)
      expect(created.speakers.profilePublicId).toBe(created.profile.publicId)
      expect(created.speakers.label).toBe('Generated desk speakers')

      const enumerated = await second.page.evaluate(async () => {
        const path = '/src/shared/api-client/gen/endpoints/index.ts'
        const client = await import(/* @vite-ignore */ path) as typeof import('../../../src/shared/api-client/gen/endpoints')
        const [profiles, assignments] = await Promise.all([
          client.getEqProfilesIndex(), client.getEqOutputAssignmentsIndex(),
        ])
        return { profiles: profiles.data.profiles, assignments: assignments.data.assignments }
      })
      expect(enumerated.profiles).toEqual(expect.arrayContaining([
        expect.objectContaining({ publicId: created.profile.publicId, name: 'Generated shared correction saved' }),
      ]))
      expect(enumerated.assignments.filter(item => item.profilePublicId === created.profile.publicId)
        .map(item => item.publicId).sort()).toEqual([created.headphones.publicId, created.speakers.publicId].sort())

      const deletion = await second.page.evaluate(async id => {
        const path = '/src/shared/api-client/gen/endpoints/index.ts'
        const client = await import(/* @vite-ignore */ path) as typeof import('../../../src/shared/api-client/gen/endpoints')
        return client.deleteEqOutputAssignmentsDelete(id)
      }, created.headphones.publicId)
      expect(deletion.data.deleted).toBe(true)

      const denied = await foreign.page.evaluate(async ids => {
        const path = '/src/shared/api-client/gen/endpoints/index.ts'
        const client = await import(/* @vite-ignore */ path) as typeof import('../../../src/shared/api-client/gen/endpoints')
        async function status(request: Promise<unknown>): Promise<number> {
          try {
            await request
            return 200
          } catch (error) {
            return (error as { response?: { status?: number } }).response?.status ?? 0
          }
        }
        return {
          profileRead: await status(client.getEqProfilesShow(ids.profile)),
          profileWrite: await status(client.putEqProfilesUpdate(ids.profile, { name: 'Foreign edit' })),
          assignmentRead: await status(client.getEqOutputAssignmentsShow(ids.assignment)),
          assignmentDelete: await status(client.deleteEqOutputAssignmentsDelete(ids.assignment)),
        }
      }, { profile: created.profile.publicId, assignment: created.speakers.publicId })
      expect(denied).toEqual({ profileRead: 404, profileWrite: 404, assignmentRead: 404, assignmentDelete: 404 })

      const retained = await first.page.evaluate(async id => {
        const path = '/src/shared/api-client/gen/endpoints/index.ts'
        const client = await import(/* @vite-ignore */ path) as typeof import('../../../src/shared/api-client/gen/endpoints')
        const [profile, assignments] = await Promise.all([
          client.getEqProfilesShow(id), client.getEqOutputAssignmentsIndex(),
        ])
        return { profile: profile.data, assignments: assignments.data.assignments }
      }, created.profile.publicId)
      expect(retained.profile).toMatchObject({
        publicId: created.profile.publicId, name: 'Generated shared correction saved',
        version: created.profile.version, payload: { preampDb: -4 },
      })
      expect(retained.assignments.filter(item => item.profilePublicId === created.profile.publicId))
        .toEqual([expect.objectContaining({ publicId: created.speakers.publicId })])
    } finally {
      for (const context of contexts.reverse()) await context.close()
    }
  })
})
