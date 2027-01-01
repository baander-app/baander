import { pageHeading } from '@/shared/hooks/use-corrections'

/**
 * The ref of a button that goes without a press, such as when the server is through a list or the first show fills an
 * empty page: the heading of the page takes the focus that the button had.
 */
export function handFocusOn(button: HTMLButtonElement) {
  return () => {
    if (button === document.activeElement) pageHeading()?.focus({ preventScroll: true })
  }
}
