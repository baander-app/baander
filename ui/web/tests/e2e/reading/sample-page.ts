import type { PageWord } from '@/features/reading/components/reader/word-selection'

/** The size of a page in points. */
export type PageSize = [width: number, height: number]

const MARGIN = 40
const GAP = 24
const FONT = 9.5
const LEADING = 13.5
/** The width of a letter as a share of the size of the font. Each word is stretched to its width, so its box fits it in every browser. */
const LETTER = 0.47

/** A hyphen at the end of "klima-" divides the word: the text goes on in the next line without it. */
const PARAGRAPHS = [
  'The harbour library opens its reading room again after a winter of repairs, and the harbourmaster cuts the ribbon at noon.',
  'Ghita Nørby reads the first page aloud. She has known the house since it was a shed for nets, and she still has her old card.',
  'On the shelves by the window stands what the town has written about climate change since the great storm.',
  'The change came slowly, and the climate of the debate with it. Ove Sprogøe kept every letter to the paper in a box of tin.',
  'Now the letters lie open on the long table, beside the maps of the dikes and the plans for a higher quay.',
  'The café in the hall has coffee, rye bread and herring, and it stays open as long as somebody is reading.',
]

interface Line {
  words: string[]
  x: number
  y: number
  size: number
  letter: number
  block: number
}

const widthOf = (word: string, size: number, letter: number) => word.length * size * letter

function wrap(text: string, width: number, size: number, letter: number): string[][] {
  const lines: string[][] = [[]]
  let used = 0
  for (const word of text.split(' ')) {
    const needed = widthOf(word, size, letter) + size * letter
    if (used + needed > width) {
      lines.push([])
      used = 0
    }
    lines[lines.length - 1].push(word)
    used += needed
  }

  return lines
}

/** A headline over the page, and two columns of text below it. Every page begins with another paragraph. */
function linesOf(page: number, [width, height]: PageSize): Line[] {
  const lines: Line[] = [
    { words: 'The harbour reads again'.split(' '), x: MARGIN, y: 290, size: 30, letter: 0.5, block: 0 },
  ]
  const column = (width - 2 * MARGIN - GAP) / 2
  let [x, y] = [MARGIN, 330]
  for (let block = 1; block <= 14; block++) {
    const text = PARAGRAPHS[(page + block) % PARAGRAPHS.length]
    for (const words of wrap(text, column, FONT, LETTER)) {
      if (y > height - MARGIN) {
        if (x > MARGIN) return lines
        ;[x, y] = [MARGIN + column + GAP, 330]
      }
      lines.push({ words, x, y, size: FONT, letter: LETTER, block })
      y += LEADING
    }
    y += LEADING / 2
  }

  return lines
}

interface PlacedWord {
  text: string
  /** In points. */
  x: number
  y: number
  width: number
  size: number
  line: number
  block: number
}

function placeWords(page: number, size: PageSize): PlacedWord[] {
  return linesOf(page, size).flatMap(({ words, x, y, size: font, letter, block }, line) => {
    let at = x

    return words.map(text => {
      const width = widthOf(text, font, letter)
      const placed = { text, x: at, y, width, size: font, line, block }
      at += width + font * letter

      return placed
    })
  })
}

const plain = (word: string) => word.toLowerCase().replace(/[^\p{L}\p{N}]/gu, '')

/** The find that each word belongs to: words that begin with what was searched, or a phrase in quotation marks. */
function matchesOf(words: readonly PlacedWord[], query: string): (number | null)[] {
  const phrase = /^"(.+?)"?$/.exec(query.trim())?.[1].split(' ').map(plain)
  const matches: (number | null)[] = words.map(() => null)
  let match = 0
  words.forEach((_, index) => {
    if (phrase?.every((word, offset) => plain(words[index + offset]?.text ?? '') === word)) {
      match++
      phrase.forEach((_word, offset) => { matches[index + offset] = match })
    } else if (!phrase && query !== '' && plain(words[index].text).startsWith(plain(query))) {
      matches[index] = ++match
    }
  })

  return matches
}

/** What the server says of the words on a page. */
export function sampleWords(page: number, size: PageSize, query: string): PageWord[] {
  const placed = placeWords(page, size)
  const matches = matchesOf(placed, query)
  const share = (value: number, whole: number) => Math.round(value / whole * 10_000)

  return placed.map(({ text, x, y, width, size: font, line, block }, index) => ({
    text,
    box: [
      share(x, size[0]),
      share(y - font * 0.95, size[1]),
      share(x + width, size[0]),
      share(y + font * 0.3, size[1]),
    ],
    line,
    block,
    continues: false,
    match: matches[index],
  }))
}

/** The dark hill at the foot of the picture on every page. */
export const HILL = [34, 74, 79] as const
/** A box on it, in ten-thousandths of an upright page. */
export const ON_HILL = [2000, 2660, 4000, 2800] as const

/** A page of the invented Sample Weekly. */
export function samplePage(page: number, size: PageSize): string {
  const [width, height] = size
  const hue = (page * 47) % 360
  const words = placeWords(page, size).map(({ text, x, y, width: length, size: font }) => (
    `<text x="${x}" y="${y}" font-size="${font}" font-weight="${font > FONT ? 700 : 400}" textLength="${length}" lengthAdjust="spacingAndGlyphs">${text}</text>`
  ))

  return `<svg xmlns="http://www.w3.org/2000/svg" width="${width * 3}" height="${height * 3}" viewBox="0 0 ${width} ${height}" font-family="serif">
    <defs>
      <linearGradient id="sky" x2="0" y2="1"><stop stop-color="hsl(${hue} 60% 30%)"/><stop offset="1" stop-color="hsl(${hue} 55% 78%)"/></linearGradient>
    </defs>
    <rect width="${width}" height="${height}" fill="#fff"/>
    <rect x="40" y="40" width="${width - 80}" height="200" fill="url(#sky)"/>
    <circle cx="${width - 130}" cy="110" r="34" fill="hsl(${hue} 80% 88%)"/>
    <path d="M40 240 V190 L${width * 0.35} 150 L${width * 0.6} 200 L${width - 40} 170 V240 Z" fill="rgb(${HILL})"/>
    <text x="60" y="110" font-size="48" font-weight="700" fill="#fff">${page === 1 ? 'Sample Weekly' : `Page ${page}`}</text>
    ${words.join('')}
  </svg>`
}
