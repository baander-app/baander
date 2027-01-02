import { useNavigate, useParams } from 'react-router-dom'
import { toast } from 'sonner'
import { ChevronLeft } from 'lucide-react'
import styled, { css } from 'styled-components'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import { Button } from '@/shared/components/ui/button'
import { useDocumentTitle } from '@/shared/hooks/use-document-title'
import { useLibrary } from '../hooks/use-library'
import { useLibraryStats } from '../hooks/use-library-stats'
import { useScanLibrary, useDeleteLibrary } from '../hooks/use-library-mutations'
import { LibraryStatsPanel } from '../components/LibraryStatsPanel'
import { IntroAnalysisPanel } from '@/features/admin/components/intro/IntroAnalysisPanel'
import { VideoLibrarySettingsPanel } from '../components/VideoLibrarySettingsPanel'
import { DeleteLibraryDialog, ScanLibraryDialog } from '../components/LibraryDialogs'
import { useState } from 'react'
import { formatRelativeTime } from '@/shared/utils/format-relative-time'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'

const PageWrapper = styled.div`
  display: flex;
  flex-direction: column;
  height: 100%;
`

const TopBar = styled.div`
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 1rem 1.5rem;
`

const LeftSection = styled.div`
  display: flex;
  align-items: center;
  gap: 0.75rem;
`

const BackButton = styled.button`
  border: none;
  background: none;
  border-radius: var(--radius-md);
  padding: 0.25rem;
  color: var(--color-muted-foreground);
  cursor: pointer;
  transition: background-color 0.15s, color 0.15s;

  &:hover {
    background-color: var(--color-highlight);
    color: var(--color-highlight-foreground);
  }
`

const TitleArea = styled.div`
  min-width: 0;
`

const LibraryPath = styled(ContentText)`
  color: var(--color-muted-foreground);
`

const RightSection = styled.div`
  display: flex;
  align-items: center;
  gap: 0.5rem;
`

const StatusBadge = styled.span<{ $status?: string }>`
  border-radius: 9999px;
  padding: 0.125rem 0.5rem;
  ${textRole('caption', { dense: true })}
  font-weight: 500;

  ${(p) => {
    switch (p.$status) {
      case 'scanning':
        return css`background-color: var(--color-secondary); color: var(--color-info);`
      case 'completed':
        return css`background-color: var(--color-secondary); color: var(--color-success);`
      case 'failed':
        return css`background-color: var(--color-secondary); color: var(--color-destructive);`
      default:
        return css`background-color: var(--color-muted); color: var(--color-muted-foreground);`
    }
  }}
`

const SpinIcon = styled.svg`
  margin-right: 0.25rem;
  display: inline;
  height: 0.75rem;
  width: 0.75rem;
  animation: spin 1s linear infinite;

  @keyframes spin {
    from { transform: rotate(0deg); }
    to { transform: rotate(360deg); }
  }
`

const ContentArea = styled.div`
  flex: 1;
  position: relative;
  overflow-y: auto;
  padding: 0 1.5rem 1.5rem;
`

const ContentInner = styled.div`
  max-width: 56rem;
  margin: 0 auto;
  display: flex;
  flex-direction: column;
  gap: 1.5rem;
`

const SectionTitle = styled.h2`
  margin-bottom: 0.75rem;
  ${textRole('label')}
  color: var(--color-muted-foreground);
`

const DetailGrid = styled.div`
  display: grid;
  grid-template-columns: repeat(2, 1fr);
  gap: 0.75rem;

  @media (min-width: 1024px) {
    grid-template-columns: repeat(3, 1fr);
  }
`

const DetailCard = styled.div`
  border-radius: var(--radius-md);
  border: 1px solid var(--color-border);
  background-color: var(--color-card);
  padding: 0.625rem 0.75rem;
`

const DetailLabel = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const DetailValue = styled.p`
  ${textRole('body-sm')}
`

const MonoText = styled.p`
  ${textRole('mono-sm')}
`

const CapitalizeText = styled(DetailValue)`
  text-transform: capitalize;
`

const ErrorWrapper = styled.div`
  padding: 1.5rem;

  h1 {
    ${textRole('title')}
  }

  p {
    margin-top: 0.5rem;
    ${textRole('body')}
    color: var(--color-muted-foreground);
  }
`

const SkeletonWrapper = styled.div`
  padding: 1.5rem;
  display: flex;
  flex-direction: column;
  gap: 1rem;
`

const SkeletonLine = styled.div<{ $w: string }>`
  height: ${(p) => p.$w === 'lg' ? '2rem' : '1rem'};
  width: ${(p) => p.$w === '1/3' ? '33.333%' : p.$w === '2/3' ? '66.666%' : '100%'};
  animation: pulse 2s cubic-bezier(0.4, 0, 0.6, 1) infinite;
  border-radius: var(--radius-sm);
  background-color: var(--color-muted);

  @keyframes pulse {
    0%, 100% { opacity: 1; }
    50% { opacity: 0.5; }
  }
`

const SkeletonStatsGrid = styled.div`
  display: grid;
  grid-template-columns: repeat(2, 1fr);
  gap: 0.75rem;

  @media (min-width: 640px) {
    grid-template-columns: repeat(3, 1fr);
  }

  @media (min-width: 1024px) {
    grid-template-columns: repeat(6, 1fr);
  }
`

const SkeletonStatCard = styled.div`
  height: 4rem;
  animation: pulse 2s cubic-bezier(0.4, 0, 0.6, 1) infinite;
  border-radius: var(--radius-md);
  border: 1px solid var(--color-border);
  background-color: var(--color-muted);
`

