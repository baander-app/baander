import { useEffect, useRef, type FocusEvent, type ReactNode } from 'react'
import { Toaster as Sonner } from 'sonner'
import styled from 'styled-components'
import { textRole } from '@/shared/theme'

/** Sonner sets its own font and a text colour for a white toast with three attribute selectors, which these outrank. */
const ThemedToaster = styled(Sonner)`
  &&& {
    font-family: var(--font-ui);
    /* A page with controls at its lower edge lifts the notices above them. */
    margin-bottom: var(--notice-lift, 0px);
  }

  &&& [data-title] {
    ${textRole('body-sm')}
    font-weight: 500;
  }

  /* The button of a notice is its only way back, such as Undo. */
  @media (pointer: coarse) {
    &&& [data-button] {
      height: 2.75rem;
      padding-inline: var(--space-md);
    }
  }

  &&& [data-description] {
    ${textRole('caption')}
    color: var(--color-muted-foreground);
  }
`

/**
 * Gives the focus back to what had it before somebody went to a notice, once that has gone with it. Sonner would do so
 * as well, but also take it from another field where somebody writes by then, so its own handler never hears of a focus.
 */
function FocusKeeper({ children }: { children: ReactNode }) {
  const region = useRef<HTMLDivElement>(null)
  const before = useRef<HTMLElement | null>(null)

  useEffect(() => {
    const observer = new MutationObserver(() => {
      if (!before.current || document.activeElement !== document.body) return
      before.current.focus({ preventScroll: true })
      before.current = null
    })
    observer.observe(region.current!, { childList: true, subtree: true })

    return () => observer.disconnect()
  }, [])

  const isWithin = (target: EventTarget | null) => target instanceof Node && region.current?.contains(target) === true
  const enter = (event: FocusEvent) => {
    event.stopPropagation()
    if (!isWithin(event.relatedTarget)) before.current = event.relatedTarget instanceof HTMLElement ? event.relatedTarget : null
  }
  const leave = ({ relatedTarget }: FocusEvent) => {
    if (relatedTarget && !isWithin(relatedTarget)) before.current = null
  }

  return <div ref={region} style={{ display: 'contents' }} onFocusCapture={enter} onBlurCapture={leave}>{children}</div>
}

/** The sentence says what happened. A toast that waits keeps its spinner. */
const NO_ICONS = {
  success: null,
  info: null,
  warning: null,
  error: null,
}

export function Toaster() {
  return (
    <FocusKeeper>
      <ThemedToaster
        position="bottom-right"
        icons={NO_ICONS}
        toastOptions={{
          style: {
            background: 'var(--color-card)',
            color: 'var(--color-card-foreground)',
            border: '1px solid var(--color-border)',
            borderRadius: 'var(--radius-xl)',
            boxShadow: '0 4px 24px rgba(0,0,0,0.4)',
          },
        }}
        style={{
          '--normal-bg': 'var(--color-card)',
          '--normal-text': 'var(--color-card-foreground)',
          '--normal-border': 'var(--color-border)',
        } as React.CSSProperties}
      />
    </FocusKeeper>
  )
}
