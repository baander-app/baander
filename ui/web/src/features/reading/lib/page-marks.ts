import type { Highlight, HighlightColor, PageMark } from '../api/types'
import type { Box } from '../components/reader/word-selection'

/** The most characters that the server takes for a note. */
export const MAX_NOTE_LENGTH = 2000

export const HIGHLIGHT_COLORS: readonly HighlightColor[] = ['yellow', 'green', 'blue', 'pink']

const HIGHLIGHT_NAMES: Record<HighlightColor, string> = {
  yellow: 'Yellow highlight',
  green: 'Green highlight',
  blue: 'Blue highlight',
  pink: 'Pink highlight',
}

export function highlightName(color: HighlightColor): string {
  return HIGHLIGHT_NAMES[color]
}

/** Words of a page that a member marks. */
export interface Passage {
  page: number
  text: string
  lines: Box[]
}

/** What a member did to the marks of an issue. What is left out of a change stays as it is stored. */
export type MarkChange =
  | { action: 'bookmark'; page: number; note?: string }
  | { action: 'unbookmark'; page: number }
  | { action: 'highlight'; key: string; passage: Passage; color: HighlightColor; note?: string }
  | { action: 'change'; markId: string; note?: string; color?: HighlightColor }
  | { action: 'remove'; markId: string }

export function isHighlight(mark: PageMark): mark is Highlight {
  return mark.kind === 'highlight' && mark.text !== null && mark.color !== null && mark.lines !== null
}

export function bookmarkOf(marks: readonly PageMark[], page: number): PageMark | undefined {
  return marks.find(mark => mark.kind === 'bookmark' && mark.page === page)
}

/** A mark in the words of a notice or of a button. */
export function markName({ kind, page }: PageMark): string {
  return kind === 'highlight' ? `highlight on page ${page}` : `bookmark of page ${page}`
}

/** What a list says of a highlight in words, since its color says nothing to a screen reader. */
export function markLabel({ color, page, text, note }: Highlight): string {
  return [highlightName(color), `page ${page}`, text, note].filter(Boolean).join(', ')
}

/** Puts a mark behind the others of its page. */
function withMark(marks: readonly PageMark[], mark: PageMark): PageMark[] {
  return [...marks, mark].sort((one, other) => one.page - other.page)
}

/** The marks as they are once the server took `change`, with its answer or, before that, with what was sent. */
export function withMarkChange(marks: readonly PageMark[], change: MarkChange, answer?: PageMark | null): PageMark[] {
  const now = new Date().toISOString()

  switch (change.action) {
    case 'bookmark': {
      const { page, note } = change
      const stored = bookmarkOf(marks, page)

      return withMark(marks.filter(mark => mark !== stored), answer ?? {
        publicId: stored?.publicId ?? `new-${page}`,
        kind: 'bookmark',
        page,
        note: note === undefined ? stored?.note ?? null : note || null,
        text: null,
        color: null,
        lines: null,
        createdAt: stored?.createdAt ?? now,
        updatedAt: now,
      })
    }
    case 'unbookmark':
      return marks.filter(mark => mark !== bookmarkOf(marks, change.page))
    case 'highlight':
      return withMark(marks, answer ?? {
        publicId: change.key,
        kind: 'highlight',
        ...change.passage,
        color: change.color,
        note: change.note || null,
        createdAt: now,
        updatedAt: now,
      })
    case 'change':
      return marks.map(mark => mark.publicId !== change.markId ? mark : answer ?? {
        ...mark,
        color: change.color ?? mark.color,
        note: change.note === undefined ? mark.note : change.note || null,
        updatedAt: now,
      })
    case 'remove':
      return marks.filter(({ publicId }) => publicId !== change.markId)
  }
}

/** The marks as they will be once the server took the `changes`, which stand in their order. */
export function withMarkChanges(marks: readonly PageMark[], changes: readonly MarkChange[]): PageMark[] {
  return changes.reduce<PageMark[]>((changed, change) => withMarkChange(changed, change), [...marks])
}

/** Whether `change` takes `mark` away. */
export function removes(change: MarkChange, mark: PageMark): boolean {
  if (change.action === 'unbookmark') return mark.kind === 'bookmark' && mark.page === change.page

  return change.action === 'remove' && mark.publicId === change.markId
}

export const NO_BOOKMARKS_YET = 'No bookmarks yet. Press Bookmark while you read a page, or select words to highlight them.'
/** For an issue without words. */
export const NO_PAGES_BOOKMARKED_YET = 'No bookmarks yet. Press Bookmark while you read a page.'
