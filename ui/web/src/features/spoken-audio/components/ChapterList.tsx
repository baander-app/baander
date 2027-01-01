import { Play } from 'lucide-react'
import styled from 'styled-components'
import { formatVideoTime } from '@/features/catalog/utils/video-time'
import { Button } from '@/shared/components/ui/button'
import { useVirtualRows } from '@/shared/hooks/use-virtual-rows'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { chapterName } from '../lib/listening'
import type { Chapter as SpokenChapter } from '../types'

const ROW_HEIGHT = 48

const Scroller = styled.div`
  flex: 1;
  min-height: 0;
  position: relative;
  overflow-y: auto;
  padding: 0 var(--space-md) var(--space-md);
`

const Rows = styled.ol`
  position: relative;
  margin: 0;
  padding: 0;
  list-style: none;
`

const Row = styled.li`
  position: absolute;
  inset-inline: 0;
  top: 0;
  height: ${ROW_HEIGHT}px;
`

const Chapter = styled(Button).attrs({ type: 'button', variant: 'ghost' })`
  display: grid;
  grid-template-columns: 2.5rem minmax(0, 1fr) auto;
  align-items: center;
  gap: var(--space-md);
  width: 100%;
  height: 100%;
  padding: 0 var(--space-md) 0 0;
  text-align: start;
  cursor: pointer;

  &:hover {
    background-color: var(--color-hover);
  }

  &:active {
    background-color: var(--color-pressed);
  }

  &[aria-current='true'],
  &[aria-current='true']:hover {
    background-color: var(--color-selected);
  }

  &:focus-visible {
    outline-offset: -2px;
  }
`

const Quiet = styled.span`
  ${textRole('mono-sm')}
  color: var(--color-muted-foreground);

  ${Chapter}:hover &,
  ${Chapter}:active &,
  ${Chapter}[aria-current='true'] & {
    color: var(--color-state-muted-foreground);
  }
`

/** The number of the chapter, which gives way to the sign of what a press does. */
const Mark = styled(Quiet)`
  display: grid;
  justify-items: end;
  align-items: center;

  > * {
    grid-area: 1 / 1;
  }

  svg {
    visibility: hidden;
    color: var(--color-foreground);
  }

  ${Chapter}:hover & > span,
  ${Chapter}:focus-visible & > span {
    visibility: hidden;
  }

  ${Chapter}:hover & svg,
  ${Chapter}:focus-visible & svg {
    visibility: visible;
  }
`

const Name = styled(ContentText)`
  overflow: hidden;
  text-overflow: ellipsis;

  ${Chapter}[aria-current='true'] & {
    font-weight: 500;
  }
`

interface ChapterListProps {
  chapters: readonly SpokenChapter[]
  /** The chapter that the member stopped in, or null for an item that is not started. */
  current: number | null
  onPlay: (chapter: SpokenChapter) => void
}

/** The chapters of a book or an episode with the times that they begin at. A press plays from there. */
export function ChapterList({ chapters, current, onPlay }: ChapterListProps) {
  const { scroller, onKeyDown, height, rows, rowControl } = useVirtualRows({
    count: chapters.length,
    rowHeight: ROW_HEIGHT,
    initialRow: current ?? 0,
  })

  // Firefox would stop at the scroller too on the way to its row.
  return (
    <Scroller ref={scroller} tabIndex={-1} onKeyDown={onKeyDown}>
      <Rows aria-label="Chapters" style={{ height }}>
        {rows.map(({ index, start }) => (
          <Row
            key={index}
            style={{ transform: `translateY(${start}px)` }}
            aria-setsize={chapters.length}
            aria-posinset={index + 1}
          >
            <Chapter
              aria-current={index === current ? 'true' : undefined}
              onClick={() => onPlay(chapters[index])}
              {...rowControl(index)}
            >
              <Mark aria-hidden="true">
                <span>{index + 1}</span>
                <Play size={14} fill="currentColor" />
              </Mark>
              <Name text={chapterName(chapters[index], index)} textRole="body" />
              {/* Parts the two in the name of the button; the grid does not show it. */}
              {' '}
              <Quiet>{formatVideoTime(chapters[index].startMs / 1000)}</Quiet>
            </Chapter>
          </Row>
        ))}
      </Rows>
    </Scroller>
  )
}
