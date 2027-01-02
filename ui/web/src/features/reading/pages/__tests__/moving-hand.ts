import { fireEvent } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

/** Moves the mouse to the upper bar of the reader. That brings the bars back, which rest after three seconds. */
export function reachBars() {
  const pages = document.querySelector('section[data-paper] > :first-child')
  for (const clientY of [40, 20]) {
    if (pages) fireEvent.pointerMove(pages, { pointerType: 'mouse', clientX: 300, clientY })
  }
}

/**
 * The bars take no press while they rest. The pointer of user-event asks whether an element takes presses before it
 * moves, so on a busy computer a test that was slower than the bars found its button gone.
 */
async function click(element: Element) {
  reachBars()
  await userEvent.click(element)
}

export default { ...userEvent, click }
