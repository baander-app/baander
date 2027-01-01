import { useEffect, useEffectEvent, useState } from 'react'
import { flushSync } from 'react-dom'
import type { Point } from '@/features/reader/lib/geometry'
import type { Highlight } from '../../api/types'
import type { PageWords } from '../../services/use-reader-queries'
import { columnUnder, type Column } from './column-under'
import { pageAspect } from './page-spreads'
import {
  bringIntoSight,
  lengthOnPage,
  pageAt,
  pointOnPage,
  sightOf,
  type ReaderChange,
  type ReaderState,
} from './reader-state'
import { FINGER_REACH } from './reader-thresholds'
import {
  CURSOR_KEYS,
  endSelection,
  extendTo,
  firstWordIn,
  highlightAt,
  moveCursor,
  moveHandle,
  putCursor,
  rangeOf,
  selectFrom,
  wordAt,
  wordNear,
  type CursorKey,
  type WordSelection,
} from './word-selection'

const NO_WORDS = 'No words on this page can be selected so far.'
const NOT_READ = 'The words of this page could not be read. Try again.'

function isCursorKey(key: string): key is CursorKey {
  return (CURSOR_KEYS as readonly string[]).includes(key)
}

interface WordSelectionOptions {
  state: ReaderState
  change: (change: ReaderChange) => void
  /** The words of the shown pages; empty for an issue that never has any. */
  words: ReadonlyMap<number, PageWords>
  highlights: readonly Highlight[]
  /** Shows why nothing can be selected. */
  onRefuse: (reason: string) => void
  /** The keys lead to a word, or select up to it. */
  onLead: (spoken: string) => void
  /** Puts the focus into the bar, which is there by then. */
  onAskBar: () => void
}

/**
 * What is selected on the shown pages, and the highlight whose bar is open. Hands and keys change it;
 * only one of the two is there at a time.
 */
