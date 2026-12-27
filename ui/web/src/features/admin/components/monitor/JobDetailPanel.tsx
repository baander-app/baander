import { guardMutationCallbacks } from '@/shared/live/ownership'
import { focusVisibleRing, textRole } from '@/shared/theme'
import { useState } from 'react'
import styled, { keyframes } from 'styled-components'
import { toast } from 'sonner'
import { X } from 'lucide-react'
import { useJobDetail, useRetryJob, useCancelJob } from '../../hooks/use-job-monitor'
import { jobNameText } from './job-name'
import {
  Dialog,
  DialogContent,
} from '@/shared/components/ui/dialog'

const pulse = keyframes`
  0%, 100% { opacity: 1; }
  50% { opacity: 0.5; }
`

interface JobDetailPanelProps {
  jobId: string | null
  onClose: () => void
}

function formatTimestamp(iso: string | null): string {
  if (!iso) return '--'
  const date = new Date(iso)
  return date.toLocaleString()
}

function formatDuration(ms: number | null): string {
  if (ms === null) return '--'
  if (ms < 1) return '<1ms'
  if (ms < 1000) return `${Math.round(ms)}ms`
  const seconds = ms / 1000
  if (seconds < 60) return `${seconds.toFixed(1)}s`
  const minutes = Math.floor(seconds / 60)
  const remainingSeconds = (seconds % 60).toFixed(0)
  return `${minutes}m ${remainingSeconds}s`
}

// --- Styled Components ---

// Override the centered DialogContent to render as a right-side slide-in drawer,
// preserving the original JobDetailPanel layout.
const PanelContent = styled(DialogContent)`
  top: 0;
  left: auto;
  right: 0;
  transform: none;
  height: 100%;
  width: 100%;
  max-width: 32rem;
  border-radius: 0;
  border-left: 1px solid var(--color-border);
  background-color: var(--color-card);
  color: var(--color-card-foreground);
  padding: 0;
  gap: 0;
  overflow-y: auto;
  box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
`

const PanelBody = styled.div`
  padding: 1.5rem;
`

const Header = styled.div`
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
`

const TitleGroup = styled.div`
  min-width: 0;
  flex: 1;
`

const Title = styled.h2`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  ${textRole('title')}
  color: var(--color-card-foreground);
`

const BadgeWrapper = styled.div`
  margin-top: 0.25rem;
`

const colorMap: Record<string, { bg: string; text: string }> = {
  pending: { bg: 'color-mix(in srgb, var(--color-highlight) 20%, transparent)', text: 'var(--color-highlight-foreground)' },
  queued: { bg: 'var(--color-muted)', text: 'var(--color-accent-text)' },
  running: { bg: 'color-mix(in srgb, var(--color-secondary) 30%, transparent)', text: 'var(--color-secondary-foreground)' },
  finished: { bg: 'var(--color-muted)', text: 'var(--color-success)' },
  failed: { bg: 'var(--color-muted)', text: 'var(--color-destructive)' },
  cancelled: { bg: 'color-mix(in srgb, var(--color-muted-foreground) 20%, transparent)', text: 'var(--color-muted-foreground)' },
}

const Badge = styled.span<{ $bg: string; $text: string }>`
  display: inline-flex;
  align-items: center;
  border-radius: 50px;
  padding: 0.125rem 0.625rem;
  ${textRole('caption')}
  font-weight: 500;
  background-color: ${({ $bg }) => $bg};
  color: ${({ $text }) => $text};
`

function StatusBadge({ status }: { status: string }) {
  const colors = colorMap[status] ?? { bg: 'var(--color-muted)', text: 'var(--color-muted-foreground)' }
  return (
    <Badge $bg={colors.bg} $text={colors.text}>{status}</Badge>
  )
}

const CloseButton = styled.button`
  ${focusVisibleRing}
  border: 0;
  background-color: transparent;
  color: var(--color-foreground);
  margin-left: 1rem;
  display: flex;
  height: 2rem;
  width: 2rem;
  align-items: center;
  justify-content: center;
  border-radius: var(--radius-md);
  color: var(--color-muted-foreground);
  transition: background-color 0.15s, color 0.15s;

  &:hover {
    background-color: var(--color-muted);
    color: var(--color-foreground);
  }
`

