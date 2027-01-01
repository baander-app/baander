import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { Spinner } from '@/shared/components/ui/spinner'
import { textRole } from '@/shared/theme'
import type { PreferenceVersion } from '../hooks/use-preference-sync'

const HistoryContainer = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
`

const HistoryHeader = styled.div`
  display: flex;
  align-items: center;
  gap: 0.5rem;
`

const HistoryLabel = styled.span`
  ${textRole('caption')}
  font-weight: 500;
  color: var(--color-muted-foreground);
`

const HistoryList = styled.div`
  max-height: 8rem;
  position: relative;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
`

const HistoryEntry = styled.div`
  display: flex;
  align-items: center;
  justify-content: space-between;
  border-radius: var(--radius-md);
  border: 1px solid var(--color-border);
  padding: 0.25rem 0.5rem;
  ${textRole('caption')}
`

interface PreferenceHistoryProps {
  fetchHistory: (signal?: AbortSignal) => Promise<PreferenceVersion[]>
  onRollback: (version: number) => Promise<boolean>
  currentVersion: number
  label: string
}

export function PreferenceHistory({
  fetchHistory,
  onRollback,
  currentVersion,
  label,
}: PreferenceHistoryProps) {
  const [opened, setOpened] = useState(false)
  const {
    data: history = [],
    isPending,
    refetch,
  } = useQuery({
    queryKey: ['preference-history', label],
    queryFn: ({ signal }) => fetchHistory(signal),
    enabled: opened,
  })
  const isLoading = opened && isPending

  if (history.length === 0) {
    return (
      <Button
        size="sm"
        variant="ghost"
        onClick={() => { if (!opened) setOpened(true); else refetch().catch(() => undefined) }}
        disabled={isLoading}
      >
        {isLoading && <Spinner size={14} />}
        History
      </Button>
    )
  }

  return (
    <HistoryContainer>
      <HistoryHeader>
        <HistoryLabel>History</HistoryLabel>
        <Button
          size="sm"
          variant="ghost"
          style={{ height: 'auto', minHeight: 24, padding: '0 0.5rem' }}
          onClick={() => refetch()}
          disabled={isLoading}
        >
          {isLoading ? <Spinner size={12} /> : 'Refresh'}
        </Button>
      </HistoryHeader>
      <HistoryList>
        {history.map((entry) => (
          <HistoryEntry key={entry.version}>
            <span>
              v{entry.version}
              {entry.version === currentVersion ? ' (current)' : ''}
              {' — '}
              {new Date(entry.createdAt).toLocaleDateString(undefined, {
                month: 'short',
                day: 'numeric',
                hour: '2-digit',
                minute: '2-digit',
              })}
            </span>
            {entry.version !== currentVersion && (
              <Button
                size="sm"
                variant="ghost"
                style={{ height: 'auto', minHeight: 20, padding: '0 0.375rem' }}
                onClick={() => onRollback(entry.version)}
              >
                Restore
              </Button>
            )}
          </HistoryEntry>
        ))}
      </HistoryList>
    </HistoryContainer>
  )
}
