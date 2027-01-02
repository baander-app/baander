import { isWithin } from './column-under'
import { around, type Box, type PageText, type PageWord } from './word-selection'

/** So much higher than the ordinary lines of a page are those of a headline. */
const HEADLINE_FROM = 1.4

/** In characters. What is shorter is a number or a sign, and what is longer an introduction or a quotation. */
const HEADLINE_LENGTH = { from: 3, to: 160 }

/** The first letter of a paragraph that stands over several of its lines, and how much higher than these it is at least. */
const INITIAL = /^["'“”‘’«»„]?\p{Lu}$/u
const INITIAL_FROM = 1.7

/** Letters that are words of their own in some language. Before a capital or a number they are. */
const WORD_OF_ONE_LETTER = /[aiouyåæøö]$/iu

/** Up to here and from here on a page has its running head and its number, in ten-thousandths of its height. */
const MARGINS = { top: 800, bottom: 9300 }
/** More short lines than this at one end of a page are a list and no running head. */
const MOST_IN_MARGIN = 3
const LONGEST_IN_MARGIN = 40

/** Words that stand together, all of them in one find or in none. */
export interface TextPart {
  readonly text: string
  /** The number of the find on the page. */
  readonly match: number | null
}

export interface Paragraph {
  readonly isHeadline: boolean
  readonly parts: readonly TextPart[]
}

interface Line {
  readonly words: readonly PageWord[]
  readonly box: Box
  /** Whether it is no line of the text: it reads up or down the page, as the name of a photographer does at its edge, or has one letter. */
  readonly isStray: boolean
}

/** The lines of one paragraph on the page. */
interface Block {
  readonly lines: readonly Line[]
  readonly box: Box
}

const heightOf = ([, top, , bottom]: Box) => bottom - top
const textOf = (words: readonly PageWord[]) => words.map(({ text }) => text).join(' ')
const blockOf = (lines: readonly Line[]): Block => ({ lines, box: around(lines.map(({ box }) => box)) })
const wordsOf = (lines: readonly Line[]) => lines.flatMap(({ words }) => words)
const isStray = ({ lines }: Block) => lines.every(line => line.isStray)

/** The height of the line that the middle word stands in, so that initials and captions count for no more than they say. */
function usualHeight(lines: readonly Line[]): number {
  const ofWords = lines.flatMap(({ words, box }) => words.map(() => heightOf(box))).sort((one, other) => one - other)

  return ofWords[Math.floor(ofWords.length / 2)] ?? 0
}

function linesOf({ words, lines }: PageText, aspect: number): Line[] {
  return lines.map(({ first, last, box }) => {
    const ofLine = words.slice(first, last + 1)
    const letters = ofLine.reduce((sum, { text }) => sum + text.length, 0)

    return { words: ofLine, box, isStray: letters < 2 ? !/\p{N}/u.test(ofLine[0].text) : letters > 2 && heightOf(box) > (box[2] - box[0]) * aspect * 1.5 }
  })
}

/** Gives an initial back to its word. A letter that is a word itself keeps its space, where that can be told. */
function beginWith(initial: string, [word, ...others]: readonly PageWord[]): PageWord[] {
  const isApart = WORD_OF_ONE_LETTER.test(initial) && /^(?:\p{N}|\p{Lu}(?!\p{Lu}))/u.test(word.text)

  return [{ ...word, text: initial + (isApart ? ' ' : '') + word.text }, ...others]
}

/** A file often has the initial of a paragraph as a line of its own, far from the one whose first word it begins. */
function joinInitials(lines: readonly Line[], ordinary: number, aspect: number): Line[] {
  const begun = new Map<Line, readonly PageWord[]>()
  const initials = new Set<Line>()
  for (const line of lines) {
    const [{ text, box }, ...others] = line.words
    const height = heightOf(box)
    if (!INITIAL.test(text) || height < ordinary * INITIAL_FROM) continue
    const isSmaller = (other: Box) => heightOf(other) * INITIAL_FROM <= height
    if (others.length > 0) {
      if (isSmaller(others[0].box)) begun.set(line, beginWith(text, others))
      continue
    }
    const [beside] = lines
      .filter(other => !other.isStray && isSmaller(other.box) && !begun.has(other))
      .map(other => ({ other, apart: (other.box[0] - box[2]) * aspect, above: Math.abs(other.box[1] - box[1]) }))
      .filter(({ apart, above }) => Math.abs(apart - ordinary / 4) < ordinary * 0.75 && above < ordinary)
      .sort((one, other) => one.above - other.above)
    if (!beside) continue
    begun.set(beside.other, beginWith(text, beside.other.words))
    initials.add(line)
  }

  return lines.filter(line => !initials.has(line)).map(line => ({ ...line, words: begun.get(line) ?? line.words }))
}

function blocksOf(lines: readonly Line[]): Block[] {
  const blocks: Line[][] = []
  for (const line of lines) {
    const open = blocks.at(-1)
    if (open?.[0].words[0].block === line.words[0].block) open.push(line)
    else blocks.push([line])
  }

  return blocks.map(blockOf)
}

/** The running head, the number of the page and the like at one end of it: short lines above or below everything else. */
function marginOf(blocks: readonly Block[], ordinary: number, end: 'top' | 'bottom'): readonly Block[] {
  const isThere = ([, top, , bottom]: Box) => end === 'top' ? bottom <= MARGINS.top : top >= MARGINS.bottom
  const isBeyond = ([, top, , bottom]: Box, [, otherTop, , otherBottom]: Box) => (
    end === 'top' ? bottom + ordinary <= otherTop : top - ordinary >= otherBottom
  )
  const isShort = ({ lines, box }: Block) => {
    const text = textOf(lines[0].words)

    return lines.length === 1 && text.length <= LONGEST_IN_MARGIN && !/[.!?]$/.test(text) && heightOf(box) < ordinary * HEADLINE_FROM
  }
  const aside = blocks.filter(block => isThere(block.box) && !isStray(block) && isShort(block))
  const text = blocks.filter(block => !aside.includes(block) && !isStray(block))
  const margin = aside.filter(({ box }) => text.every(other => isBeyond(box, other.box)))
  // The caption of a picture stands at the foot of a page too, and has neither a number nor capitals alone.
  const isFoot = end === 'top' || margin.some(({ lines: [{ words }] }) => /\p{N}|^\P{Ll}+$/u.test(textOf(words)))

  return margin.length <= MOST_IN_MARGIN && isFoot ? margin : []
}

const areInOneColumn = (one: Box, [left, , right]: Box) => (
  isWithin(one, { left, right }) || isWithin([left, 0, right, 0], { left: one[0], right: one[2] })
)

/**
 * Puts the paragraphs that stand close below each other in one column behind each other. A file has its columns in the
 * order of reading, but now and then a part of one comes after all others.
 */
function inColumns(blocks: readonly Block[], ordinary: number): Block[] {
  /** How far `low` begins below the end of `high`, or null where it does not follow it in its column. */
  const gapBetween = ({ box: high }: Block, { box: low }: Block) => {
    const gap = low[1] - high[3]

    return low[1] > high[1] && gap > -ordinary / 2 && gap <= ordinary * 3 && areInOneColumn(high, low) ? gap : null
  }
  const nearest = (gapTo: (other: Block) => number | null) => blocks
    .map(other => ({ other, gap: gapTo(other) }))
    .filter((near): near is { other: Block; gap: number } => near.gap !== null)
    .sort((one, other) => one.gap - other.gap)
    .at(0)?.other
  const below = new Map(blocks.map(block => [block, nearest(other => gapBetween(block, other))]))
  const above = new Map(blocks.map(block => [block, nearest(other => gapBetween(other, block))]))
  const before = (block: Block) => {
    const other = above.get(block)

    return other && below.get(other) === block ? other : undefined
  }
  const after = (block: Block) => {
    const other = below.get(block)

    return other && above.get(other) === block ? other : undefined
  }

  const ordered = new Set<Block>()
  for (const block of blocks) {
    if (ordered.has(block)) continue
    let next: Block | undefined = block
    for (let first = before(block); first; first = before(first)) next = first
    for (; next; next = after(next)) ordered.add(next)
  }

  return [...ordered]
}

/** Closes the lines and the divided words, and keeps apart what a search has found. */
function partsOf(words: readonly PageWord[]): TextPart[] {
  const parts: TextPart[] = []
  const add = (text: string, match: number | null) => {
    const last = parts.at(-1)
    if (last && last.match === match) parts[parts.length - 1] = { text: last.text + text, match }
    else parts.push({ text, match })
  }
  words.forEach(({ text, match, continues }, index) => {
    add(text, match)
    const next = words[index + 1]
    if (next && !continues) add(' ', match === next.match ? match : null)
  })

  return parts
}

/** A paragraph that goes on in the next column, or behind a picture, without the end of its sentence. */
function goesOn(words: readonly PageWord[], next: readonly PageWord[]): boolean {
  return /[\p{L},]$/u.test(words.at(-1)?.text ?? '') && /^\p{Ll}/u.test(next[0].text)
}

function readParagraphs(text: PageText, aspect: number): Paragraph[] {
  const all = linesOf(text, aspect)
  const ordinary = usualHeight(all.filter(line => !line.isStray))
  const blocks = blocksOf(joinInitials(all, ordinary, aspect))
  const margins = [...marginOf(blocks, ordinary, 'top'), ...marginOf(blocks, ordinary, 'bottom')]
  const inner = blocks.filter(block => !margins.includes(block))
  const isHeadline = ({ lines }: Block) => {
    const { length } = textOf(wordsOf(lines))

    return length >= HEADLINE_LENGTH.from && length <= HEADLINE_LENGTH.to && usualHeight(lines) >= ordinary * HEADLINE_FROM
  }

  const paragraphs: { isHeadline: boolean; words: readonly PageWord[] }[] = []
  for (const block of inColumns(inner.filter(block => !isStray(block)), ordinary)) {
    const words = wordsOf(block.lines)
    const last = paragraphs.at(-1)
    if (last && !last.isHeadline && !isHeadline(block) && goesOn(last.words, words)) {
      paragraphs[paragraphs.length - 1] = { isHeadline: false, words: [...last.words, ...words] }
    } else {
      paragraphs.push({ isHeadline: isHeadline(block), words })
    }
  }
  const stray = inner.filter(isStray)
  const letters = stray.filter(({ lines: [{ words }] }) => textOf(words).length < 2).flatMap(({ lines }) => wordsOf(lines))
  const rest = stray.map(({ lines }) => wordsOf(lines)).filter(words => !letters.includes(words[0]))
  const aside = [...rest, letters].filter(words => words.length > 0).map(words => ({ isHeadline: false, words }))

  return [...paragraphs, ...aside].map(({ words, ...kind }) => ({ ...kind, parts: partsOf(words) }))
}

/** What is known of the open pages. Their text is drawn again with each movement of a finger that turns. */
const known = new WeakMap<PageText, Paragraph[]>()

/**
 * The paragraphs of a page, without its columns, the breaks of its lines, its running head and its number. Those in
 * plainly larger letters are headlines. What is no line of the text, such as letters that are strewn over the page, stands
 * at the end.
 *
 * @param aspect the width of the page divided by its height, since the shares of both are not equally long
 */
export function paragraphsOf(text: PageText, aspect: number): readonly Paragraph[] {
  const paragraphs = known.get(text) ?? readParagraphs(text, aspect)
  known.set(text, paragraphs)

  return paragraphs
}
