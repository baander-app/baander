import type { PageMark } from '../api/types'

/** The most characters that the server takes for a note. */
export const MAX_NOTE_LENGTH = 2000

/** What a member did to the bookmark of a page. Without a `note` a stored one stays. */
export type BookmarkChange =
  | { action: 'set'; page: number; note?: string }
  | { action: 'remove'; page: number }

export function bookmarkOf(marks: readonly PageMark[], page: number): PageMark | undefined {
  return marks.find(mark => mark.kind === 'bookmark' && mark.page === page)
}

/** The marks with `mark` in the place of the page's bookmark, in the order of the pages. */
export function withBookmark(marks: readonly PageMark[], page: number, mark: PageMark | null): PageMark[] {
  const others = marks.filter(other => other !== bookmarkOf(marks, page))

  return mark ? [...others, mark].sort((one, other) => one.page - other.page) : others
}

/** The marks as they will be once the server took the `changes`, which stand in their order. */
export function withBookmarkChanges(marks: readonly PageMark[], changes: readonly BookmarkChange[]): PageMark[] {
  return changes.reduce<PageMark[]>((changed, change) => {
    if (change.action === 'remove') return withBookmark(changed, change.page, null)
    const { page, note } = change
    const stored = bookmarkOf(changed, page)
    const now = new Date().toISOString()

    return withBookmark(changed, page, {
      publicId: stored?.publicId ?? `new-${page}`,
      kind: 'bookmark',
      page,
      note: note === undefined ? stored?.note ?? null : note || null,
      createdAt: stored?.createdAt ?? now,
      updatedAt: now,
    })
  }, [...marks])
}

export const NO_BOOKMARKS_YET = 'No bookmarks yet. Press Bookmark while you read a page.'
