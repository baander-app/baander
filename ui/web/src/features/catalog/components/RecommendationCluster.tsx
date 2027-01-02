import styled, { css } from 'styled-components'
import { useNavigate } from 'react-router-dom'
import { Music, UserRound } from 'lucide-react'
import { useSelectionStore } from '../stores/selection-store'
import { HorizontalScrollRow } from '@/shared/components/horizontal-scroll-row'
import { useImageBlob } from '@/shared/hooks/use-image-blob'
import type { Recommendation, RecommendationCluster } from '../types/recommendation'
import { focusVisibleRing, noTextSelection, textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'

const RecCard = styled.div<{ $isSelected: boolean }>`
  ${noTextSelection}
  flex-shrink: 0;
  width: 120px;
  cursor: pointer;
  border-radius: var(--radius-md);
  ${focusVisibleRing}

  ${({ $isSelected }) =>
    $isSelected &&
    css`
      outline: 2px solid var(--color-ring);
      outline-offset: -2px;
    `}
`

const RecCover = styled.div`
  aspect-ratio: 1;
  width: 120px;
  overflow: hidden;
  border-radius: var(--radius-md);
  background-color: var(--color-secondary);
`

const LoadingPlaceholder = styled.div`
  display: flex;
  height: 100%;
  width: 100%;
  align-items: center;
  justify-content: center;
  background-color: color-mix(in srgb, var(--color-muted) 50%, transparent);
`

const LoadingSpinner = styled.div`
  height: 2rem;
  width: 2rem;
  animation: pulse 2s cubic-bezier(0.4, 0, 0.6, 1) infinite;
  border-radius: 50%;
  background-color: var(--color-muted);
`

const CoverImage = styled.img`
  height: 100%;
  width: 100%;
  object-fit: cover;
`

const CoverPlaceholder = styled.div`
  display: flex;
  height: 100%;
  width: 100%;
  align-items: center;
  justify-content: center;
  color: color-mix(in srgb, var(--color-muted-foreground) 30%, transparent);
`

const RecTitle = styled(ContentText)`
  margin-top: 0.5rem;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-weight: 500;
`

const RecSubtitle = styled(ContentText)`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--color-muted-foreground);
`

const SectionTitle = styled.h3`
  margin-bottom: 0.75rem;
  ${textRole('title')}
  color: var(--color-foreground);
`

const RecStrip = styled(HorizontalScrollRow)`
  gap: 1rem;
`

interface RecommendationClusterProps {
  cluster: RecommendationCluster
}

function targetPath(rec: Recommendation): string {
  switch (rec.target_type) {
    case 'album':
      return `/albums/${rec.target_id}`
    case 'artist':
      return `/artists/${rec.target_id}`
    default:
      return '#'
  }
}

function RecommendationCard({ rec }: { rec: Recommendation }) {
  const navigate = useNavigate()
  const select = useSelectionStore((s) => s.select)
  const selectedId = useSelectionStore((s) => s.selectedId)

  const isSelected = selectedId === rec.target_id
  const { src, isLoading } = useImageBlob(rec.coverImageUrl ?? null)

  const displayName = rec.targetTitle ?? rec.target_id
  const subtitleName =
    rec.target_type === 'album'
      ? rec.targetArtistName ?? rec.target_type
      : null

  return (
    <RecCard
      role="button"
      tabIndex={0}
      $isSelected={isSelected}
      onClick={() => select(rec.target_id, rec.target_type === 'album' ? 'album' : 'artist')}
      onKeyDown={(e) => {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault()
          navigate(targetPath(rec))
        }
      }}
    >
      <RecCover>
        {isLoading ? (
          <LoadingPlaceholder>
            <LoadingSpinner />
          </LoadingPlaceholder>
        ) : src ? (
          <CoverImage src={src} alt={displayName} loading="lazy" />
        ) : (
          <CoverPlaceholder>
            {rec.target_type === 'artist'
              ? <UserRound size={24} strokeWidth={1.5} aria-hidden="true" />
              : <Music size={24} strokeWidth={1.5} aria-hidden="true" />}
          </CoverPlaceholder>
        )}
      </RecCover>
      <RecTitle textRole="body-sm" text={displayName} title={displayName} element="p" />
      {subtitleName && (
        <RecSubtitle textRole="caption" text={subtitleName} title={subtitleName} element="p" />
      )}
    </RecCard>
  )
}

export function RecommendationClusterRow({ cluster }: RecommendationClusterProps) {
  const headerPrefix =
    cluster.sourceType === 'album'
      ? 'Because you listened to '
      : cluster.sourceType === 'artist'
        ? 'Similar to '
        : ''

  return (
    <section aria-label={`${headerPrefix}${cluster.sourceName}`}>
      <SectionTitle>
        {headerPrefix}
        <ContentText textRole="title" text={cluster.sourceName} />
      </SectionTitle>
      <RecStrip>
        {cluster.items.map((rec) => (
          <RecommendationCard key={rec.public_id} rec={rec} />
        ))}
      </RecStrip>
    </section>
  )
}
