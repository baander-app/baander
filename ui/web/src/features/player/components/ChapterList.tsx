import { useRef, useState, type KeyboardEvent } from 'react'
import { useVirtualizer } from '@tanstack/react-virtual'
import styled from 'styled-components'
import { formatVideoTime } from '@/features/catalog/utils/video-time'
import { chapterAt } from '@/features/session/services/spoken-item'
import type { SpokenItemResource } from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'

const ROW_HEIGHT = 44

const Scroller = styled.div`
  max-height: min(24rem, 50dvh);
  overflow-y: auto;
  /* The focus ring of a row reaches past it. */
  margin: 0 -4px;
  padding: 4px;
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

const Chapter = styled(Button)`
  width: 100%;
  height: 100%;
  justify-content: space-between;
  gap: var(--space-md);
  font-weight: 400;

  &[aria-current='true'],
  &[aria-current='true']:hover {
    background-color: var(--color-selected);
    font-weight: 500;
  }
`

const Name = styled.span`
  overflow: hidden;
  text-overflow: ellipsis;
`

const Start = styled.span`
  flex-shrink: 0;
  ${textRole('mono-sm')}
  color: var(--color-muted-foreground);

  [aria-current='true'] > & {
    color: var(--color-state-muted-foreground);
  }
`

interface ChapterListProps {
  item: SpokenItemResource
  time: number
  onChoose: (index: number) => void
}

/** The chapters with the times that they begin at. The arrow keys go through them. */
export function ChapterList({ item, time: now, onChoose }: ChapterListProps) {
  const { t } = useTranslation()
  const { chapters } = item
  const current = chapterAt(item, now).index
  const scroller = useRef<HTMLDivElement>(null)
  const [focused, setFocused] = useState(current)
  const rows = useVirtualizer({
    count: chapters.length,
    getScrollElement: () => scroller.current,
    estimateSize: () => ROW_HEIGHT,
    initialOffset: Math.max(0, (current - 3) * ROW_HEIGHT),
    overscan: 4,
  })

  const move = (event: KeyboardEvent) => {
    const steps: Partial<Record<string, number>> = {
      ArrowDown: focused + 1,
      ArrowUp: focused - 1,
      Home: 0,
      End: chapters.length - 1,
    }
    const next = steps[event.key]
    if (next === undefined || next < 0 || next >= chapters.length) return
    event.preventDefault()
    setFocused(next)
    rows.scrollToIndex(next)
    requestAnimationFrame(() => {
      scroller.current?.querySelector<HTMLElement>(`[data-chapter='${next}']`)?.focus()
    })
  }

  return (
    <Scroller ref={scroller} onKeyDown={move}>
      <Rows style={{ height: rows.getTotalSize() }}>
        {rows.getVirtualItems().map(({ index, start }) => {
          const { title, start: beginning } = chapters[index]
          const name = title ?? t('player.spoken.chapter', { number: index + 1 })
          const time = formatVideoTime(beginning)

          return (
            <Row
              key={index}
              style={{ transform: `translateY(${start}px)` }}
              aria-setsize={chapters.length}
              aria-posinset={index + 1}
            >
              <Chapter
                variant="ghost"
                data-chapter={index}
                aria-label={`${name}, ${time}`}
                aria-current={index === current ? 'true' : undefined}
                tabIndex={index === focused ? 0 : -1}
                onClick={() => onChoose(index)}
              >
                <Name>{name}</Name>
                <Start>{time}</Start>
              </Chapter>
            </Row>
          )
        })}
      </Rows>
    </Scroller>
  )
}
