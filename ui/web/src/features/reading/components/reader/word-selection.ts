import type { Point } from '@/features/reader/lib/geometry'

/** Left, top, right and bottom in ten-thousandths of the page, which hold in every size and copy of it. */
export type Box = [left: number, top: number, right: number, bottom: number]

export interface PageWord {
  readonly text: string
  readonly box: Box
  /** Words with one number stand in one line of the page. */
  readonly line: number
  /** Words with one number stand in one paragraph. */
  readonly block: number
  /** Whether the next word is the rest of this one, without a space between. */
  readonly continues: boolean
  /** The find that the word is a part of, counted from 1. */
  readonly match: number | null
}

/** The first and the last word of a passage. */
export interface WordRange {
  readonly first: number
  readonly last: number
}

interface TextLine extends WordRange {
  readonly box: Box
}

/** The words of a page in reading order, column by column, with the lines they stand in. */
export interface PageText {
  readonly words: readonly PageWord[]
  readonly lines: readonly TextLine[]
}

export interface WordSelection {
  readonly page: number
  /** The word that the selection began at, or null while the word cursor of the keyboard only stands on a word. */
  readonly anchor: number | null
  /** Where the selection ends, and where the word cursor stands. */
  readonly head: number
  /** What made it. Only keys have a word cursor, and only a finger needs handles to change what it selected. */
  readonly by: 'mouse' | 'finger' | 'keys'
}

/** The most that the server takes for one highlight. */
const MAX_PASSAGE_LENGTH = 4000
const MAX_PASSAGE_LINES = 200

const isBetween = (value: number, low: number, high: number) => value >= low && value <= high

/** How far a value is outside of a span. */
const beyond = (value: number, low: number, high: number) => Math.max(low - value, 0, value - high)

/** The box around all of `boxes`. */
export function around(boxes: readonly Box[]): Box {
  return [
    Math.min(...boxes.map(([left]) => left)),
    Math.min(...boxes.map(([, top]) => top)),
    Math.max(...boxes.map(([, , right]) => right)),
    Math.max(...boxes.map(([, , , bottom]) => bottom)),
  ]
}

function boxAround(words: readonly PageWord[], { first, last }: WordRange): Box {
  return around(words.slice(first, last + 1).map(({ box }) => box))
}

export function pageText(words: readonly PageWord[]): PageText {
  const ranges: WordRange[] = []
  words.forEach(({ line }, index) => {
    const open = ranges.at(-1)
    if (open && words[open.first].line === line) ranges[ranges.length - 1] = { first: open.first, last: index }
    else ranges.push({ first: index, last: index })
  })

  return { words, lines: ranges.map(range => ({ ...range, box: boxAround(words, range) })) }
}

/** The word of a line that is nearest to `x`. Between two words that is the nearer one. */
function wordInLine({ words }: PageText, { first, last }: WordRange, x: number): number {
  let nearest = first
  for (let index = first + 1; index <= last; index++) {
    const [left, , right] = words[index].box
    const [nearestLeft, , nearestRight] = words[nearest].box
    if (beyond(x, left, right) < beyond(x, nearestLeft, nearestRight)) nearest = index
  }

  return nearest
}

function middleOf([, top, , bottom]: Box): number {
  return (top + bottom) / 2
}

const EXACTLY: Point = { x: 0, y: 0 }

/**
 * The word at a point, where a press can begin a selection. The gaps between the words of a line belong
 * to it. The boxes of large headlines overlap those of the lines around them, so of several lines the one
 * whose middle is nearest has the point.
 *
 * @param reach how far beside a line the point may be, for a finger, which covers more than a line of small text
 */
export function wordAt(text: PageText, { x, y }: Point, reach = EXACTLY): number | null {
  const [line] = text.lines
    .map(({ box: [left, top, right, bottom], ...range }) => ({
      range,
      beside: beyond(x, left, right),
      above: beyond(y, top, bottom),
      fromMiddle: Math.abs(y - (top + bottom) / 2),
    }))
    .filter(({ beside, above }) => beside <= reach.x && above <= reach.y)
    .sort((one, other) => one.above - other.above || one.beside - other.beside || one.fromMiddle - other.fromMiddle)

  return line ? wordInLine(text, line.range, x) : null
}

/**
 * The word nearest to a point, which a selection reaches to while the hand moves anywhere on the page.
 *
 * @param aspect the width of the page divided by its height, since the shares of both are not equally long
 */
export function wordNear(text: PageText, { x, y }: Point, aspect: number): number | null {
  const [line] = text.lines
    .map(({ box, ...range }) => ({
      range,
      distance: Math.hypot(beyond(x, box[0], box[2]) * aspect, beyond(y, box[1], box[3])),
      fromMiddle: Math.abs(y - middleOf(box)),
    }))
    .sort((one, other) => one.distance - other.distance || one.fromMiddle - other.fromMiddle)

  return line ? wordInLine(text, line.range, x) : null
}

/** The first word in reading order whose middle lies in `area`, the part of the page that is in sight. */
export function firstWordIn({ words }: PageText, [left, top, right, bottom]: Box): number | null {
  const index = words.findIndex(({ box }) => (
    isBetween((box[0] + box[2]) / 2, left, right) && isBetween(middleOf(box), top, bottom)
  ))

  return index === -1 ? null : index
}

export function selectFrom(page: number, word: number, by: 'mouse' | 'finger'): WordSelection {
  return { page, anchor: word, head: word, by }
}

