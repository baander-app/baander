import { useCallback, useEffect, useEffectEvent, useMemo, useRef, type RefObject } from 'react'
import {
  BookView,
  type BookCommand,
  type BookEvent,
  type Find,
  type Look,
  type Target,
} from '../../../../../book-view/src/index.ts'
import type { BookDetail, BookFind, BookMark } from '../api/types'
import { isBookHighlight } from '../lib/book-marks'
import { numberedSections } from '../lib/book-order'
import { simpleType } from '../lib/simple-type'
import { textSizeInPx, type BookLook } from '../stores/book-look-store'

function engineLook(
  { pages, size, margins, lines, simple, typeface, paper }: Omit<BookLook, 'list'>,
  interfaceFonts: string,
  roomBelow: number,
): Look {
  return {
    flow: pages === 'scroll' ? 'scroll' : 'pages',
    pages: pages === 'scroll' ? 'fitting' : pages,
    size: textSizeInPx(size),
    margins,
    lines,
    paper,
    simple,
    ...simpleType(typeface, interfaceFonts),
    roomBelow,
  }
}

/** The fonts of the interface in the language of the element, which decides between the forms of Han characters. */
function fontsOf(element: Element): string {
  return getComputedStyle(element).getPropertyValue('--font-ui') || 'sans-serif'
}

function highlightsOf(marks: readonly BookMark[]) {
  return marks.filter(isBookHighlight).map(({ publicId: id, section, start, end, color }) => ({ id, section, start, end, color }))
}

function wordsOf(finds: readonly BookFind[], chosenFind: number | null): Find[] {
  return finds.flatMap(({ section, words }, index) => (
    words.map(([start, end]) => ({ section, start, end, ...(index === chosenFind ? { chosen: true } : {}) }))
  ))
}

interface BookViewOptions {
  /** The element that shows the book. */
  stage: RefObject<HTMLElement | null>
  book: BookDetail
  /** The address of the prepared files. */
  files: string
  /** The address of the small cover, once it is there. */
  cover: string | null
  look: BookLook
  /** What the controls take of the lower edge of the pages, in px. */
  roomBelow: number
  marks: readonly BookMark[]
  finds: readonly BookFind[]
  /** The index of the find that somebody has stepped to. */
  chosenFind: number | null
  /** The highlight whose bar is open. */
  chosen: string | null
  at: Target
  onEvent: (event: BookEvent) => void
}

/** Shows the book with the engine for as long as the reader is open. A book with another text needs a new reader. */
export function useBookView({ stage, book, files, cover, look, roomBelow, marks, finds, chosenFind, chosen, at, onEvent }: BookViewOptions) {
  const view = useRef<BookView | null>(null)
  const send = useCallback((command: BookCommand) => view.current?.send(command), [])
  const hear = useEffectEvent(onEvent)
  const highlights = useMemo(() => highlightsOf(marks), [marks])
  const open = useEffectEvent((element: HTMLElement) => {
    const opened = new BookView(element, event => hear(event))
    opened.send({
      type: 'open',
      files,
      title: book.title,
      language: book.language,
      rightToLeft: book.rightToLeft,
      sections: numberedSections(book),
      chapters: book.chapters,
      look: engineLook(look, fontsOf(element), roomBelow),
      marks: highlights,
      at,
      enlarges: true,
    })

    return opened
  })

  useEffect(() => {
    if (!stage.current) return
    const opened = open(stage.current)
    view.current = opened

    return () => {
      opened.close()
      view.current = null
    }
  }, [stage])

  useEffect(() => send({ type: 'files', files }), [send, files])
  useEffect(() => send({ type: 'cover', address: cover }), [send, cover])
  // The list that the panel shows is a part of the choices, and no reason to lay the pages out again.
  const { pages, size, margins, lines, simple, typeface, paper } = look
  useEffect(() => {
    if (!stage.current) return
    const chosenLook = { pages, size, margins, lines, simple, typeface, paper }
    send({ type: 'look', look: engineLook(chosenLook, fontsOf(stage.current), roomBelow) })
  }, [send, stage, pages, size, margins, lines, simple, typeface, paper, roomBelow])
  useEffect(() => send({ type: 'marks', marks: highlights }), [send, highlights])
  useEffect(() => send({ type: 'finds', finds: wordsOf(finds, chosenFind) }), [send, finds, chosenFind])
  useEffect(() => send({ type: 'choose', mark: chosen }), [send, chosen])

  return send
}
