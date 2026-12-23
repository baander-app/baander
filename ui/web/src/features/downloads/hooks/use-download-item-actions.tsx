import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { apiErrorReason, parseApiError } from '@/features/auth/lib/parse-api-error'
import type { DownloadPresetResource } from '@/shared/api-client/gen/endpoints'
import { DownloadDialog } from '../components/DownloadDialog'
import { probeDownloadDeviceCapabilities } from '../services/capability-probe'
import { getDownloadBridge } from '../services/download-bridge'
import { errorStatus } from '../services/server-answer'
import { startDownload } from '../services/start-download'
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
}

/**
 * The download entries of one movie, episode or disc title, with the dialog they open. Only a
 * desktop renderer with the downloads bridge gets actions or a dialog.
 */
export function useDownloadItemActions({ videoPublicId, title }: DownloadTarget) {
  const bridge = getDownloadBridge()
  const client = useQueryClient()
  const { deviceId, ensureDeviceId } = useDownloadDevice()
  const presets = useDownloadPresets(bridge ? deviceId : null)
  const defaultPreset = presets.data?.data?.find(preset => preset.isDefault) ?? null
  const [dialog, setDialog] = useState<{ open: boolean; reason: string | null }>({ open: false, reason: null })

  const startPreset = useMutation({
    mutationFn: async (preset: DownloadPresetResource) => {
      if (!videoPublicId) throw new Error('This title has no video to download.')
      const device = await probeDownloadDeviceCapabilities()
      return startDownload({ video: videoPublicId, deviceId: await ensureDeviceId(), device, presetId: preset.id })
    },
    onSuccess: () => client.invalidateQueries({ queryKey: ['/api/downloads'] }).catch(() => undefined),
    onError: (error) => {
      if (errorStatus(error) === 409) {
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
      initialReason={dialog.reason}
    />
  ) : null

  return { downloadActions, downloadDialog }
}