const MetadataGrid = styled.div`
  margin-top: 1.5rem;
  display: grid;
  grid-template-columns: repeat(2, 1fr);
  column-gap: 1rem;
  row-gap: 1rem;
`

const MetadataItem = styled.div`
  ${({ style }) => style?.gridColumn ? `grid-column: ${style.gridColumn};` : ''}
`

const MetadataLabel = styled.p`
  ${textRole('label')}
  color: var(--color-muted-foreground);
`

const MetadataValue = styled.div`
  margin-top: 0.25rem;
`

const CodeBlock = styled.code`
  display: block;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  border-radius: 0.25rem;
  background-color: var(--color-muted);
  padding: 0.25rem 0.5rem;
  ${textRole('mono-sm')}
  color: var(--color-muted-foreground);
`

const TextValue = styled.span`
  ${textRole('body-sm')}
  color: var(--color-foreground);
`

const ExceptionBox = styled.div`
  margin-top: 1.5rem;
  border-radius: 0.375rem;
  border: 1px solid var(--color-destructive);
  background-color: var(--color-muted);
  padding: 0.75rem;
`

const ExceptionTitle = styled.p`
  ${textRole('body')}
  font-weight: 500;
  color: var(--color-destructive);
`

const ExceptionMessage = styled.p`
  margin-top: 0.25rem;
  ${textRole('mono-sm')}
  color: var(--color-muted-foreground);
`

const RetryButton = styled.button`
  ${focusVisibleRing}
  border: 0;
  background-color: transparent;
  color: var(--color-foreground);
  margin-top: 1.5rem;
  width: 100%;
  border-radius: var(--radius-md);
  background-color: var(--color-secondary);
  padding: 0.5rem 1rem;
  ${textRole('body')}
  font-weight: 500;
  color: var(--color-secondary-foreground);
  transition: background-color 0.15s;

  &:hover { background-color: color-mix(in srgb, var(--color-secondary) 85%, var(--color-foreground)); }
  &:disabled { opacity: 0.5; }
`

const CancelJobButton = styled.button`
  ${focusVisibleRing}
  border: 0;
  background-color: transparent;
  color: var(--color-foreground);
  margin-top: 1.5rem;
  width: 100%;
  border-radius: var(--radius-md);
  background-color: var(--color-destructive);
  padding: 0.5rem 1rem;
  ${textRole('body')}
  font-weight: 600;
  color: var(--color-destructive-foreground);
  transition: opacity 0.15s;

  &:hover { opacity: 0.9; }
  &:disabled { opacity: 0.5; }
`

const ConfirmText = styled.p`
  ${textRole('body')}
  color: var(--color-card-foreground);
`

const ConfirmActions = styled.div`
  margin-top: 1rem;
  display: flex;
  justify-content: flex-end;
  gap: 0.5rem;
`

const CancelBtn = styled.button`
  ${focusVisibleRing}
  border: 0;
  background-color: transparent;
  color: var(--color-foreground);
  border-radius: var(--radius-md);
  border: 1px solid var(--color-border);
  padding: 0.375rem 0.75rem;
  ${textRole('body')}
  font-weight: 500;
  color: var(--color-foreground);
  transition: background-color 0.15s;

  &:hover { background-color: var(--color-muted); }
`

const DestructiveBtn = styled.button`
  ${focusVisibleRing}
  border: 0;
  background-color: transparent;
  color: var(--color-foreground);
  border-radius: var(--radius-md);
  background-color: var(--color-destructive);
  padding: 0.375rem 0.75rem;
  ${textRole('body')}
  font-weight: 600;
  color: var(--color-destructive-foreground);
  transition: opacity 0.15s;

  &:hover { opacity: 0.9; }
  &:disabled { opacity: 0.5; }
`

