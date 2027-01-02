import { isAxiosError } from 'axios'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import type { MemberMark } from './marks'

export const REMOVED_NOTICE = 'reading-mark-removed'
export const NOTE_NOTICE = 'reading-mark-note'
export const COPY_NOTICE = 'reading-copied'

/** Longer than the default, to leave the time to reach the button. */
export const NOTICE_MS = 8000

export const NOT_HIGHLIGHTED = 'The passage could not be highlighted. Try again.'

/** The server's words where it has a reason of its own, such as too many marks. */
export function markRefusal(error: unknown, otherwise: string): string {
  const status = isAxiosError(error) ? error.response?.status : undefined

  return status === 409 || status === 422 ? parseApiError(error, otherwise).message : otherwise
}

/** The button in the bar of a passage that opens its note, and gets the focus back from it. */
export const NOTE_BUTTON = '[data-note-button]:not(:disabled)'

export function noteLabel(mark: Pick<MemberMark, 'note'> | null): string {
  return mark?.note ? 'Edit the note' : 'Add a note'
}

/** What the menu of a mark offers, in every list of marks. */
export function markMenu(mark: Pick<MemberMark, 'kind' | 'note'>, writeNote: () => void, remove: () => void) {
  return [
    { label: noteLabel(mark), run: writeNote },
    { label: `Remove the ${mark.kind}`, run: remove },
  ]
}
