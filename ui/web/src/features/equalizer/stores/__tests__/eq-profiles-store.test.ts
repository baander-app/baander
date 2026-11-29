import { describe, expect, it, vi } from 'vitest'

const getProcessor = vi.hoisted(() => vi.fn())
vi.mock('@/features/player/services/audio-service', () => ({
  audioService: { getProcessor },
}))

import { useEqProfilesStore } from '../eq-profiles-store'
import { useEqProcessingStore } from '../eq-processing-store'
import { presetToBands, useEqBandsStore } from '../eq-bands-store'

describe('EQ profile ownership reset', () => {
  it('clears the server profile mirror without applying audio settings', () => {
    useEqBandsStore.setState({ enabled: true, preset: 'ROCK', bands: presetToBands('ROCK') })
    const audioSettings = useEqBandsStore.getState()
    useEqProfilesStore.getState().setProfiles([{
      publicId: 'private-profile',
      name: 'Private profile',
      icon: 'headphones',
      payload: { gain: 4 },
      isDefault: true,
      sortOrder: 0,
      version: 1,
    }])
    useEqProfilesStore.getState().setActiveProfileId('private-profile')

    useEqProfilesStore.getState().resetForPrincipal()

    expect(useEqProfilesStore.getState()).toMatchObject({
      profiles: [],
      activeProfileId: null,
      loaded: false,
    })
    expect(useEqBandsStore.getState()).toBe(audioSettings)
    expect(getProcessor).not.toHaveBeenCalled()
  })
})

const storedProfile = (version: number, gain: number) => ({
  publicId: 'headphones',
  name: 'Headphones',
  icon: 'headphones' as const,
  payload: { masterGain: gain },
  isDefault: false,
  sortOrder: 0,
  version,
})

it('keeps a dirty draft and its baseline while the active graph receives a newer revision', () => {
  const state = useEqProfilesStore.getState()
  state.resetForPrincipal()
  state.setProfiles([storedProfile(1, 1)])
  state.selectProfile('headphones')
  state.editDraft('headphones', { masterGain: 2 })
  state.setProfiles([storedProfile(3, 3)])
  expect(useEqProfilesStore.getState().drafts.headphones).toEqual({
    payload: { masterGain: 2 }, baselineRevision: 1,
  })
  expect(useEqProfilesStore.getState().profiles[0].version).toBe(3)
  expect(useEqProcessingStore.getState().masterGain).toBe(3)
  state.updateProfile('headphones', storedProfile(2, 2))
  expect(useEqProfilesStore.getState().profiles[0].version).toBe(3)
})

it('returns to its account working chain when its selected profile is deleted', () => {
  const state = useEqProfilesStore.getState()
  state.resetForPrincipal()
  state.setProfiles([storedProfile(1, 1)])
  useEqBandsStore.getState().setEnabled(false)
  state.selectProfile('headphones')
  state.removeProfile('headphones')
  expect(useEqProfilesStore.getState().activeProfileId).toBeNull()
  expect(useEqBandsStore.getState().enabled).toBe(false)
})

it('leaves the playing graph alone when an unrelated profile changes', () => {
  const state = useEqProfilesStore.getState()
  state.resetForPrincipal()
  const selected = storedProfile(1, 1)
  state.setProfiles([selected, { ...storedProfile(1, 5), publicId: 'other' }])
  state.selectProfile(selected.publicId)
  const changes = vi.fn()
  const unsubscribe = useEqProcessingStore.subscribe(changes)
  state.setProfiles([selected, { ...storedProfile(2, 8), publicId: 'other' }])
  expect(changes).not.toHaveBeenCalled()
  expect(useEqProcessingStore.getState().masterGain).toBe(1)
  unsubscribe()
})

it('keeps unsupported saved data without changing selection or the graph', () => {
  const state = useEqProfilesStore.getState()
  state.resetForPrincipal()
  state.setProfiles([storedProfile(1, 1), {
    ...storedProfile(1, 2), publicId: 'future', payload: { schemaVersion: 99, futureGain: 12 },
  }])
  state.selectProfile('headphones')
  const before = useEqProcessingStore.getState()
  const generation = useEqProfilesStore.getState().selectionGeneration
  expect(state.selectProfile('future')).toBe(false)
  expect(useEqProfilesStore.getState().activeProfileId).toBe('headphones')
  expect(useEqProfilesStore.getState().selectionGeneration).toBe(generation)
  expect(useEqProcessingStore.getState()).toBe(before)
  expect(useEqProfilesStore.getState().profiles.find(profile => profile.publicId === 'future')?.payload)
    .toEqual({ schemaVersion: 99, futureGain: 12 })
  expect(() => state.setProfiles([{ ...storedProfile(2, 2), payload: { schemaVersion: 99 } }])).not.toThrow()
  expect(useEqProfilesStore.getState().activeProfileId).toBe('headphones')
  expect(useEqProcessingStore.getState()).toBe(before)
})

it('selects an empty historical PHP payload without changing the graph', () => {
  const state = useEqProfilesStore.getState()
  state.resetForPrincipal()
  state.setProfiles([{ ...storedProfile(1, 0), payload: [] as unknown as Record<string, unknown> }])
  const before = useEqProcessingStore.getState()
  expect(state.selectProfile('headphones')).toBe(true)
  expect(useEqProfilesStore.getState().activeProfileId).toBe('headphones')
  expect(useEqProcessingStore.getState()).toBe(before)
})


it('does not restore a previous account profile from a queued draft edit', async () => {
  const state = useEqProfilesStore.getState()
  state.resetForPrincipal()
  state.setProfiles([storedProfile(1, 1)])
  state.selectProfile('headphones')
  state.editDraft('headphones', { masterGain: 2 })
  state.setProfiles([storedProfile(2, 3)])
  useEqProcessingStore.getState().setMasterGain(4)
  expect(state.recordPlaybackEdit()).toBe(false)

  state.resetForPrincipal()
  useEqProcessingStore.getState().setMasterGain(-3)
  await Promise.resolve()

  expect(useEqProcessingStore.getState().masterGain).toBe(-3)
  expect(useEqProfilesStore.getState()).toMatchObject({
    activeProfileId: null,
    drafts: {},
    draftsNeedingResume: [],
  })
})


it('restores the full playing snapshot when a legacy profile has only partial settings', async () => {
  const state = useEqProfilesStore.getState()
  state.resetForPrincipal()
  useEqProcessingStore.getState().setStereoWidth(1.5)
  state.setProfiles([storedProfile(1, 1)])
  state.selectProfile('headphones')
  state.editDraft('headphones', { masterGain: 2, stereoWidth: 0.5 })
  state.setProfiles([storedProfile(2, 3)])

  useEqProcessingStore.getState().setStereoWidth(0.8)
  expect(state.recordPlaybackEdit()).toBe(false)
  await Promise.resolve()

  expect(useEqProcessingStore.getState().masterGain).toBe(3)
  expect(useEqProcessingStore.getState().stereoWidth).toBe(1.5)
  expect(useEqProfilesStore.getState().drafts.headphones.payload).toEqual({ masterGain: 2, stereoWidth: 0.5 })
})
