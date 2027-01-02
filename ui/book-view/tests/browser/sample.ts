import { readFileSync } from 'node:fs'
import type { BookCommandOf, BookSection, Look } from '../../src/messages.ts'

export const FILES = '/api/books/files/sample/1798700400/signature/'

export const LOOK: Look = {
  flow: 'pages',
  pages: 'one',
  size: 18,
  margins: 'normal',
  lines: 'printed',
  paper: 'printed',
  simple: false,
}

/** The number of characters of a sample, which the server counts for a real book. */
function lengthOf(number: number): number {
  const source = readFileSync(`${import.meta.dirname}/../sample-book/${number}.xhtml`, 'utf8')

  return source
    .replace(/^.*<body[^>]*>/s, '')
    .replace(/<rt>.*?<\/rt>/g, '')
    .replace(/<img[^>]*>|<(svg|math)[^>]*>.*?<\/\1>/g, 'x')
    .replace(/<[^>]+>/g, '')
    .replace(/\s+/g, ' ')
    .trim()
    .length
}

const section = (number: number, more: Partial<BookSection> = {}): BookSection => ({
  number,
  length: number === 8 ? 300_373 : lengthOf(number),
  linear: true,
  fixedSize: null,
  side: null,
  ...more,
})

const page = { width: 600, height: 800 }

export const PLATE = section(1)
export const STORY = section(2)
export const WILD = section(3)
export const PICTURE_LEFT = section(4, { fixedSize: page, side: 'left' })
export const PICTURE_RIGHT = section(5, { fixedSize: page, side: 'right' })
export const VERTICAL = section(6)
export const ARABIC = section(7)
export const LONG = section(8)
/** A heading and a sentence. */
export const SHORT = section(9)
/** What the server lets nobody see: scripts, listeners, and addresses outside of the book. */
export const HOSTILE = section(10)

/** Blank pages before its chapters, numbers beside its notes, a table and a box that are longer than a page. */
export const NOTES = section(11)

/** A cover as many programs write it: a drawing that holds one picture. */
export const DRAWN_COVER = section(12)

/** Notes that nothing marks but their numbers and the ways back, one of them in the section behind it. */
export const UNMARKED = section(13)
export const ENDNOTES = section(14, { linear: false })

export function book(sections: readonly BookSection[], more: Partial<BookCommandOf<'open'>> = {}): BookCommandOf<'open'> {
  return {
    type: 'open',
    files: FILES,
    title: 'Den lille pige med svovlstikkerne',
    language: 'da',
    rightToLeft: false,
    sections,
    chapters: sections.map(({ number }) => ({ title: `Kapitel ${number}`, place: { section: number, character: 0 } })),
    look: LOOK,
    marks: [],
    at: 'start',
    ...more,
  }
}
