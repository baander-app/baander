import type { MouseEvent } from 'react'
import styled from 'styled-components'
import { textRole } from '@/shared/theme'
import { CONTENT_ID } from './page-layout'

const Skip = styled.a`
  ${textRole('body')}
  position: fixed;
  top: var(--space-sm);
  left: var(--space-sm);
  z-index: 40;
  padding: var(--space-sm) var(--space-md);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background-color: var(--color-card);
  color: var(--color-card-foreground);
  font-weight: 500;
  text-decoration: none;
  outline: 2px solid var(--color-ring);
  outline-offset: 2px;

  &:not(:focus) { clip-path: inset(50%); }
`

/**
 * Gives the focus to the main area, which can take it only until it goes on from there: a press beside the controls of
 * a page would bring the focus to it otherwise, and a focus on the body says that nothing has it.
 */
function focusContent(content: HTMLElement) {
  const listening = new AbortController()
  const { signal } = listening
  content.tabIndex = -1
  content.addEventListener('blur', () => {
    // Only the window has lost the focus, which comes back to the main area with it.
    if (document.activeElement === content) return
    listening.abort()
    content.removeAttribute('tabindex')
  }, { signal })
  content.addEventListener('pointerdown', () => content.blur(), { signal })
  content.focus()
}

/** The first stop of the Tab key beside a navigation, out of sight until then. It leads past it to the content. */
export function SkipLink() {
  const skip = (event: MouseEvent) => {
    const content = document.getElementById(CONTENT_ID)
    if (!content) return
    // The address of the page stays as it is, and Back leads to the page before.
    event.preventDefault()
    focusContent(content)
  }

  return <Skip href={`#${CONTENT_ID}`} onClick={skip}>Skip to content</Skip>
}
