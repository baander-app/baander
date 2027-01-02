import { useRef, type FocusEvent, type MouseEvent, type PointerEvent, type ReactNode } from 'react'
import { CONTROLS } from '../hooks/use-resting-controls'
import { Controls } from './reader-frame'

interface ReaderControlsProps {
  onWake: () => void
  /** The focus came to a control, also in a panel that one of them has opened, or has left them all. */
  onFocusChange: (control: Element | null) => void
  /** Gives the focus to the pages. */
  onDone: () => void
  children: ReactNode
}

/** What lies over the pages and goes away while nobody needs it. */
export function ReaderControls({ onWake, onFocusChange, onDone, children }: ReaderControlsProps) {
  const byFinger = useRef(false)
  /** A pointer that used a control leaves the focus to the pages, so that Space reads on. */
  const release = ({ currentTarget, target }: PointerEvent) => {
    // The menu is outside of the controls in the document, and its button keeps the focus for it.
    if (!(target instanceof Element) || !currentTarget.contains(target)) return
    if (!target.closest('input, [aria-haspopup]')) onDone()
  }
  /** After a tap the browser makes up a mouse press, which would bring the focus to the control again. */
  const keepFocus = (event: MouseEvent) => {
    if (byFinger.current && event.target instanceof Element && !event.target.closest('input, [aria-haspopup]')) event.preventDefault()
  }
  const loseFocus = (event: FocusEvent) => {
    if (!event.currentTarget.contains(event.relatedTarget)) onFocusChange(null)
  }

  return (
    <Controls
      {...CONTROLS}
      onPointerDown={({ pointerType }) => {
        byFinger.current = pointerType !== 'mouse'
        onWake()
      }}
      onMouseDown={keepFocus}
      // A finger that drags the slider has to keep it. Of a mouse the pages know where it is.
      onPointerMove={event => { if (event.pointerType !== 'mouse') onWake() }}
      onPointerUp={release}
      onFocus={({ target }) => onFocusChange(target)}
      onBlur={loseFocus}
    >
      {children}
    </Controls>
  )
}
