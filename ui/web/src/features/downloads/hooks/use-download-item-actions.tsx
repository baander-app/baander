import { useMemo, useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { apiErrorReason, parseApiError } from '@/features/auth/lib/parse-api-error'
import {
  postDownloadCreate,
  type DownloadPresetResource,
} from '@/shared/api-client/gen/endpoints'
import { DownloadDialog } from '../components/DownloadDialog'
import { probeDownloadDeviceCapabilities } from '../services/capability-probe'
import {
  downloadAccount,
  getDownloadBridge,
  newRequestId,
} from '../services/download-bridge'
import { resolveDownloadDeviceId } from '../services/device-registration'
import { startTransferForDownload, type DownloadTitleMetadata } from '../services/download-transfer'
import { useDownloadDevice } from './use-download-device'
import { useDownloadPresets } from './use-download-presets'

export interface DownloadAction {
  label: string
  run: () => void
  disabled?: boolean
}

interface DownloadTarget {
  videoPublicId: string | null
  title: string
  titleMetadata?: DownloadTitleMetadata
}

/**
 * The download entries of one movie, episode or disc title, with the dialog they open. Only a
 * desktop renderer with the downloads bridge gets actions or a dialog.
 */
export function useDownloadItemActions({ videoPublicId, title, titleMetadata }: DownloadTarget) {
  const bridge = getDownloadBridge()
  const client = useQueryClient()
  const userId = useAuthStore(state => state.user?.publicId ?? null)
  const account = useMemo(() => downloadAccount(userId), [userId])
  const { deviceId, refetch: refetchDevice } = useDownloadDevice()
  const presets = useDownloadPresets(bridge ? deviceId : null)
  const defaultPreset = presets.data?.data?.find(preset => preset.isDefault) ?? null
  const [dialog, setDialog] = useState<{ open: boolean; reason: string | null }>({ open: false, reason: null })

  const startPreset = useMutation({
    mutationFn: async (preset: DownloadPresetResource) => {
      if (!videoPublicId) throw new Error('This title has no video to download.')
      const capabilities = await probeDownloadDeviceCapabilities()
      const registeredId = deviceId ?? await resolveDownloadDeviceId()
      if (deviceId === null) refetchDevice().catch(() => undefined)
      return postDownloadCreate({
        requestId: newRequestId(),
        video: videoPublicId,
        deviceId: registeredId,
        device: capabilities,
        presetId: preset.id,
      })
    },
    onSuccess: async (response) => {
      const download = response.data
      if (download && bridge) {
        Promise.resolve(startTransferForDownload(bridge, account, download, title, titleMetadata)).catch(() => undefined)
      }
      await client.invalidateQueries({ queryKey: ['/api/downloads'] }).catch(() => undefined)
    },
    onError: (error) => {
      const status = (error as { response?: { status?: number } })?.response?.status
      if (status === 409) {
        setDialog({ open: true, reason: apiErrorReason(error) ?? 'active_limit' })
        return
      }
      toast.error(parseApiError(error, 'Could not start the download. Try again.').message)
    },
  })

  const downloadActions: DownloadAction[] = []
  if (bridge && videoPublicId) {
    downloadActions.push({
      label: 'Download…',
      run: () => setDialog({ open: true, reason: null }),
    })
    if (defaultPreset) {
      downloadActions.push({
        label: `Download with ${defaultPreset.name}`,
        disabled: startPreset.isPending,
        run: () => startPreset.mutate(defaultPreset),
      })
    }
  }

  const downloadDialog = dialog.open && bridge && videoPublicId ? (
    <DownloadDialog
      open
      onOpenChange={open => {
        if (!open) setDialog({ open: false, reason: null })
      }}
      videoPublicId={videoPublicId}
      title={title}
      titleMetadata={titleMetadata}
      initialReason={dialog.reason}
    />
  ) : null

  return { downloadActions, downloadDialog, startingPreset: startPreset.isPending }
}
