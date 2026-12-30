import { Button } from '@/shared/components/ui/button'
import styled from 'styled-components'
import {
  Music,
  Film,
  Tv,
  Podcast,
  BookHeadphones,
  Mic2,
  BookOpen,
} from 'lucide-react'
import { useMediaMode } from '../hooks/use-media-mode'
import { useOfferedMediaTypes } from '../hooks/use-offered-media-types'
import { MEDIA_TYPE_LABELS, type MediaType } from '../stores/media-mode-store'
import {
  Tooltip,
  TooltipContent,
  TooltipProvider,
  TooltipTrigger,
} from '@/shared/components/ui/tooltip'

const MEDIA_TYPE_ICONS: Record<MediaType, React.ComponentType<{ className?: string }>> = {
  music: Music,
  movies: Film,
  tv: Tv,
  podcasts: Podcast,
  audiobooks: BookHeadphones,
  concerts: Mic2,
  ebooks: BookOpen,
}

const SelectorWrapper = styled.div`
  padding: 0.5rem 0.75rem;
`

/** How many buttons fit beside each other in the sidebar. */
const ONE_ROW = 6

/** More buttons stand in two rows of about the same length. */
const SelectorBar = styled.div<{ $columns: number }>`
  display: grid;
  grid-template-columns: repeat(${({ $columns }) => $columns}, 1.75rem);
  align-items: center;
  justify-content: center;
  gap: 0.125rem;
  border-radius: var(--radius-lg);
  border: 1px solid color-mix(in srgb, var(--color-border) 60%, transparent);
  background-color: var(--color-secondary);
  padding: 0.25rem;
`

const MediaButton = styled(Button).attrs({ variant: 'ghost' })<{ $isActive: boolean }>`
  display: flex;
  height: 1.75rem;
  width: 1.75rem;
  align-items: center;
  justify-content: center;
  border-radius: var(--radius-md);
  border: none;
  background: none;
  cursor: pointer;
  transition: background-color 60ms ease-out, color 60ms ease-out;
  color: ${({ $isActive }) =>
    $isActive
      ? 'var(--color-foreground)'
      : 'var(--color-muted-foreground)'};

  ${({ $isActive }) =>
    $isActive
      ? `background-color: var(--color-highlight);`
      : `&:hover { background-color: color-mix(in srgb, var(--color-highlight) 50%, transparent); color: var(--color-foreground); }`}
`

const IconWrapper = styled.span`
  height: 1rem;
  width: 1rem;
  display: inline-flex;

  & > svg {
    width: 100%;
    height: 100%;
  }
`

export function SidebarSelector() {
  const { activeMedia, switchMedia } = useMediaMode()
  const offered = useOfferedMediaTypes()

  return (
    <SelectorWrapper role="tablist" aria-label="Media type">
      <TooltipProvider delayDuration={300}>
        <SelectorBar $columns={offered.length > ONE_ROW ? Math.ceil(offered.length / 2) : offered.length}>
          {offered.map((mt) => {
            const Icon = MEDIA_TYPE_ICONS[mt]
            const isActive = activeMedia === mt
            return (
              <Tooltip key={mt}>
                <TooltipTrigger asChild>
                  <MediaButton
                    type="button"
                    role="tab"
                    aria-label={MEDIA_TYPE_LABELS[mt]}
                    aria-selected={isActive}
                    data-testid={`media-tab-${mt}`}
                    $isActive={isActive}
                    onClick={() => switchMedia(mt)}
                  >
                    <IconWrapper><Icon /></IconWrapper>
                  </MediaButton>
                </TooltipTrigger>
                <TooltipContent side="bottom">
                  {MEDIA_TYPE_LABELS[mt]}
                </TooltipContent>
              </Tooltip>
            )
          })}
        </SelectorBar>
      </TooltipProvider>
    </SelectorWrapper>
  )
}
