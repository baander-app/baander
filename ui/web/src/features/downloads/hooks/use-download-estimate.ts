import { useEffect, useState } from 'react'
import {
  getDownloadEstimateShow,
  postDownloadEstimateCreate,
  type DownloadDeviceCapabilities,
  type DownloadEstimateResource,
  type DownloadSelectionRequest,
} from '@/shared/api-client/gen/endpoints'
import { choiceReasonText } from '../services/download-presentation'

const ESTIMATE_POLL_MS = 500

export type DownloadEstimateStatus = 'idle' | 'loading' | 'queued' | 'running' | 'ready' | 'failed'

export interface DownloadEstimateState {
  status: DownloadEstimateStatus
  estimate: DownloadEstimateResource | null
  error: string | null
}

function wait(ms: number, signal: AbortSignal): Promise<void> {
  return new Promise(resolve => {
    if (signal.aborted) {
      resolve()
      return
    }
    const timer = setTimeout(done, ms)
    function done() {
      clearTimeout(timer)
      signal.removeEventListener('abort', done)
      resolve()
    }
    signal.addEventListener('abort', done, { once: true })
  })
}

function stateFromEstimate(estimate: DownloadEstimateResource): DownloadEstimateState {
  if (estimate.state === 'ready') {
    return { status: 'ready', estimate, error: null }
  }
  if (estimate.state === 'queued') {
    return { status: 'queued', estimate, error: null }
  }
  if (estimate.state === 'running') {
    return { status: 'running', estimate, error: null }
  }
  return {
    status: 'failed',
    estimate,
    error: choiceReasonText(estimate.reason ?? 'encode_failed'),
  }
}

/**
 * Requests a size estimate for one selection and follows a measured quality estimate until it
 * settles. Changing the selection or closing the dialog abandons only the local polling.
 */
export function useDownloadEstimate(
  enabled: boolean,
  videoPublicId: string,
  device: DownloadDeviceCapabilities | null,
  selectionKey: string | null,
  attempt: number,
): DownloadEstimateState {
  const [state, setState] = useState<DownloadEstimateState>({ status: 'idle', estimate: null, error: null })

  useEffect(() => {
    const controller = new AbortController()
    let cancelled = false

    const run = async () => {
      if (!enabled || !selectionKey || videoPublicId === '' || !device) {
        setState({ status: 'idle', estimate: null, error: null })
        return
      }
      const selection = JSON.parse(selectionKey) as DownloadSelectionRequest
      setState({ status: 'loading', estimate: null, error: null })
      try {
        const created = await postDownloadEstimateCreate({
          video: videoPublicId,
          device,
          selection,
        }, { signal: controller.signal })
        if (cancelled) return
        let current = created.data
        setState(stateFromEstimate(current))
        while (
          !cancelled
          && current.id !== null
          && (current.state === 'queued' || current.state === 'running')
        ) {
          await wait(ESTIMATE_POLL_MS, controller.signal)
          if (cancelled) return
          const response = await getDownloadEstimateShow(current.id, { signal: controller.signal })
          if (cancelled) return
          current = response.data
          setState(stateFromEstimate(current))
        }
      } catch (error) {
        if (cancelled || controller.signal.aborted) return
        const reason = (error as { response?: { data?: { error?: { details?: { reason?: unknown } } } } })
          ?.response?.data?.error?.details?.reason
        setState({
          status: 'failed',
          estimate: null,
          error: typeof reason === 'string'
            ? choiceReasonText(reason)
            : 'The size estimate could not be measured. Try again.',
        })
      }
    }
    run().catch(() => undefined)

    return () => {
      cancelled = true
      controller.abort()
    }
  }, [attempt, device, enabled, selectionKey, videoPublicId])

  return state
}
