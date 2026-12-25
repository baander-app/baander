import { useStarredStations, useStationsByIds, useUnstarStation } from '../hooks/use-radio-stations'
import styled from 'styled-components'
import { StationCard } from './StationCard'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { LoadFailure } from '@/shared/components/LoadFailure'
import { textRole } from '@/shared/theme'

const Container = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.125rem;
`

const SkeletonContainer = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
`

const EmptyMessage = styled.p`
  padding: 2rem 0;
  text-align: center;
  ${textRole('body-sm')}
  color: var(--color-muted-foreground);
`

export function StarredStations() {
  const starredQuery = useStarredStations()
  const starred = starredQuery.data ?? []
  const stationsQuery = useStationsByIds(starred.map((item) => item.stationId))
  const stations = starred.length > 0 ? stationsQuery.data ?? [] : []
  const loading = starredQuery.isPending || (
    starred.length > 0 && stationsQuery.isFetching && stationsQuery.isPlaceholderData
  )
  const unstar = useUnstarStation()

  if (loading) {
    return (
      <SkeletonContainer>
        {Array.from({ length: 4 }).map((_, i) => (
          <Skeleton key={i} style={{ height: '3.5rem', borderRadius: 'var(--radius-md)' }} />
        ))}
      </SkeletonContainer>
    )
  }

  if (starredQuery.isLoadingError || stationsQuery.isLoadingError) {
    return (
      <LoadFailure
        message="Failed to load your starred stations"
        onRetry={() => (starredQuery.isLoadingError ? starredQuery : stationsQuery).refetch()}
      />
    )
  }

  if (stations.length === 0) {
    return (
      <EmptyMessage>
        No starred stations yet. Star stations while browsing to see them here.
      </EmptyMessage>
    )
  }

  return (
    <Container>
      {stations.map((station) => (
        <StationCard
          key={station.publicId}
          station={station}
          isStarred={true}
          onStar={() => {}}
          onUnstar={(stationId) => unstar.mutate(stationId)}
        />
      ))}
    </Container>
  )
}
