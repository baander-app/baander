import { useEffect, useRef } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { getDeviceId } from '@/features/session/utils/device-id'
import { getDeviceList } from '@/shared/api-client/gen/endpoints'
import { useLiveCoordinator } from '@/shared/live/context'
import { audioService } from '@/features/player/services/audio-service'
import { rememberedManualOutput } from '../services/output-bindings'
import { listOutputAssignments } from '../api/output-assignments-api'
import { useEqOutputsStore, type RegisteredOutputDevice } from '../stores/eq-outputs-store'
import { useEqProfilesStore } from '../stores/eq-profiles-store'
import { checkOutputConnection, disposeOutputSession, recognizeCurrentOutput, refreshAvailableOutputs, restorePhysicalOutput, selectNamedOutput } from '../services/output-selection'

export const outputAssignmentsQueryKey = (principal: string | null) => ['eq-output-assignments', principal] as const

export function useOutputAssignments(): void {
  const principal = useAuthStore(state => state.principalSessionId)
  const authenticated = useAuthStore(state => state.isAuthenticated)
  const coordinator = useLiveCoordinator()
  const client = useQueryClient()
  const selectedOutput = useEqOutputsStore(state => state.selectedOutput)
  const devicePublicId = useEqOutputsStore(state => state.devicePublicId)
  const assignments = useEqOutputsStore(state => state.assignments)
  const profiles = useEqProfilesStore(state => state.profiles)
  const profilesLoaded = useEqProfilesStore(state => state.loaded)
  const appliedBinding = useRef<string | null>(null)
  const restoredDevice = useRef<string | null>(null)
  const query = useQuery({
    queryKey: outputAssignmentsQueryKey(principal),
    enabled: authenticated,
    queryFn: async ({ signal }) => {
      const [deviceResponse, assignments] = await Promise.all([
        getDeviceList({ signal }),
        listOutputAssignments(signal),
      ])
      const devices = (deviceResponse.data ?? []).filter((device): device is RegisteredOutputDevice =>
        typeof device.publicId === 'string' && typeof device.deviceId === 'string' && typeof device.name === 'string')
      return { devices, assignments }
    },
  })

  useEffect(() => {
    appliedBinding.current = null
    restoredDevice.current = null
    useEqOutputsStore.getState().reset()
    return disposeOutputSession
  }, [principal, authenticated])

  useEffect(() => {
    if (!authenticated || !query.data) return
    const { devices, assignments } = query.data
    const device = devices.find(item => item.deviceId === getDeviceId())
    useEqOutputsStore.getState().setAccountData(devices, device?.publicId ?? null, assignments)
    recognizeCurrentOutput(true)
    refreshAvailableOutputs().catch(() => undefined)
    if (device && restoredDevice.current !== device.publicId) {
      restoredDevice.current = device.publicId
      restorePhysicalOutput().catch(() => undefined)
      const remembered = rememberedManualOutput()
      if (!useEqOutputsStore.getState().selectedOutput && remembered
        && assignments.some(item => item.devicePublicId === device.publicId && item.outputKey === remembered.key)) {
        selectNamedOutput(remembered.key, remembered.label).catch(() => undefined)
      }
    }
  }, [authenticated, principal, query.data])

  useEffect(() => {
    if (query.isError) useEqOutputsStore.getState().setStatus('Could not refresh output assignments. Try again when the connection is available.')
  }, [query.isError])

  useEffect(() => coordinator?.registerAdapter({
    id: 'equalizer.output-assignments',
    family: 'preferences',
    isActive: () => useAuthStore.getState().isAuthenticated,
    read: async () => {
      await client.invalidateQueries({ queryKey: outputAssignmentsQueryKey(principal) })
    },
    purge: () => useEqOutputsStore.getState().reset(),
  }), [client, coordinator, principal])

  useEffect(() => coordinator?.registerAdapter({
    id: 'equalizer.output-devices',
    family: 'devices',
    isActive: () => useAuthStore.getState().isAuthenticated,
    read: async () => {
      await client.invalidateQueries({ queryKey: outputAssignmentsQueryKey(principal) })
    },
  }), [client, coordinator, principal])

  useEffect(() => {
    if (!authenticated) return
    let stopSink = () => {}
    const attach = () => {
      stopSink()
      stopSink = audioService.getProcessor()?.subscribeAudioOutput(() => recognizeCurrentOutput()) ?? (() => {})
      recognizeCurrentOutput(true)
      restorePhysicalOutput().catch(() => undefined)
    }
    attach()
    const stopProcessor = audioService.subscribeProcessor(attach)
    const changed = () => {
      checkOutputConnection().catch(() => undefined)
      refreshAvailableOutputs().catch(() => undefined)
    }
    refreshAvailableOutputs().catch(() => undefined)
    navigator.mediaDevices?.addEventListener('devicechange', changed)
    return () => {
      stopSink()
      stopProcessor()
      navigator.mediaDevices?.removeEventListener('devicechange', changed)
    }
  }, [authenticated, principal])

  useEffect(() => {
    if (!authenticated || !profilesLoaded || !query.data || query.data.assignments !== assignments) return
    const assignment = selectedOutput && assignments.find(item =>
      item.devicePublicId === devicePublicId && item.outputKey === selectedOutput.key)
    const profileId = assignment && profiles.some(profile => profile.publicId === assignment.profilePublicId)
      ? assignment.profilePublicId : null
    const binding = `${devicePublicId ?? ''}:${selectedOutput?.key ?? ''}:${profileId ?? ''}`
    if (appliedBinding.current === binding) return
    const previous = appliedBinding.current
    appliedBinding.current = binding
    if (selectedOutput || previous !== null) useEqProfilesStore.getState().selectProfile(profileId)
  }, [authenticated, assignments, devicePublicId, selectedOutput, profiles, profilesLoaded, query.data])
}
