import { ARROW_STEP, PAGE_STEP } from './reader-thresholds'

const isScrolledTo = ({ scrollTop, scrollHeight, clientHeight }: HTMLElement, end: 'start' | 'end') => (
  end === 'start' ? scrollTop <= 0 : scrollTop + clientHeight >= scrollHeight - 1
)

/** Takes a key for the text: it moves, and the page turns at its ends. */
export function moveText(
  sheet: HTMLElement | null,
  key: string,
  { rightToLeft, turn }: { rightToLeft: boolean; turn: (step: 1 | -1) => void },
): boolean {
  if (!sheet) return false
  const by = (share: number) => sheet.scrollBy({ top: share * sheet.clientHeight })
  switch (key) {
    case 'ArrowDown': by(ARROW_STEP); return true
    case 'ArrowUp': by(-ARROW_STEP); return true
    case ' ':
    case 'PageDown':
      if (isScrolledTo(sheet, 'end')) turn(1)
      else by(PAGE_STEP)
      return true
    case 'PageUp':
      if (isScrolledTo(sheet, 'start')) turn(-1)
      else by(-PAGE_STEP)
      return true
    case 'ArrowRight': turn(rightToLeft ? -1 : 1); return true
    case 'ArrowLeft': turn(rightToLeft ? 1 : -1); return true
    default: return false
  }
}
