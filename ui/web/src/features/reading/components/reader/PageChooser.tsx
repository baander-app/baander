import { useRef, useState, type CSSProperties } from 'react'
import styled from 'styled-components'
import { Input } from '@/shared/components/ui/input'
import { Slider } from '@/shared/components/ui/slider'
import { textRole } from '@/shared/theme'
import { spreadName } from './page-spreads'

const Form = styled.form`
  flex: none;
`

/** All of it leads into the field, which is lower than a finger needs in a low window. */
const Field = styled.label`
  display: flex;
  align-items: center;
  gap: var(--space-sm);
  ${textRole('body-sm')}
  font-variant-numeric: tabular-nums;

  @media (pointer: coarse) { min-height: 2.75rem; }
`

const PageInput = styled(Input)`
  ${textRole('body-sm')}
  font-variant-numeric: inherit;
  /* It has room for the last pages, so that the slider beside it keeps its length. */
  width: calc(var(--digits) * 1ch + 1.5rem);
  min-width: 3.5rem;
  border-color: var(--color-input-boundary);
  text-align: right;

  @media (pointer: coarse) and (min-height: 480px) { height: 2.75rem; }
`

const Track = styled.div`
  display: flex;
  flex: 1;
  min-width: 0;
  min-height: 2rem;
  align-items: center;

  @media (pointer: coarse) { min-height: 2.75rem; }

  /* A press anywhere above or below the line counts. */
  > [data-slot='slider'] { align-self: stretch; }
`

interface PageChooserProps {
  page: number
  pageCount: number
  /** The pages that are shown together, each of which is one step of the slider. */
  spreads: readonly (readonly number[])[]
  /** The name of the shown pages. */
  shown: string
  rightToLeft: boolean
  onChoose: (page: number) => void
  /** Gives the focus back to the pages, which also ends the typing. */
  onDone: () => void
}

/** The slider and the page field. While the slider is dragged both tell the pages it would open. */
export function PageChooser({ page, pageCount, spreads, shown, rightToLeft, onChoose, onDone }: PageChooserProps) {
  /** The step that the slider is on, counted from 1. */
  const [dragged, setDragged] = useState<number | null>(null)
  const [typed, setTyped] = useState<string | null>(null)
  const step = dragged ?? spreads.findIndex(spread => spread.includes(page)) + 1
  const current = spreads[step - 1] ?? [page]
  const digits = String(pageCount).length * (spreads.length < pageCount ? 2 : 1) + 1

  const cancelled = useRef(false)

  /** The number pad of a phone has no Enter, so leaving the field takes what was typed. */
  const endTyping = () => {
    const wanted = Number.parseInt(typed ?? '', 10)
    if (!cancelled.current && Number.isFinite(wanted)) onChoose(wanted)
    cancelled.current = false
    setTyped(null)
  }

  return (
    <>
      {pageCount > 1 && (
        <Track>
          <Slider
            aria-label="Page"
            dir={rightToLeft ? 'rtl' : 'ltr'}
            aria-valuetext={dragged === null ? shown : spreadName(current, pageCount)}
            min={1}
            max={spreads.length}
            value={[step]}
            onValueChange={([value]) => setDragged(value)}
            onValueCommit={([value]) => {
              setDragged(null)
              onChoose(spreads[value - 1][0])
            }}
            // A drag that ends where it began commits nothing.
            onPointerUp={() => setDragged(null)}
            onPointerCancel={() => setDragged(null)}
          />
        </Track>
      )}
      <Form
        onSubmit={event => {
          event.preventDefault()
          onDone()
        }}
      >
        <Field>
          <PageInput
            aria-label="Page number"
            aria-description={shown}
            inputMode="numeric"
            autoComplete="off"
            value={typed ?? current.join('–')}
            style={{ '--digits': digits } as CSSProperties}
            onFocus={event => event.currentTarget.select()}
            onChange={event => setTyped(event.currentTarget.value)}
            onBlur={endTyping}
            onKeyDown={event => {
              if (event.key !== 'Escape') return
              cancelled.current = true
              onDone()
            }}
          />
          <span>of {pageCount}</span>
        </Field>
      </Form>
    </>
  )
}
