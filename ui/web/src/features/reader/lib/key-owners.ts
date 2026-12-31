export const TEXT_FIELD = 'input, textarea, select, [contenteditable="true"]'

/** What fades out after it closed keeps the focus for a moment, but takes no key any more. */
export const OPENS_OVER = ['dialog', 'alertdialog', 'menu']
  .map(role => `[role="${role}"]:not([data-state="closed"])`)
  .join(', ')

/** The sidebar and the context panel are asides; Escape closes them, and not what is open. */
export const TAKES_EVERY_KEY = `aside, ${TEXT_FIELD}, ${OPENS_OVER}`

const TAKES_ARROWS = '[role="toolbar"], [role="slider"], [role="tab"], [role="radio"], [role="combobox"], [role="listbox"], [role="option"]'

export function isIn(target: EventTarget | null, places: string): boolean {
  return target instanceof Element && target.closest(places) !== null
}

/** Whether the focused control needs the key itself. */
export function isTaken(key: string, target: EventTarget | null): boolean {
  if (isIn(target, TAKES_EVERY_KEY)) return true
  if (key === ' ' || key === 'Enter') return isIn(target, 'button, a[href], summary, [role="switch"], [role="checkbox"]')

  return /^(?:Arrow|Page|Home|End)/.test(key) && isIn(target, TAKES_ARROWS)
}
