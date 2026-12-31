import styled from 'styled-components'
import { useImageBlob } from '@/shared/hooks/use-image-blob'
import { noTextSelection, textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { MEDIA_TYPE_ICONS } from '../media-type-icons'
import type { MediaType } from '../stores/media-mode-store'

export interface RecentItem {
  id: string
  title: string
  subtitle: string
  timestamp: string
  thumbnailUrl: string
  mediaType?: MediaType
  publicId?: string
}

const SectionWrapper = styled.div`
  & > * + * {
    margin-top: 0.125rem;
  }
  padding: 0 0.5rem;
`

const SectionHeader = styled.div`
  ${noTextSelection}
  padding: 0.75rem 1rem 0.25rem;
  ${textRole('label')}
  color: var(--color-muted-foreground);
`

const EmptyText = styled.p`
  padding: 0.375rem 0.5rem;
  ${textRole('body-sm')}
  color: var(--color-muted-foreground);
  font-style: italic;
`

const RecentRow = styled.div`
  ${noTextSelection}
  display: flex;
  align-items: center;
  gap: 0.5rem;
  border-radius: var(--radius-md);
  padding: 0.375rem 0.5rem;
  transition: background-color 60ms ease-out;

  &:hover {
    background-color: color-mix(in srgb, var(--color-highlight) 50%, transparent);
  }
`

const ThumbnailPlaceholder = styled.div`
  display: flex;
  width: 2rem;
  height: 2rem;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  border-radius: var(--radius-md);
  background-color: var(--color-secondary);
  color: color-mix(in srgb, var(--color-muted-foreground) 40%, transparent);
`

const ThumbnailLoading = styled.div`
  width: 2rem;
  height: 2rem;
  flex-shrink: 0;
  border-radius: var(--radius-md);
  background-color: var(--color-secondary);
  animation: pulse 2s cubic-bezier(0.4, 0, 0.6, 1) infinite;

  @keyframes pulse {
    0%, 100% { opacity: 1; }
    50% { opacity: 0.5; }
  }
`

const ThumbnailImg = styled.img`
  width: 2rem;
  height: 2rem;
  flex-shrink: 0;
  border-radius: var(--radius-md);
  object-fit: cover;
`

const ItemText = styled.div`
  min-width: 0;
  flex: 1;
`

const ItemTitle = styled(ContentText)`
  display: block;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--color-foreground);
`

const ItemSubtitle = styled(ContentText)`
  display: block;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--color-muted-foreground);
`

const ItemTime = styled.span`
  flex-shrink: 0;
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

interface SidebarRecentItemsProps {
  items: RecentItem[]
  isLoading?: boolean
}

function RecentItemThumbnail({ url, mediaType }: { url: string; mediaType: RecentItem['mediaType'] }) {
  const { src, isLoading } = useImageBlob(url || null)

  if (isLoading) {
    return <ThumbnailLoading />
  }

  if (!src) {
    const Icon = MEDIA_TYPE_ICONS[mediaType ?? 'music']

    return (
      <ThumbnailPlaceholder>
        <Icon size={14} strokeWidth={1.5} aria-hidden="true" />
      </ThumbnailPlaceholder>
    )
  }

  return (
    <ThumbnailImg
      src={src}
      alt=""
      width={32}
      height={32}
      loading="lazy"
    />
  )
}

export function SidebarRecentItems({ items, isLoading = false }: SidebarRecentItemsProps) {
  return (
    <div role="group" aria-labelledby="recent-header">
      <SectionHeader id="recent-header">Recent</SectionHeader>
      <SectionWrapper>
        {items.length === 0 ? (
          isLoading ? <EmptyText role="status">Loading recent items…</EmptyText> : <EmptyText>Nothing played yet</EmptyText>
        ) : (
          items.map((item) => (
            <RecentRow
              key={item.id}
              aria-label={`${item.title} by ${item.subtitle}, played ${item.timestamp}`}
            >
              <RecentItemThumbnail url={item.thumbnailUrl} mediaType={item.mediaType} />
              <ItemText>
                <ItemTitle textRole="body-sm" text={item.title} />
                <ItemSubtitle textRole="caption" text={item.subtitle} />
              </ItemText>
              <ItemTime>{item.timestamp}</ItemTime>
            </RecentRow>
          ))
        )}
      </SectionWrapper>
    </div>
  )
}