export function useWordSelection({
  state,
  change,
  words,
  highlights,
  onRefuse,
  onLead,
  onAskBar,
}: WordSelectionOptions) {
  const [kept, setSelection] = useState<WordSelection | null>(null)
  const [opened, setOpened] = useState<string | null>(null)
  /** Whether a hand is changing the selection. */
  const [isMoving, setMoving] = useState(false)
  /** The page whose words the keyboard waits for, to put its cursor on them. */
  const [awaited, setAwaited] = useState<number | null>(null)

  // A page that leaves the sight takes its selection along.
  const selection = kept && words.has(kept.page) ? kept : null
  if (kept && !selection) setSelection(null)
  const highlight = highlights.find(({ publicId, page }) => publicId === opened && words.has(page)) ?? null
  if (opened !== null && !highlight) setOpened(null)
  if (awaited !== null && awaited !== state.page) setAwaited(null)

  const canSelect = words.size > 0
  const textOf = (page: number) => words.get(page)?.text ?? null
  const select = (next: WordSelection | null) => {
    setOpened(null)
    setSelection(next)
  }
  const open = (markId: string) => {
    setSelection(null)
    setOpened(markId)
  }
  const highlightOn = (page: number, point: Point) => (
    highlightAt(highlights.filter(mark => mark.page === page), point)
  )

  /** Why nothing can be selected on a page, or null while its words are there or on their way. */
  const refusalOn = (page: number) => {
    const known = words.get(page)
    if (known?.failed) return NOT_READ

    return known?.text?.words.length === 0 ? NO_WORDS : null
  }
  /** Asks again for what the next try needs. The server may have recognized the words of the page since. */
  const askAgain = (page: number) => { if (refusalOn(page)) words.get(page)?.askAgain() }

  const wordUnder = (point: Point, reach: number) => {
    const page = pageAt(state, point)
    const text = page === null ? null : textOf(page)
    if (page === null || text === null) return null
    const word = wordAt(text, pointOnPage(state, page, point), lengthOnPage(state, page, reach))

    return word === null ? null : { page, word }
  }
  const nearestTo = (page: number, point: Point) => {
    const text = textOf(page)

    return text && wordNear(text, pointOnPage(state, page, point), pageAspect(state.pageSizes, page))
  }

  const lead = (next: WordSelection) => {
    const word = textOf(next.page)?.words[next.head]
    if (!word) return
    const range = rangeOf(next)
    const count = range ? range.last - range.first + 1 : 0
    select(next)
    change(bringIntoSight(next.page, word.box))
    onLead(count === 0 ? word.text : `${word.text}, ${count} ${count === 1 ? 'word' : 'words'} selected`)
  }

  /** The page of the page field comes first, because its words may be far behind those of the other page. */
  const beginWithKeys = () => {
    const isOnItsWay = words.get(state.page)?.text === null && !words.get(state.page)?.failed
    setAwaited(isOnItsWay ? state.page : null)
    if (isOnItsWay) return
    const pages = [state.page, ...words.keys()].filter((page, index, all) => all.indexOf(page) === index)
    for (const page of pages) {
      const text = textOf(page)
      const word = text && firstWordIn(text, sightOf(state, page))
      if (word !== null) return lead(putCursor(page, word))
      askAgain(page)
    }
    const refusal = refusalOn(state.page)
    if (refusal) onRefuse(refusal)
  }

  const areAwaitedThere = awaited !== null && (words.get(awaited)?.text !== null || words.get(awaited)?.failed)
  const goOn = useEffectEvent(beginWithKeys)
  useEffect(() => {
    if (!areAwaitedThere) return
    const timer = setTimeout(() => goOn())

    return () => clearTimeout(timer)
  }, [areAwaitedThere])

  /** Opens the bar over the word cursor: that of the highlight there, or over the word alone. */
  const askBar = (at: WordSelection) => {
    const box = textOf(at.page)?.words[at.head]?.box
    if (rangeOf(at) === null && box) {
      const mark = highlightOn(at.page, { x: (box[0] + box[2]) / 2, y: (box[1] + box[3]) / 2 })
      // The cursor stays below the bar of a highlight, and goes on from there.
      flushSync(() => { if (mark) setOpened(mark.publicId); else select({ ...at, anchor: at.head }) })
    }
    onAskBar()
  }

  /** Ends what is open: the bar of a highlight, then a selection. What keys selected leaves the cursor behind. */
  const close = () => {
    if (highlight) setOpened(null)
    else setSelection(selection && endSelection(selection))
  }

  return {
    /** Whether the pages can have words at all. */
    canSelect,
    selection,
    /** The highlight whose bar is open. */
    highlight,
    isMoving,

    /** The column of text under a point, or null where none is known: in a picture, in a comic, and as long as the words are on their way. */
    columnAt: (point: Point): { page: number; column: Column } | null => {
      const page = pageAt(state, point)
      const text = page === null ? null : textOf(page)
      const column = page !== null && text ? columnUnder(text, pointOnPage(state, page, point)) : null

      return page !== null && column ? { page, column } : null
    },

    /** What a mouse has under it, for its shape. */
    under: (point: Point): 'highlight' | 'word' | null => {
      const page = pageAt(state, point)
      if (page === null) return null
      if (highlightOn(page, pointOnPage(state, page, point))) return 'highlight'

      return wordUnder(point, 0) ? 'word' : null
    },

    /** Begins a selection at a word, and says whether there is one. */
    begin: (point: Point, by: 'mouse' | 'finger'): boolean => {
      const under = wordUnder(point, by === 'finger' ? FINGER_REACH : 0)
      if (under) {
        select(selectFrom(under.page, under.word, by))
        setMoving(true)
      } else {
        const page = pageAt(state, point)
        const refusal = page === null ? null : refusalOn(page)
        if (page !== null) askAgain(page)
        // A mouse moves the page from here instead, which needs no explanation.
        if (refusal && by === 'finger') onRefuse(refusal)
      }

      return under !== null
    },
    extend: (point: Point) => {
      setSelection(current => {
        const word = current && nearestTo(current.page, point)

        return current === null || word === null ? current : extendTo(current, word)
      })
    },
    /** Takes one end of `from`, the selection that the finger found, to another word. */
    drag: (from: WordSelection, handle: 'start' | 'end', point: Point) => {
      const word = nearestTo(from.page, point)
      if (word !== null) setSelection(moveHandle(from, handle, word))
      setMoving(true)
    },
    finish: () => setMoving(false),

    /** A press without a drag. It opens a highlight or ends what is open, and says whether it did either. */
    press: (point: Point): boolean => {
      const page = pageAt(state, point)
      const mark = page === null ? null : highlightOn(page, pointOnPage(state, page, point))
      if (mark) open(mark.publicId)
      else select(null)

      return mark !== null || highlight !== null || (selection !== null && rangeOf(selection) !== null)
    },

    /** Selects words again that could not be highlighted, unless something else was selected since. */
    selectAgain: (former: WordSelection | null) => {
      setSelection(current => current && rangeOf(current) ? current : former)
    },

    close,

    /** Takes a key, or says that it is none of the selection. */
    onKey: (key: string, isShifted: boolean): boolean => {
      if (key === 'Escape') {
        if (!selection && !highlight) return false
        close()
      } else if (key === 'Enter' && canSelect) {
        if (highlight) onAskBar()
        else if (selection) askBar(selection)
        else beginWithKeys()
      } else if (selection && isCursorKey(key)) {
        const shown = [...words].flatMap(([page, { text }]) => text ? [{ page, text }] : [])
        lead(moveCursor(shown, selection, key, isShifted))
      } else return false

      return true
    },
  }
}

export type WordHands = ReturnType<typeof useWordSelection>