const SkeletonContainer = styled.div`
  animation: ${pulse} 2s cubic-bezier(0.4, 0, 0.6, 1) infinite;
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
`

const SkeletonLine = styled.div`
  border-radius: 0.25rem;
  background-color: var(--color-muted);
`

const ErrorBox = styled.div`
  border-radius: 0.375rem;
  border: 1px solid var(--color-destructive);
  background-color: var(--color-muted);
  padding: 1rem;
`

const ErrorTitle = styled.p`
  ${textRole('body')}
  font-weight: 500;
  color: var(--color-destructive);
`

const ErrorDetail = styled.p`
  margin-top: 0.25rem;
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const ErrorCloseBtn = styled.button`
  ${focusVisibleRing}
  border: 0;
  background-color: transparent;
  color: var(--color-foreground);
  margin-top: 0.75rem;
  border-radius: var(--radius-md);
  background-color: var(--color-secondary);
  padding: 0.375rem 0.75rem;
  ${textRole('body')}
  font-weight: 500;
  color: var(--color-secondary-foreground);
`

const NotFoundText = styled.p`
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

function SkeletonRow() {
  return (
    <SkeletonContainer>
      <SkeletonLine style={{ height: '1rem', width: '33%' }} />
      <SkeletonLine style={{ height: '2rem', width: '100%' }} />
      <SkeletonLine style={{ height: '1rem', width: '66%' }} />
      <SkeletonLine style={{ height: '1rem', width: '50%' }} />
    </SkeletonContainer>
  )
}

