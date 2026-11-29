import { useCallback, useEffect } from 'react'
import { useLiveCoordinator } from '@/shared/live/context'
import { captureOwnership, isCurrentOwnership } from '@/shared/live/ownership'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { useEqProfilesStore, type EqProfile } from '../stores/eq-profiles-store'
import { captureEqSettings } from '../stores/eq-settings'
import { useEqBandsStore } from '../stores/eq-bands-store'
import { useEqProcessingStore } from '../stores/eq-processing-store'
import { useOutputAssignments } from '../hooks/use-output-assignments'

export function EqProfileReconciler({ userPublicId }: { userPublicId: string }) {
  const coordinator = useLiveCoordinator()
  useOutputAssignments()
  const isActive = useCallback(() => {
    const auth = useAuthStore.getState()
    return auth.isAuthenticated && auth.user?.publicId === userPublicId
  }, [userPublicId])
  useEffect(() => {
    useEqProfilesStore.getState().initializeAccount()
    const controller = new AbortController()
    const read = async (signal: AbortSignal) => {
      const owner = captureOwnership()
      const response = await AXIOS_INSTANCE.get('/api/user/eq-profiles/', { signal })
      if (signal.aborted || controller.signal.aborted || !isActive() || !isCurrentOwnership(owner)) return
      const body = response.data?.data ?? response.data
      useEqProfilesStore.getState().setProfiles((body?.profiles ?? []) as EqProfile[])
    }
    const unregister = coordinator?.registerAdapter({ id: 'eq-profiles', family: 'preferences', isActive, read })
    if (!coordinator) read(controller.signal).catch(() => undefined)
    const edit = () => {
      const state = useEqProfilesStore.getState()
      if (state.activeProfileId && !state.applying) state.editDraft(state.activeProfileId, { ...captureEqSettings() })
    }
    const bands = useEqBandsStore.subscribe((next, previous) => {
      const keys = ['enabled', 'eqMode', 'preampDb', 'filters', 'bands', 'preset', 'visualizerMode'] as const
      if (keys.some(key => next[key] !== previous[key])) edit()
    })
    const processing = useEqProcessingStore.subscribe(edit)
    return () => {
      controller.abort()
      unregister?.()
      bands()
      processing()
    }
  }, [coordinator, isActive])
  return null
}
