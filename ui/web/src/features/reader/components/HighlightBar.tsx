import { useLayoutEffect, useRef, type Ref } from 'react'
import { Check, Copy, Pencil, Search, Trash2 } from 'lucide-react'
import { Toolbar } from 'radix-ui'
import styled from 'styled-components'
import { textRole } from '@/shared/theme'
import { BarHasWords } from '../lib/bar-has-words'
import type { Area, Size } from '../lib/geometry'
import { HIGHLIGHT_COLORS, highlightName, type HighlightColor } from '../lib/marks'
import { colorsOf } from './highlight-colors'
import { IconControl } from './IconControl'
import { placeBar } from './place-bar'

/** From this width of the pages on the buttons are words, in px. */
const WORDS_FROM = 480

const Bar = styled(Toolbar.Root)`
  position: absolute;
  top: 0;
  left: 0;
  display: grid;
  width: max-content;
  max-width: calc(100% - 1rem);
  gap: var(--space-xs);
  padding: var(--space-xs);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  background-color: var(--color-popover);
  color: var(--color-popover-foreground);
  box-shadow: 0 4px 24px rgb(0 0 0 / 0.4);
`

const Buttons = styled.div`
  display: flex;
  align-items: center;
`

/** The color as it is on the page: the fill on its paper, with the line below. */
const Swatch = styled.span`
  display: grid;
  width: 1.25rem;
  height: 1.25rem;
  flex: none;
  place-items: center;
  border-radius: 9999px;
  border: 2px solid var(--line);
  background-color: var(--fill);
  color: black;
`

const Words = styled.p`
  ${textRole('body-sm')}
  max-width: 22rem;
  max-height: 6rem;
  margin: 0;
  padding: var(--space-xs) var(--space-sm);
  position: relative;
  overflow-y: auto;
  overflow-wrap: anywhere;
  white-space: pre-line;
`

const Problem = styled(Words)`
  color: var(--color-destructive);
`

interface HighlightBarProps {
  ref: Ref<HTMLDivElement>
  /** Where the words stand that it belongs to, and how much room there is around them. */
  around: Area
  stage: Size
  /** The color of a highlight, or null for words that are only selected. */
  color: HighlightColor | null
  note: string | null
  noteLabel: string
  /** Why the words cannot be highlighted. They can still be copied. */
  problem: string | null
  onCopy: () => void
  onColor: (color: HighlightColor) => void
  onNote: () => void
  search: { label: string; run: () => void }
  /** Given for a highlight. */
  onRemove?: () => void
}

/** What can be done with the selected words, or with a highlight. It stands beside them. */
export function HighlightBar({
  ref,
  around,
  stage,
  color: chosen,
  note,
  noteLabel,
  problem,
  onCopy,
  onColor,
  onNote,
  search,
  onRemove,
}: HighlightBarProps) {
  const bar = useRef<HTMLDivElement>(null)

  useLayoutEffect(() => {
    if (!bar.current) return
    const { offsetWidth: width, offsetHeight: height } = bar.current
    const { x, y } = placeBar(around, { width, height }, stage)
    bar.current.style.transform = `translate(${x}px, ${y}px)`
  })

  return (
    <Bar ref={bar} aria-label={chosen ? highlightName(chosen) : 'Selected words'}>
      <Buttons ref={ref}>
        <BarHasWords value={stage.width >= WORDS_FROM}>
          <IconControl
            label="Copy"
            word="Copy"
            wrap={button => <Toolbar.Button asChild>{button}</Toolbar.Button>}
            onClick={onCopy}
          >
            <Copy />
          </IconControl>
          <IconControl
            label={search.label}
            word="Search"
            wrap={button => <Toolbar.Button asChild>{button}</Toolbar.Button>}
            onClick={search.run}
          >
            <Search />
          </IconControl>
          {HIGHLIGHT_COLORS.map(color => (
            <IconControl
              key={color}
              label={highlightName(color)}
              aria-pressed={color === chosen}
              disabled={problem !== null}
              wrap={button => <Toolbar.Button asChild>{button}</Toolbar.Button>}
              onClick={() => onColor(color)}
            >
              <Swatch style={colorsOf(color)}>{color === chosen && <Check />}</Swatch>
            </IconControl>
          ))}
          <IconControl
            data-note-button=""
            label={noteLabel}
            word="Note"
            disabled={problem !== null}
            wrap={button => <Toolbar.Button asChild>{button}</Toolbar.Button>}
            onClick={onNote}
          >
            <Pencil />
          </IconControl>
          {onRemove && (
            <IconControl
              label="Remove the highlight"
              word="Remove"
              wrap={button => <Toolbar.Button asChild>{button}</Toolbar.Button>}
              onClick={onRemove}
            >
              <Trash2 />
            </IconControl>
          )}
        </BarHasWords>
      </Buttons>
      {note && <Words>{note}</Words>}
      {problem && <Problem role="status">{problem}</Problem>}
    </Bar>
  )
}
