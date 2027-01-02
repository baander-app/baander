import styled from 'styled-components'
import { colorsOf } from '@/features/reader/components/highlight-colors'
import type { Highlight } from '../../api/types'
import type { Box, Find } from './word-selection'

/** Over the paper, which does not color it, and out of the way of a hand. The reader says which colors fit in `data-paper`. */
const Layer = styled.div`
  position: absolute;
  inset: 0;
  overflow: hidden;
  pointer-events: none;
`

/** Boxes of lines can overlap, so their fills are faded together. */
const Fills = styled.div`
  position: absolute;
  inset: 0;
`

/** Ink is multiplied with light paper, which keeps the words below it as dark as they are. Light words need the plain fill. */
const Ink = styled(Fills)`
  mix-blend-mode: multiply;
  [data-paper='inverted'] & { mix-blend-mode: normal; }
`

const At = styled.span`
  position: absolute;
`

const Fill = styled(At)`
  border-radius: 2px;
  background-color: var(--fill);
`

/** Shows on dark pages and on photos too, where the fill hardly does. */
const Line = styled(At)`
  border-bottom: 2px solid var(--line);

  [data-chosen] > & { outline: 2px solid var(--line); }
`

/** The edge lies on the letters around the word, so it is thin and lets them through. */
const edge = (width: number) => `0 0 0 ${width}px color-mix(in srgb, var(--mark-edge) 60%, transparent)`

const outlined = `
  outline: 2px solid var(--line);
  border-radius: 2px;
  box-shadow: ${edge(3)};
`

const Outline = styled(At)`
  ${outlined}
`

/** Differs from the other finds by more than its color. */
const ChosenOutline = styled(Outline)`
  outline-width: 3px;
  box-shadow: ${edge(4)};
`

const CHOSEN_FIND_OPACITY = 0.28

function place([left, top, right, bottom]: Box) {
  return {
    left: `${left / 100}%`,
    top: `${top / 100}%`,
    width: `${(right - left) / 100}%`,
    height: `${(bottom - top) / 100}%`,
  }
}

const colored = (values: Record<`--${string}`, string>) => values as React.CSSProperties

interface WordMarksProps {
  highlights: readonly Highlight[]
  /** The highlight whose bar is open. */
  chosen: string | null
  finds: readonly Find[]
  /** Whether somebody has stepped to the finds of this page. */
  isChosenFind: boolean
  /** The lines of the selected words. */
  selected: readonly Box[]
  /** The word under the cursor of the keyboard. */
  cursor: Box | null
}

/** What lies on the words of a page. Screen readers get it from the lists and from what the reader announces. */
export function WordMarks({ highlights, chosen, finds, isChosenFind, selected, cursor }: WordMarksProps) {
  const FindOutline = isChosenFind ? ChosenOutline : Outline

  return (
    <Layer aria-hidden="true">
      {highlights.map(({ publicId, color, lines }) => (
        <div
          key={publicId}
          data-highlight={color}
          data-chosen={publicId === chosen || undefined}
          style={colorsOf(color)}
        >
          <Ink style={{ opacity: 'var(--mark-fill-opacity)' }}>
            {lines.map((line, index) => <Fill key={index} style={place(line)} />)}
          </Ink>
          {lines.map((line, index) => <Line key={index} style={place(line)} />)}
        </div>
      ))}
      {selected.length > 0 && (
        <div data-selected-words="" style={colored({ '--fill': 'var(--mark-selection)' })}>
          <Fills style={{ opacity: 'var(--mark-selection-opacity)' }}>
            {selected.map((line, index) => <Fill key={index} style={place(line)} />)}
          </Fills>
        </div>
      )}
      {isChosenFind && (
        <Ink style={{ opacity: CHOSEN_FIND_OPACITY, ...colored({ '--fill': 'var(--mark-find)' }) }}>
          {finds.flatMap(({ match, boxes }) => boxes.map((box, index) => <Fill key={`${match}-${index}`} style={place(box)} />))}
        </Ink>
      )}
      {finds.map(({ match, boxes }) => boxes.map((box, index) => (
        <FindOutline
          key={`${match}-${index}`}
          data-find={match}
          data-chosen-find={isChosenFind || undefined}
          style={{ ...colored({ '--line': 'var(--mark-find)' }), ...place(box) }}
        />
      )))}
      {cursor && (
        <Outline data-word-cursor="" style={{ ...colored({ '--line': 'var(--mark-cursor)' }), ...place(cursor) }} />
      )}
    </Layer>
  )
}
