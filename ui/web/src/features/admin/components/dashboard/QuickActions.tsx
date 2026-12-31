import { useEffect, useRef, useState } from 'react'
import { assertCurrentOwnership, captureOwnership, isCurrentOwnership, subscribeOwnership } from '@/shared/live/ownership'
import { useAdminMutationTools } from '../../hooks/use-admin-mutation'
import styled from 'styled-components'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { CheckCircle2, XCircle } from 'lucide-react'
import { Spinner } from '@/shared/components/ui/spinner'
import { interactiveTransition, focusVisibleRing, textRole } from '@/shared/theme'
import { useBulkFetchLyrics } from '../../hooks/use-lyrics-admin'
import { useFlushFailedQueue } from '../../hooks/use-job-monitor'

type ActionState = 'idle' | 'loading' | 'success' | 'error'

interface ActionButtonConfig {
  label: string
  action: (signal: AbortSignal) => Promise<unknown>
}

function useActionButton(config: ActionButtonConfig) {
  const [state, setState] = useState<ActionState>('idle')
  const active = useRef<AbortController | null>(null)
  const timer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined)
  useEffect(() => () => {
    active.current?.abort()
    clearTimeout(timer.current)
  }, [])

  const mutation = useMutation({
    mutationFn: async () => {
      const controller = new AbortController()
      active.current = controller
      const owner = captureOwnership()
      const unsubscribe = subscribeOwnership(() => {
        if (!isCurrentOwnership(owner)) controller.abort()
      })
      try {
        const result = await config.action(controller.signal)
        assertCurrentOwnership(owner)
        return result
      } finally {
        unsubscribe()
        if (active.current === controller) active.current = null
      }
    },
    onMutate: () => setState('loading'),
    onSuccess: () => {
      setState('success')
      timer.current = setTimeout(() => setState('idle'), 2000)
    },
    onError: () => {
      setState('error')
      timer.current = setTimeout(() => setState('idle'), 3000)
    },
  })

  return { state, run: () => mutation.mutate() }
}

const ActionButtonWrapper = styled.button`
  ${focusVisibleRing}
  border: 0;
  background-color: transparent;
  color: var(--color-foreground);
  display: flex;
  align-items: center;
  gap: 0.5rem;
  border-radius: var(--radius-md);
  padding: 0.375rem 0.75rem;
  ${textRole('body-sm')}
  color: var(--color-muted-foreground);
  ${interactiveTransition(['color', 'background-color'])}

  &:hover {
    background-color: color-mix(in srgb, var(--color-highlight) 20%, transparent);
    color: var(--color-foreground);
  }

  &:disabled { opacity: 0.5; }
`

const SuccessIcon = styled(CheckCircle2)`
  color: var(--color-success);
`

const ErrorIcon = styled(XCircle)`
  color: var(--color-destructive);
`

/** The first word stands at the edge of what is below it, and its button reaches past that. */
const Wrapper = styled.div`
  margin-inline-start: -0.75rem;
  display: flex;
  align-items: center;
  gap: 0.5rem;
  flex-wrap: wrap;
`

function ActionButton({ config }: { config: ActionButtonConfig }) {
  const { state, run } = useActionButton(config)

  return (
    <ActionButtonWrapper onClick={run} disabled={state === 'loading'}>
      {config.label}
      {state === 'loading' && <Spinner size={14} />}
      {state === 'success' && <SuccessIcon size={14} role="img" aria-label="Done" />}
      {state === 'error' && <ErrorIcon size={14} role="img" aria-label="Failed" />}
    </ActionButtonWrapper>
  )
}

export function QuickActions() {
  const queryClient = useQueryClient()
  const { invalidate } = useAdminMutationTools(['admin-runtime', 'admin-jobs', 'admin-alerts'])
  const bulkFetchLyrics = useBulkFetchLyrics()
  const flushFailedQueue = useFlushFailedQueue()

  const actions: ActionButtonConfig[] = [
    {
      label: 'Run Health Check',
      action: async (signal) => {
        const owner = captureOwnership()
        const result = await AXIOS_INSTANCE.get('/api/debug/health', { signal })
        assertCurrentOwnership(owner)
        invalidate(['server-stats'])
        return result
      },
    },
    {
      label: 'Flush Failed Jobs',
      // Use the shared hook so transport-status invalidation stays consistent with
      // the rest of the admin UI; add status-overview refresh on top.
      action: async () => {
        const owner = captureOwnership()
        const result = await flushFailedQueue.mutateAsync()
        assertCurrentOwnership(owner)
        invalidate(['status-overview'])
        return result
      },
    },
    {
      label: 'Bulk Fetch Lyrics',
      // Use the shared hook so lyrics coverage/sync-status queries are invalidated.
      action: () => bulkFetchLyrics.mutateAsync(),
    },
    {
      label: 'Refresh Stats',
      action: async () => {
        queryClient.invalidateQueries({ queryKey: ['server-stats'] })
        queryClient.invalidateQueries({ queryKey: ['status-overview'] })
        queryClient.invalidateQueries({ queryKey: ['admin-alerts'] })
      },
    },
  ]

  return (
    <Wrapper>
      {actions.map((action) => (
        <ActionButton key={action.label} config={action} />
      ))}
    </Wrapper>
  )
}