export function extendTo(selection: WordSelection, word: number): WordSelection {
  return word === selection.head ? selection : { ...selection, head: word }
}

export function putCursor(page: number, word: number): WordSelection {
  return { page, anchor: null, head: word, by: 'keys' }
}

/** What is selected, in reading order, or null while there is only a cursor. */
export function rangeOf({ anchor, head }: WordSelection): WordRange | null {
  return anchor === null ? null : { first: Math.min(anchor, head), last: Math.max(anchor, head) }
}

/** Takes one end of a selection to another word. An end that passes the other one becomes that end. */
export function moveHandle(selection: WordSelection, handle: 'start' | 'end', word: number): WordSelection {
  const range = rangeOf(selection)
  if (!range) return selection

  return { ...selection, anchor: handle === 'start' ? range.last : range.first, head: word }
}

export const CURSOR_KEYS = ['ArrowRight', 'ArrowLeft', 'ArrowDown', 'ArrowUp', 'Home', 'End'] as const

export type CursorKey = (typeof CURSOR_KEYS)[number]

/** Up and down lead to the line before and after in reading order, to the word nearest to the one that was left. */
function wordFor(key: CursorKey, text: PageText, head: number): number | null {
  const { words, lines } = text
  const row = lines.findIndex(({ first, last }) => isBetween(head, first, last))
  const [left, , right] = words[head].box
  const inLine = (line: TextLine | undefined) => line ? wordInLine(text, line, (left + right) / 2) : null

  switch (key) {
    case 'ArrowRight': return head + 1 < words.length ? head + 1 : null
    case 'ArrowLeft': return head > 0 ? head - 1 : null
    case 'ArrowDown': return inLine(lines[row + 1])
    case 'ArrowUp': return inLine(lines[row - 1])
    case 'Home': return lines[row].first
    case 'End': return lines[row].last
  }
}

export interface ShownText {
  readonly page: number
  readonly text: PageText
}

/**
 * Moves the word cursor. With `selects` it takes the selection along, which stays on its page; without,
 * nothing is selected any more, and the cursor goes on to the other page that is shown.
 *
 * @param shown the shown pages that have words, in their order
 */
export function moveCursor(
  shown: readonly ShownText[],
  selection: WordSelection,
  key: CursorKey,
  selects: boolean,
): WordSelection {
  const { page, anchor, head } = selection
  const place = shown.findIndex(other => other.page === page)
  if (place === -1) return selection
  const word = wordFor(key, shown[place].text, head)

  if (selects) return { page, anchor: anchor ?? head, head: word ?? head, by: 'keys' }
  if (word !== null) return putCursor(page, word)
  const forward = key === 'ArrowRight' || key === 'ArrowDown'
  const beside = shown[place + (forward ? 1 : -1)]

  return beside ? putCursor(beside.page, forward ? 0 : beside.text.words.length - 1) : putCursor(page, head)
}

/** Escape ends what is selected first, and the word cursor of the keyboard after it. */
export function endSelection({ page, anchor, head, by }: WordSelection): WordSelection | null {
  return anchor !== null && by === 'keys' ? putCursor(page, head) : null
}

/** The words as one reads them: lines are closed, divided words are whole, and paragraphs begin on a new line. */
export function passageText({ words }: PageText, { first, last }: WordRange): string {
  return words.slice(first, last + 1).reduce((passage, word, index, chosen) => {
    const next = chosen[index + 1]
    if (!next || word.continues) return passage + word.text

    return passage + word.text + (next.block === word.block ? ' ' : '\n')
  }, '')
}

/** A box for each line of a passage, around the words that belong to it. */
export function passageLines({ words, lines }: PageText, { first, last }: WordRange): Box[] {
  return lines
    .filter(line => line.last >= first && line.first <= last)
    .map(line => boxAround(words, { first: Math.max(line.first, first), last: Math.min(line.last, last) }))
}

/** Why a passage cannot be highlighted, or null when it can. */
export function passageProblem(text: PageText, range: WordRange): string | null {
  if ([...passageText(text, range)].length > MAX_PASSAGE_LENGTH) return 'A highlight has at most 4,000 characters. Select less.'
  if (passageLines(text, range).length > MAX_PASSAGE_LINES) return 'A highlight has at most 200 lines. Select less.'

  return null
}

export interface Find {
  /** Counted from 1 over the page. */
  readonly match: number
  /** One for each line that the find stands in. */
  readonly boxes: readonly Box[]
}

/** The finds of a search. The words of a phrase that stand in one line have one box. */
export function findsOf(text: PageText): Find[] {
  const ranges = new Map<number, WordRange>()
  text.words.forEach(({ match }, index) => {
    if (match !== null) ranges.set(match, { first: ranges.get(match)?.first ?? index, last: index })
  })

  return [...ranges].map(([match, range]) => ({ match, boxes: passageLines(text, range) }))
}

interface Lines {
  readonly lines: readonly Box[]
}

function areaOf({ lines }: Lines): number {
  return lines.reduce((sum, [left, top, right, bottom]) => sum + (right - left) * (bottom - top), 0)
}

/** The highlight at a point. Of several the smallest, because the larger one can be pressed beside it. */
export function highlightAt<T extends Lines>(highlights: readonly T[], { x, y }: Point): T | null {
  const [smallest] = highlights
    .filter(({ lines }) => lines.some(([left, top, right, bottom]) => isBetween(x, left, right) && isBetween(y, top, bottom)))
    .sort((one, other) => areaOf(one) - areaOf(other))

  return smallest ?? null
}
