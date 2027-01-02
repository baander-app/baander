import type { PageText, PageWord } from './word-selection'

/** So much higher than the ordinary lines of a page are those of a headline. */
const HEADLINE_FROM = 1.4

/** In characters. What is shorter is the initial of a paragraph, and what is longer an introduction or a quotation. */
const HEADLINE_LENGTH = { from: 3, to: 160 }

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

/** The height of a line that the middle word of `words` stands in. Initials and captions do not count for more than they say. */
function usualHeight(words: readonly PageWord[], heights: ReadonlyMap<number, number>): number {
  const ofWords = words.map(({ line }) => heights.get(line) ?? 0).sort((one, other) => one - other)

  return ofWords[Math.floor(ofWords.length / 2)] ?? 0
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

/** The paragraphs of a page, without its columns and the breaks of its lines. Those in plainly larger letters are headlines. */
export function paragraphsOf({ words, lines }: PageText): Paragraph[] {
  const heights = new Map(lines.map(({ first, box: [, top, , bottom] }) => [words[first].line, bottom - top]))
  const ordinary = usualHeight(words, heights)
  const blocks: PageWord[][] = []
  for (const word of words) {
    const open = blocks.at(-1)
    if (open?.[0].block === word.block) open.push(word)
    else blocks.push([word])
  }

  return blocks.map(block => {
    const parts = partsOf(block)
    const length = parts.reduce((sum, { text }) => sum + text.length, 0)
    const hasLength = length >= HEADLINE_LENGTH.from && length <= HEADLINE_LENGTH.to

    return { isHeadline: hasLength && usualHeight(block, heights) >= ordinary * HEADLINE_FROM, parts }
  })
}