function Skeleton() {
  return (
    <SkeletonWrapper>
      <SkeletonLine $w="lg" />
      <SkeletonLine $w="2/3" />
      <SkeletonStatsGrid>
        {Array.from({ length: 6 }).map((_, i) => (
          <SkeletonStatCard key={i} />
        ))}
      </SkeletonStatsGrid>
    </SkeletonWrapper>
  )
}

export function LibraryDetailPage() {
  const { id } = useParams<{ id: string }>()
  const navigate = useNavigate()
  const { data: library, isPending, error } = useLibrary(id ?? '')
  useDocumentTitle(library && `${library.name}, Admin`)
  const { data: stats, isLoading: statsLoading } = useLibraryStats(id ?? '')
  const scanMutation = useScanLibrary()
  const deleteMutation = useDeleteLibrary()
  const [deleteTarget, setDeleteTarget] = useState<NonNullable<typeof library> | null>(null)
  const [scanDialogOpen, setScanDialogOpen] = useState(false)

  if (isPending) return <Skeleton />

  if (error || !library) {
    return (
      <ErrorWrapper>
        <h1>Library not found</h1>
        <p>The library you&apos;re looking for doesn&apos;t exist.</p>
        <Button variant="outline" style={{ marginTop: '1rem' }} onClick={() => navigate('/admin/library')}>
          Back to Libraries
        </Button>
      </ErrorWrapper>
    )
  }

  return (
    <PageWrapper>
      <TopBar>
        <LeftSection>
          <BackButton
            type="button"
            onClick={() => navigate('/admin/library')}
            aria-label="Back to libraries"
          >
            <ChevronLeft size={20} strokeWidth={1.5} />
          </BackButton>
          <TitleArea>
            <ContentText textRole="title" text={library.name} element="h1" />
            <LibraryPath textRole="mono-sm" text={library.path ?? ''} element="p" />
          </TitleArea>
          {library.scanStatus && (
            <StatusBadge $status={library.scanStatus}>
              {library.scanStatus === 'scanning' && (
                <SpinIcon viewBox="0 0 24 24" fill="none">
                  <circle cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="3" style={{ opacity: 0.25 }} />
                  <path d="M4 12a8 8 0 018-8" stroke="currentColor" strokeWidth="3" strokeLinecap="round" />
                </SpinIcon>
              )}
              {library.scanStatus}
            </StatusBadge>
          )}
        </LeftSection>
        <RightSection>
          <Button
            size="sm"
            onClick={() => setScanDialogOpen(true)}
            disabled={library.scanStatus === 'scanning'}
          >
            {library.scanStatus === 'scanning' ? 'Scanning...' : 'Scan Now'}
          </Button>
          <Button size="sm" variant="outline" onClick={() => setDeleteTarget(library)}>
            Delete
          </Button>
        </RightSection>
      </TopBar>

      <ContentArea>
        <ContentInner>
          {/* Stats */}
          <section>
            <SectionTitle>Statistics</SectionTitle>
            <LibraryStatsPanel stats={stats} isLoading={statsLoading} />
          </section>

          {/* Info Grid */}
          <section>
            <SectionTitle>Details</SectionTitle>
            <DetailGrid>
              <DetailCard>
                <DetailLabel>Slug</DetailLabel>
                <MonoText>/{library.slug}</MonoText>
              </DetailCard>
              <DetailCard>
                <DetailLabel>Type</DetailLabel>
                <CapitalizeText>{library.type.replace('_', ' ')}</CapitalizeText>
              </DetailCard>
              <DetailCard>
                <DetailLabel>Sort Order</DetailLabel>
                <DetailValue>{library.sortOrder}</DetailValue>
              </DetailCard>
              <DetailCard>
                <DetailLabel>Last Scan</DetailLabel>
                <DetailValue>{library.lastScan ? formatRelativeTime(library.lastScan) : 'Never'}</DetailValue>
              </DetailCard>
              <DetailCard>
                <DetailLabel>Created</DetailLabel>
                <DetailValue>{new Date(library.createdAt).toLocaleDateString()}</DetailValue>
              </DetailCard>
              <DetailCard>
                <DetailLabel>Updated</DetailLabel>
                <DetailValue>{new Date(library.updatedAt).toLocaleDateString()}</DetailValue>
              </DetailCard>
            </DetailGrid>
          </section>
          <VideoLibrarySettingsPanel libraryId={library.publicId} libraryType={library.type} />
          <IntroAnalysisPanel libraryId={library.publicId} libraryType={library.type} />
        </ContentInner>
      </ContentArea>

      <ScanLibraryDialog
        library={scanDialogOpen ? library : null}
        onClose={() => setScanDialogOpen(false)}
        onConfirm={(rescan) => {
          scanMutation.mutate(
            { id: library.publicId, rescan },
            {
              onSuccess: () => {
                setScanDialogOpen(false)
                toast.success(`Scan started${rescan ? ' (rescan)' : ''}`)
              },
              onError: () => toast.error('Failed to start scan'),
            },
          )
        }}
        isPending={scanMutation.isPending}
      />

      <DeleteLibraryDialog
        library={deleteTarget}
        onClose={() => setDeleteTarget(null)}
        onConfirm={() => {
          if (!deleteTarget) return
          deleteMutation.mutate(deleteTarget.publicId, {
            onSuccess: () => {
              setDeleteTarget(null)
              toast.success('Library deleted')
              navigate('/admin/libraries')
            },
            onError: (error) => toast.error('Failed to delete library', { description: parseApiError(error, 'Try again.').message }),
          })
        }}
        isPending={deleteMutation.isPending}
      />
    </PageWrapper>
  )
}
