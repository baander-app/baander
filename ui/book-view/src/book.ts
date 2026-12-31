import type { BookChapter, BookSection, Place } from './messages.ts'

/** The sections that share a sheet: one with flowing text, or one or two pages with a fixed layout, from left to right. */
export type Spread = readonly BookSection[]

const isFixed = (section: BookSection) => section.fixedSize !== null
/** A page that is wider than high is a pair of its own. */
const isWide = ({ fixedSize }: BookSection) => fixedSize !== null && fixedSize.width > fixedSize.height

/** The pages with a fixed layout in the pairs that they name. Without a name the first page stands alone, as a cover does. */
function pairs(sections: readonly BookSection[], rightToLeft: boolean): Spread[] {
  const first = rightToLeft ? 'right' : 'left'
  const second = rightToLeft ? 'left' : 'right'
  const spreads: Spread[] = []
  /** A page that waits for the other one of its pair. */
  let waiting: BookSection | null = null
  let expected: 'left' | 'right' = second

  const finish = () => {
    if (waiting) spreads.push([waiting])
    waiting = null
  }
  for (const section of sections) {
    if (!isFixed(section)) {
      finish()
      spreads.push([section])
      expected = first
      continue
    }
    const side: 'left' | 'right' | 'center' = section.side ?? (isWide(section) ? 'center' : expected)
    if (side === 'center') {
      finish()
      spreads.push([section])
      expected = first
    } else if (side === second) {
      spreads.push(waiting ? rightToLeft ? [section, waiting] : [waiting, section] : [section])
      waiting = null
      expected = first
    } else {
      finish()
      waiting = section
      expected = second
    }
  }
  finish()

  return spreads
}

function isBehind(one: Place, other: Place): boolean {
  return one.section > other.section || (one.section === other.section && one.character > other.character)
}

/** The order of a book: which sections stand together, and how far a place is. */
export class Book {
  readonly sections: readonly BookSection[]
  readonly chapters: readonly BookChapter[]
  readonly rightToLeft: boolean
  /** The characters before each section, by its number, as the server counts the progress. */
  private readonly before = new Map<number, number>()
  private readonly total: number

  constructor(sections: readonly BookSection[], chapters: readonly BookChapter[], rightToLeft: boolean) {
    this.sections = sections
    this.chapters = chapters
    this.rightToLeft = rightToLeft
    let total = 0
    for (const section of sections) {
      this.before.set(section.number, total)
      if (section.linear) total += section.length
    }
    this.total = Math.max(1, total)
  }

  section(number: number): BookSection | null {
    return this.sections.find(section => section.number === number) ?? null
  }

  /** The sections that turning leads through. A section that only a link leads to stands alone. */
  spreads(shown: 1 | 2): Spread[] {
    const linear = this.sections.filter(section => section.linear)

    return shown === 1 ? linear.map(section => [section]) : pairs(linear, this.rightToLeft)
  }

  /** The section that turning leads to from another one, or null at the end of the book. */
  beside(number: number, step: 1 | -1): BookSection | null {
    const linear = this.sections.filter(section => section.linear)

    return (step === 1
      ? linear.find(section => section.number > number)
      : linear.findLast(section => section.number < number)) ?? null
  }

  shareOf({ section: number, character }: Place): number {
    const section = this.section(number)
    if (!section) return 0
    const inside = section.linear ? Math.min(character, section.length) : 0

    return ((this.before.get(number) ?? 0) + inside) / this.total
  }

  placeAt(share: number): Place {
    const characters = Math.max(0, Math.min(share, 1)) * this.total
    const linear = this.sections.filter(section => section.linear)
    const section = share > 0
      ? linear.findLast(({ number }) => (this.before.get(number) ?? 0) <= characters) ?? this.sections[0]
      : linear[0] ?? this.sections[0]
    const inside = Math.floor(characters - (this.before.get(section.number) ?? 0))

    return { section: section.number, character: Math.min(inside, Math.max(0, section.length - 1)) }
  }

  /** The index of the chapter that a place lies in. */
  chapterAt({ section, character }: Place): number | null {
    let found: { index: number; place: Place } | null = null
    // The contents of a book need not follow the order of its text.
    for (const [index, { place }] of this.chapters.entries()) {
      if (!place || isBehind(place, { section, character })) continue
      if (!found || !isBehind(found.place, place)) found = { index, place }
    }

    return found?.index ?? null
  }

  /** The name of a section's chapter, for the frame. */
  titleOf(section: BookSection, otherwise: string): string {
    const index = this.chapterAt({ section: section.number, character: 0 })

    return index === null ? otherwise : this.chapters[index].title
  }
}
