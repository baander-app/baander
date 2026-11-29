import { useCallback } from 'react'
import { captureEqSettings } from '@/features/equalizer/stores/eq-settings'
import { useEqProfilesStore } from '@/features/equalizer/stores/eq-profiles-store'
import { mediator } from '@/shared/lib/mediator/bus'
import { SETTINGS_ACTIONS, type SettingsApplyEqPayload } from '@/features/settings/settings-actions'
import { validateAudioPreferencePayload } from '../audio-preference-payload'
import { usePreferenceSync } from './use-preference-sync'

type AudioPreferencePayload = SettingsApplyEqPayload

export function useAudioPreferences(isActive?: () => boolean) {
  const sync = usePreferenceSync<AudioPreferencePayload>({
    isActive,
    canPush: () => {
      const profiles = useEqProfilesStore.getState()
      return profiles.activeProfileId === null && !profiles.applying
    },
    generation: () => useEqProfilesStore.getState().selectionGeneration,
    baseUrl: '/api/user/audio-preferences/',
    toPayload: (state) => ({ ...state }),
    fromPayload: validateAudioPreferencePayload,
    onRemoteUpdate: useCallback((data) => {
      const profiles = useEqProfilesStore.getState()
      profiles.rememberAccount({ ...data })
      if (profiles.activeProfileId === null) mediator.dispatch(SETTINGS_ACTIONS.APPLY_EQ, data, 'settings')
    }, []),
  })

  return {
    ...sync,
    pushToServer: () => sync.pushToServer(captureEqSettings()),
    resolveConflict: (resolution: 'mine' | 'theirs') =>
      sync.resolveConflict(resolution, captureEqSettings()),
  }
}
