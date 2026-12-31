import { firstIndex, type SectionText } from './section-text.ts'

/** The characters of a word, with the punctuation that touches it. */
export interface Word {
  readonly start: number
  readonly end: number
}

const SPACE = /^\s+$/u
const OPENING = /^\p{Ps}/u
const PICTURE = '\uFFFC'

function segmenterFor(language: string | null): Intl.Segmenter {
  try {
    return new Intl.Segmenter(language ?? undefined, { granularity: 'word' })
  } catch {
    // Books name languages that are none.
    return new Intl.Segmenter(undefined, { granularity: 'word' })
  }
}

/**
 * The words of a section. The rules of its language divide them, so that Japanese has words too. Punctuation belongs to
 * the word that it follows, and an opening bracket to the next one.
 */
export class SectionWords {
  private readonly text: SectionText
  private readonly segmenter: Intl.Segmenter
  private readonly paragraphs = new Map<number, readonly Word[]>()

  constructor(text: SectionText, language: string | null) {
    this.text = text
    this.segmenter = segmenterFor(language)
  }

  /** The word that holds a character, or the first one behind it. */
  from(character: number): Word | null {
    const word = this.at(character)

    return word && word.end > character ? word : this.next({ start: character, end: character })
  }

  /** The word that holds a character, or the last one before it. */
  upTo(character: number): Word | null {
    const word = this.at(character)

    return word && word.start <= character ? word : this.previous({ start: character, end: character })
  }

  /** The word that holds a character, or one beside it in its paragraph. */
  at(character: number): Word | null {
    const words = this.inParagraph(character)

    return words[firstIndex(0, words.length, index => words[index].end > character)] ?? words.at(-1) ?? null
  }

  next({ end }: Word): Word | null {
    for (let from = end; from < this.text.length;) {
      const found = this.inParagraph(from).find(({ start }) => start >= end)
      if (found) return found
      from = this.text.paragraphOf(from).end
    }

    return null
  }

  previous({ start }: Word): Word | null {
    for (let from = start - 1; from >= 0;) {
      const found = this.inParagraph(from).findLast(({ end }) => end <= start)
      if (found) return found
      from = this.text.paragraphOf(from).start - 1
    }

    return null
  }

  private inParagraph(character: number): readonly Word[] {
    const { start, end } = this.text.paragraphOf(character)
    const known = this.paragraphs.get(start)
    if (known) return known
    const words = this.divide(this.text.slice(start, end), start)
    this.paragraphs.set(start, words)

    return words
  }

  private divide(paragraph: string, offset: number): readonly Word[] {
    const words: Word[] = []
    let at = offset
    let begun: number | null = null
    /** Whether what was begun has letters, after which an opening bracket begins the next word. */
    let hasLetters = false
    const finish = () => {
      if (begun !== null) words.push({ start: begun, end: at })
      begun = null
      hasLetters = false
    }

    for (const { segment, isWordLike } of this.segmenter.segment(paragraph)) {
      const isApart = SPACE.test(segment) || segment === PICTURE
      if (isApart || (hasLetters && (isWordLike || OPENING.test(segment)))) finish()
      if (!isApart) {
        begun ??= at
        hasLetters ||= isWordLike === true
      }
      at += [...segment].length
    }
    finish()

    return words
  }
}