export function JobDetailPanel({ jobId, onClose }: JobDetailPanelProps) {
  const { data: job, isPending, isError, error } = useJobDetail(jobId)
  const retryMutation = useRetryJob()
  const cancelMutation = useCancelJob()
  const [confirmAction, setConfirmAction] = useState<'retry' | 'cancel' | null>(null)

  function handleRetry() {
    if (!jobId) return
    retryMutation.mutate(jobId, guardMutationCallbacks({
      onSuccess: (result) => {
        toast.success(`Job retried. New job ID: ${result.newJobId}`)
        setConfirmAction(null)
        onClose()
      },
      onError: () => {
        toast.error('Failed to retry job.')
        setConfirmAction(null)
      },
    }))
  }

  function handleCancel() {
    if (!jobId) return
    cancelMutation.mutate(jobId, guardMutationCallbacks({
      onSuccess: () => {
        toast.success('Job cancelled.')
        setConfirmAction(null)
        onClose()
      },
      onError: () => {
        toast.error('Failed to cancel job.')
        setConfirmAction(null)
      },
    }))
  }

  function handleConfirm() {
    if (confirmAction === 'retry') {
      handleRetry()
    } else if (confirmAction === 'cancel') {
      handleCancel()
    }
  }

  return (
    <>
      <Dialog open={!!jobId} onOpenChange={(o) => !o && onClose()}>
        <PanelContent
          showCloseButton={false}
          role="dialog"
          aria-label="Job details"
        >
          {isPending && (
            <PanelBody>
              <SkeletonRow />
            </PanelBody>
          )}

          {isError && (
            <PanelBody>
              <ErrorBox>
                <ErrorTitle>Failed to load job details</ErrorTitle>
                <ErrorDetail>{error instanceof Error ? error.message : 'An unknown error occurred.'}</ErrorDetail>
                <ErrorCloseBtn onClick={onClose}>Close</ErrorCloseBtn>
              </ErrorBox>
            </PanelBody>
          )}

          {!isPending && !isError && !job && (
            <PanelBody>
              <NotFoundText>Job not found.</NotFoundText>
              <ErrorCloseBtn onClick={onClose}>Close</ErrorCloseBtn>
            </PanelBody>
          )}

          {job && (
            <PanelBody>
              <Header>
                <TitleGroup>
                  <Title>{job.name ? jobNameText(job.name) : 'Unnamed Job'}</Title>
                  <BadgeWrapper><StatusBadge status={job.status} /></BadgeWrapper>
                </TitleGroup>
                <CloseButton onClick={onClose} aria-label="Close panel">
                  <X style={{ height: '1.25rem', width: '1.25rem' }} />
                </CloseButton>
              </Header>

              <MetadataGrid>
                <MetadataItem>
                  <MetadataLabel>Status</MetadataLabel>
                  <MetadataValue><StatusBadge status={job.status} /></MetadataValue>
                </MetadataItem>

                <MetadataItem>
                  <MetadataLabel>Queue</MetadataLabel>
                  <MetadataValue><TextValue>{job.queue ?? '--'}</TextValue></MetadataValue>
                </MetadataItem>

                <MetadataItem style={{ gridColumn: 'span 2' }}>
                  <MetadataLabel>Job ID</MetadataLabel>
                  <MetadataValue><CodeBlock>{job.jobId}</CodeBlock></MetadataValue>
                </MetadataItem>

                {job.name && (
                  <MetadataItem style={{ gridColumn: 'span 2' }}>
                    <MetadataLabel>Class</MetadataLabel>
                    <MetadataValue><CodeBlock>{job.name}</CodeBlock></MetadataValue>
                  </MetadataItem>
                )}

                <MetadataItem>
                  <MetadataLabel>Attempt</MetadataLabel>
                  <MetadataValue><TextValue>{job.attempt}</TextValue></MetadataValue>
                </MetadataItem>


                <MetadataItem>
                  <MetadataLabel>Created At</MetadataLabel>
                  <MetadataValue><TextValue>{formatTimestamp(job.createdAt)}</TextValue></MetadataValue>
                </MetadataItem>

                <MetadataItem>
                  <MetadataLabel>Started At</MetadataLabel>
                  <MetadataValue><TextValue>{formatTimestamp(job.startedAt)}</TextValue></MetadataValue>
                </MetadataItem>

                <MetadataItem>
                  <MetadataLabel>Finished At</MetadataLabel>
                  <MetadataValue><TextValue>{formatTimestamp(job.finishedAt)}</TextValue></MetadataValue>
                </MetadataItem>

                <MetadataItem>
                  <MetadataLabel>Duration</MetadataLabel>
                  <MetadataValue><TextValue>{formatDuration(job.duration)}</TextValue></MetadataValue>
                </MetadataItem>
              </MetadataGrid>

              {job.exceptionClass && (
                <ExceptionBox>
                  <ExceptionTitle>Exception</ExceptionTitle>
                  <ExceptionMessage>{job.exceptionClass}</ExceptionMessage>
                </ExceptionBox>
              )}


              {(job.status === 'failed' && !job.retried) && (
                <RetryButton
                  onClick={() => setConfirmAction('retry')}
                  disabled={retryMutation.isPending}
                >
                  {retryMutation.isPending ? 'Retrying...' : 'Retry Job'}
                </RetryButton>
              )}

              {job.cancellable && (
                <CancelJobButton
                  onClick={() => setConfirmAction('cancel')}
                  disabled={cancelMutation.isPending}
                >
                  {cancelMutation.isPending ? 'Cancelling...' : 'Cancel Job'}
                </CancelJobButton>
              )}
            </PanelBody>
          )}
        </PanelContent>
      </Dialog>

      <Dialog open={!!confirmAction} onOpenChange={(o) => !o && setConfirmAction(null)}>
        <DialogContent>
          <ConfirmText>
            {confirmAction === 'retry' && 'Re-dispatch this job? A new job will be created.'}
            {confirmAction === 'cancel' && 'Cancel this job? This cannot be undone.'}
          </ConfirmText>
          <ConfirmActions>
            <CancelBtn onClick={() => setConfirmAction(null)}>Cancel</CancelBtn>
            <DestructiveBtn
              onClick={handleConfirm}
              disabled={retryMutation.isPending || cancelMutation.isPending}
            >
              {confirmAction === 'retry' ? 'Retry' : 'Cancel Job'}
            </DestructiveBtn>
          </ConfirmActions>
        </DialogContent>
      </Dialog>
    </>
  )
}
