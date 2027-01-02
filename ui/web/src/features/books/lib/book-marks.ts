import { highlightName, type HighlightColor } from '@/features/reader/lib/marks'
import { noMarksYet } from '@/features/reader/lib/no-marks-yet'
import type { BookHighlight, BookMark, BookPlace } from '../api/types'
import { percent } from './book-state'

/** Where something is in a book, as its name says it: the chapter and the share of the book before it. */
export type NamedPlace = Pick<BookMark, 'chapter' | 'progress'>

export interface BookPassage {
  section: number
  start: number
  /** Up to but not including this character. */
  end: number
  text: string
}

interface NewMark {
  /** Names the mark until the server has given it an id. */
  key: string
  at: NamedPlace
  note?: string
  /** The text whose characters the place counts, when the client has it open. */
  revision?: string | null
}

type AddedMark =
  | NewMark & { action: 'bookmark'; place: BookPlace }
  | NewMark & { action: 'highlight'; passage: BookPassage; color: HighlightColor }

/** What a member did to the marks of a book. What is left out of a change stays as it is stored. */
export type BookMarkChange =
  | AddedMark
  | { action: 'change'; markId: string; note?: string; color?: HighlightColor }
  | { action: 'remove'; markId: string }

export function isBookHighlight(mark: BookMark): mark is BookHighlight {
  return mark.kind === 'highlight' && mark.end !== null && mark.text !== null && mark.color !== null
}

/** Such as "The Road North, 38 %", and the share alone before the first chapter. */
export function placeName({ chapter, progress }: NamedPlace): string {
  return chapter === null ? percent(progress) : `${chapter}, ${percent(progress)}`
}

/** A mark in the words of a notice or of a button. */
export function bookMarkName(mark: BookMark): string {
  return `${mark.kind} ${mark.chapter === null ? 'at' : 'in'} ${placeName(mark)}`
}

/** What a list says of a highlight in words, since its color says nothing to a screen reader. */
export function bookHighlightLabel(mark: BookHighlight): string {
  return [highlightName(mark.color), placeName(mark), mark.text, mark.note].filter(Boolean).join(', ')
}

/** Puts a mark behind the others of its place. */
function withMark(marks: readonly BookMark[], mark: BookMark): BookMark[] {
  return [...marks, mark].sort((one, other) => one.section - other.section || one.start - other.start)
}

/** The marks as they are once the server took `change`, with its answer or, before that, with what was sent. */
export function withBookMarkChange(
  marks: readonly BookMark[],
  change: BookMarkChange,
  answer?: BookMark | null,
): BookMark[] {
  const now = new Date().toISOString()

  switch (change.action) {
    case 'bookmark': {
      const { key, place, at, note } = change
      const stored = marks.find(({ kind, section, start }) => (
        kind === 'bookmark' && section === place.section && start === place.character
      ))

      return withMark(marks.filter(mark => mark !== stored), answer ?? {
        publicId: stored?.publicId ?? key,
        kind: 'bookmark',
        section: place.section,
        start: place.character,
        end: null,
        text: null,
        color: null,
        words: null,
        ...at,
        note: note === undefined ? stored?.note ?? null : note || null,
        createdAt: stored?.createdAt ?? now,
        updatedAt: now,
      })
    }
    case 'highlight':
      return withMark(marks, answer ?? {
        publicId: change.key,
        kind: 'highlight',
        ...change.passage,
        ...change.at,
        color: change.color,
        words: null,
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

/** What brings a removed mark back as it was, under another id. */
export function restoring(mark: BookMark): AddedMark {
  const { section, start, note, chapter, progress } = mark
  const common = { key: `new-${crypto.randomUUID()}`, at: { chapter, progress }, note: note ?? undefined }
  if (!isBookHighlight(mark)) return { action: 'bookmark', place: { section, character: start }, ...common }

  return {
    action: 'highlight',
    passage: { section, start, end: mark.end, text: mark.text },
    color: mark.color,
    ...common,
  }
}

export const NO_BOOK_MARKS_YET = noMarksYet(true)
export const NO_MARKS_IN_PICTURES_YET = noMarksYet(false)
