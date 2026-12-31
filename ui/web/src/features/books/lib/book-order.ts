import { Book as Order } from '../../../../../book-view/src/index.ts'
import type { BookDetail, BookPlace } from '../api/types'
import type { NamedPlace } from './book-marks'

/** The sections of a book as the engine takes them, which counts them from 1. */
export function numberedSections({ sections }: Pick<BookDetail, 'sections'>) {
  return sections.map(({ size, ...section }, index) => ({
    ...section,
    number: index + 1,
    fixedSize: size && { width: size[0], height: size[1] },
  }))
}

/** Counts shares and finds chapters by the rule of the engine. */
export function orderOf(book: Pick<BookDetail, 'sections' | 'chapters' | 'rightToLeft'>): Order {
  return new Order(numberedSections(book), book.chapters, book.rightToLeft)
}

export function namedPlace(order: Order, place: BookPlace): NamedPlace {
  const chapter = order.chapterAt(place)

  return { chapter: chapter === null ? null : order.chapters[chapter].title, progress: order.shareOf(place) }
}

/** What somebody reads in a minute, in characters. */
const PER_MINUTE = 1400
/** The same where one character holds as much as several letters. */
const PER_MINUTE_OF_HAN = 500

/** How long the rest of the chapter takes, or null outside of a chapter and at its end. */
export function minutesLeft(
  { characterCount, language }: Pick<BookDetail, 'characterCount' | 'language'>,
  order: Order,
  chapter: number | null,
  /** The share up to the last word in sight. */
  read: number,
): number | null {
  if (chapter === null) return null
  // The contents of a book need not follow the order of its text, and headings can share a place.
  const start = order.shareOf(order.chapters[chapter].place!)
  const next = order.chapters.reduce((nearest, { place }) => {
    const share = place ? order.shareOf(place) : 0

    return share > start && share < nearest ? share : nearest
  }, 1)
  const characters = Math.round((next - read) * characterCount)
  if (characters <= 0) return null

  return characters / (/^(?:zh|ja|ko)\b/i.test(language ?? '') ? PER_MINUTE_OF_HAN : PER_MINUTE)
}

export function minutesText(minutes: number): string {
  if (minutes < 1) return 'Less than a minute left in this chapter'
  const whole = Math.round(minutes)

  return `${whole} ${whole === 1 ? 'minute' : 'minutes'} left in this chapter`
}
