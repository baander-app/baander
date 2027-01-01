import { useRef, useState } from 'react'
import styled from 'styled-components'
import { Input } from '@/shared/components/ui/input'
import { Slider } from '@/shared/components/ui/slider'
import { textRole } from '@/shared/theme'

const Field = styled.form`
  display: flex;
  flex: none;
  align-items: center;
  gap: var(--space-sm);
  ${textRole('mono-sm')}
`

const PageInput = styled(Input)`
  ${textRole('mono-sm')}
  width: 3.5rem;
  border-color: var(--color-input-boundary);
  text-align: right;

  @media (pointer: coarse) { height: 2.75rem; }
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
  shown: string
  rightToLeft: boolean
  onChoose: (page: number) => void
  /** Gives the focus back to the pages, which also ends the typing. */
  onDone: () => void
}

/** The slider and the page field. While the slider is dragged both tell the page it would open. */
export function PageChooser({ page, pageCount, shown, rightToLeft, onChoose, onDone }: PageChooserProps) {
  const [dragged, setDragged] = useState<number | null>(null)
  const [typed, setTyped] = useState<string | null>(null)
  const current = dragged ?? page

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
            aria-valuetext={dragged === null ? shown : `Page ${dragged} of ${pageCount}`}
            min={1}
            max={pageCount}
            value={[current]}
            onValueChange={([value]) => setDragged(value)}
            onValueCommit={([value]) => {
              setDragged(null)
              onChoose(value)
            }}
            // A drag that ends where it began commits nothing.
            onPointerUp={() => setDragged(null)}
            onPointerCancel={() => setDragged(null)}
          />
        </Track>
      )}
      <Field
        onSubmit={event => {
          event.preventDefault()
          onDone()
        }}
      >
        <PageInput
          aria-label="Page number"
          inputMode="numeric"
          autoComplete="off"
          value={typed ?? current}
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
    </>
  )
}
