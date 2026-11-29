import { withNoopGuard } from '@/shared/stores/with-noop-guard'
import { withStoreDebug } from '@/shared/stores/debug'
import { create } from 'zustand'
import { decodeEqSettings, defaultEqSettings, validateAudioPreferencePayload } from '@/features/settings/audio-preference-payload'
import type { VersionedEqSettings } from '@/features/settings/settings-actions'
import { applyEqSettings, captureEqSettings } from './eq-settings'

export const EQ_PROFILE_ICONS = ['headphones', 'speakers', 'hifi-speaker', 'wireless-speaker', 'car', 'tv', 'monitor', 'custom'] as const
export type EqProfileIcon = typeof EQ_PROFILE_ICONS[number]

export interface EqProfile {
  publicId: string
  name: string
  icon: EqProfileIcon
  deviceId?: string
  payload: Record<string, unknown> | []
  isDefault: boolean
  sortOrder: number
  version: number
  updatedAt?: string
}

interface EqProfileDraft {
  payload: Record<string, unknown>
  baselineRevision: number
}

export interface EqProfilesState {
  profiles: EqProfile[]
  activeProfileId: string | null
  loaded: boolean
  selectionGeneration: number
  applying: boolean
  accountPayload: Record<string, unknown> | null
  drafts: Record<string, EqProfileDraft>
  initializeAccount: () => void
  selectProfile: (id: string | null) => boolean
  auditionDraft: (id: string) => void
  rememberAccount: (payload: Record<string, unknown>) => void
  editDraft: (id: string, payload: Record<string, unknown>) => void
  clearDraft: (id: string) => void
  resetForPrincipal: () => void
  setProfiles: (profiles: EqProfile[]) => void
  addProfile: (profile: EqProfile) => void
  updateProfile: (id: string, updates: Partial<EqProfile>) => void
  removeProfile: (id: string) => void
  setActiveProfileId: (id: string) => void
  setLoaded: (loaded: boolean) => void
}

interface PreparedPlayback {
  settings?: VersionedEqSettings
}

function preparePlayback(payload: unknown): PreparedPlayback | null {
  const decoded = decodeEqSettings(payload)
  if (decoded.kind === 'unsupported') return null
  if (decoded.kind === 'empty') return {}
  try {
    return { settings: validateAudioPreferencePayload({ ...captureEqSettings(), ...decoded.patch }) }
  } catch {
    return null
  }
}

function applyPlayback(playback: PreparedPlayback): void {
  if (!playback.settings) return
  useEqProfilesStore.setState({ applying: true })
  try {
    applyEqSettings({ ...playback.settings })
  } finally {
    useEqProfilesStore.setState({ applying: false })
  }
}

export const useEqProfilesStore = create<EqProfilesState>()(withStoreDebug('equalizer.eq-profiles', withNoopGuard((set, get) => ({
  profiles: [],
  activeProfileId: null,
  loaded: false,
  selectionGeneration: 0,
  applying: false,
  accountPayload: null,
  drafts: {},

  initializeAccount: () => {
    if (get().accountPayload) return
    set({ applying: true })
    try {
      applyEqSettings({ ...defaultEqSettings() })
    } finally {
      set({ applying: false })
    }
    get().rememberAccount({ ...captureEqSettings() })
  },

  selectProfile: (id) => {
    const state = get()
    if (state.activeProfileId === id) return true
    const payload = id === null ? state.accountPayload : state.profiles.find(profile => profile.publicId === id)?.payload
    const playback = preparePlayback(payload)
    if (!playback) return false
    set({
      activeProfileId: id,
      selectionGeneration: state.selectionGeneration + 1,
      applying: true,
      accountPayload: state.activeProfileId === null ? { ...captureEqSettings() } : state.accountPayload,
    })
    try {
      applyPlayback(playback)
    } finally {
      set({ applying: false })
    }
    return true
  },

  auditionDraft: (id) => {
    const draft = get().drafts[id]
    if (!draft) return
    const playback = preparePlayback(draft.payload)
    if (playback && get().selectProfile(id)) applyPlayback(playback)
  },

  rememberAccount: (payload) => set({ accountPayload: payload }),

  editDraft: (id, payload) => set(state => ({
    drafts: {
      ...state.drafts,
      [id]: {
        payload,
        baselineRevision: state.drafts[id]?.baselineRevision ?? state.profiles.find(profile => profile.publicId === id)?.version ?? 0,
      },
    },
  })),

  clearDraft: (id) => set(state => ({
    drafts: Object.fromEntries(Object.entries(state.drafts).filter(([key]) => key !== id)),
  })),

  resetForPrincipal: () => set(state => ({
    profiles: [],
    activeProfileId: null,
    loaded: false,
    drafts: {},
    accountPayload: null,
    applying: false,
    selectionGeneration: state.selectionGeneration + 1,
  })),

  setProfiles: (profiles) => {
    const state = get()
    const previousById = new Map(state.profiles.map(profile => [profile.publicId, profile]))
    const merged = profiles.map(profile => {
      const previous = previousById.get(profile.publicId)
      return previous && previous.version > profile.version ? previous : profile
    })
    const before = state.profiles.find(profile => profile.publicId === state.activeProfileId)
    set({ profiles: merged, loaded: true })
    const after = merged.find(profile => profile.publicId === state.activeProfileId)
    if (state.activeProfileId && !after) {
      get().selectProfile(null)
    } else if (after && (!before || after.version > before.version)) {
      const playback = preparePlayback(after.payload)
      if (playback) applyPlayback(playback)
    }
  },

  addProfile: (profile) => set(state => state.profiles.some(item => item.publicId === profile.publicId)
    ? state
    : { profiles: [...state.profiles, profile] }),

  updateProfile: (id, updates) => {
    const state = get()
    const current = state.profiles.find(profile => profile.publicId === id)
    if (!current) return
    const next = { ...current, ...updates }
    if (next.version < current.version) return
    state.setProfiles(state.profiles.map(profile => profile.publicId === id ? next : profile))
  },

  removeProfile: (id) => {
    const state = get()
    if (state.activeProfileId === id) state.selectProfile(null)
    set({
      profiles: state.profiles.filter(profile => profile.publicId !== id),
      drafts: Object.fromEntries(Object.entries(state.drafts).filter(([key]) => key !== id)),
    })
  },

  setActiveProfileId: (id) => set({ activeProfileId: id }),
  setLoaded: (loaded) => set({ loaded }),
}))))
