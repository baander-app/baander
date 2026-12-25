import { readFile } from 'node:fs/promises'
import { expect, test } from '@playwright/test'
import { authenticatedGet, withFixtureRun } from '../live-updates/capacity-fixtures'
import { spaNavigate } from '../fixtures'
import { fixtureSongRow } from '../playback-destinations/session-tabs'
import { openInstallation, readAppliedGraph, readWorkingSettings, selectProfile, type SavedProfile } from './fixtures'

test.setTimeout(120_000)

test('imports a real AutoEq correction, exports the complete profile and rejects unsupported text before a write', async ({ browser, baseURL }) => {
  await withFixtureRun(async (manifest) => {
    const tab = await openInstallation(browser, baseURL, manifest.users[0], 'Correction import')
    try {
      await spaNavigate(tab.page)('/music/songs')
      await fixtureSongRow(tab.page).dblclick()
      await expect(tab.page.getByRole('region', { name: 'Playback', exact: true })
        .getByRole('button', { name: 'Pause', exact: true })).toBeVisible()
      await spaNavigate(tab.page)('/equalizer')
      const fixture = await readFile(new URL('../../../src/features/equalizer/__fixtures__/focal-clear-autoeq.txt', import.meta.url))
      await tab.page.getByLabel('Profile file', { exact: true }).setInputFiles({
        name: 'Focal Clear.txt',
        mimeType: 'text/plain',
        buffer: fixture,
      })
      await selectProfile(tab.page, 'Focal Clear')
      const settings = await readWorkingSettings(tab.page)
      expect(settings.eqMode).toBe('parametric')
      expect(settings.preampDb).toBe(-5.8)
      expect(settings.filters).toHaveLength(10)
      expect(settings.filters.map(filter => filter.type)).toContain('lowshelf')
      expect(settings.filters.map(filter => filter.type)).toContain('highshelf')
      await expect.poll(async () => {
        const graph = await readAppliedGraph(tab.page)
        return Math.abs((graph?.preampGain ?? 1) - 10 ** (-5.8 / 20))
      }).toBeLessThan(0.0001)
      const graph = await readAppliedGraph(tab.page)
      expect(graph?.contextState).toBe('running')
      const reference = await tab.page.evaluate(({ text, sampleRate }) => {
        const context = new OfflineAudioContext(1, 1, sampleRate)
        const frequencies = new Float32Array([73, 317, 1100, 6700, 12000])
        const response = Array.from(frequencies, () => 10 ** (-5.8 / 20))
        for (const line of text.split(/\r?\n/).slice(1)) {
          if (!line.trim()) continue
          const fields = /^Filter \d+: ON (LSC|HSC|PK) Fc ([\d.]+) Hz Gain ([\d.-]+) dB Q ([\d.]+)$/.exec(line)
          if (!fields) throw new Error(`Unrecognized reference filter: ${line}`)
          const filter = context.createBiquadFilter()
          filter.type = fields[1] === 'LSC' ? 'lowshelf' : fields[1] === 'HSC' ? 'highshelf' : 'peaking'
          filter.frequency.value = Number(fields[2])
          filter.gain.value = Number(fields[3])
          filter.Q.value = Number(fields[4])
          const magnitude = new Float32Array(frequencies.length)
          filter.getFrequencyResponse(frequencies, magnitude, new Float32Array(frequencies.length))
          magnitude.forEach((gain, index) => { response[index] *= gain })
        }
        return response.map(gain => 20 * Math.log10(gain))
      }, { text: fixture.toString('utf8'), sampleRate: graph!.sampleRate })
      // Native shelves use Butterworth Q; this source's explicit 0.70 is within 0.05 dB.
      graph!.responseDb.forEach((gain, index) => expect(Math.abs(gain - reference[index])).toBeLessThan(0.05))
      const downloaded = tab.page.waitForEvent('download')
      await tab.page.getByRole('button', { name: 'Export Bånder', exact: true }).click()
      const path = test.info().outputPath('profile.json')
      await (await downloaded).saveAs(path)
      const document = JSON.parse(await readFile(path, 'utf8')) as Record<string, unknown>
      expect(Object.keys(document).sort()).toEqual(['format', 'icon', 'name', 'schemaVersion', 'settings'])
      expect(document.settings).toEqual(settings)
      document.name = 'Focal Clear copy'
      await tab.page.getByLabel('Profile file', { exact: true }).setInputFiles({
        name: 'correction.json',
        mimeType: 'application/json',
        buffer: Buffer.from(JSON.stringify(document)),
      })
      await selectProfile(tab.page, 'Focal Clear copy')
      expect(await readWorkingSettings(tab.page)).toEqual(settings)
      const before = await authenticatedGet<{ data: { profiles: SavedProfile[] } }>(tab.page, '/api/user/eq-profiles/')
      await tab.page.getByLabel('Profile file', { exact: true }).setInputFiles({
        name: 'unsupported.txt',
        mimeType: 'text/plain',
        buffer: Buffer.from('Preamp: -4 dB\nFilter 1: ON HP Fc 100 Hz\n'),
      })
      await expect(tab.page.getByRole('alert')).toContainText('Line 2')
      const after = await authenticatedGet<{ data: { profiles: SavedProfile[] } }>(tab.page, '/api/user/eq-profiles/')
      expect(after.data.profiles).toEqual(before.data.profiles)
      expect(await readWorkingSettings(tab.page)).toEqual(settings)
    } finally {
      await tab.context.close()
    }
  })
})
