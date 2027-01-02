import tokens from '../../design-tokens/tokens/reader.json' with { type: 'json' }
import { clamp, type Size } from './geometry.ts'
import type { Look, MarkColor } from './messages.ts'
import { JUSTIFIED } from './publisher-rules.ts'
import { FAILED } from './section-pictures.ts'

/** Two pages stand side by side from this width on. */
const TWO_PAGES_FROM = 880

/** The longest line, as a multiple of the size of the text. */
const LONGEST_LINE = 38

/** Shares of a page's width and of its height, with the least and the most in CSS pixels. */
const MARGINS = {
  narrow: { aside: [0.04, 12, 28], above: [0.03, 16, 32] },
  normal: { aside: [0.08, 22, 64], above: [0.08, 28, 64] },
  wide: { aside: [0.15, 36, 130], above: [0.09, 40, 96] },
} as const

/** Beside the text of a page that can spare it, for the button of an app that turns the page: 4 px of air and 36 of button. */
const BUTTON_ROOM = { from: 440, least: 46 } as const

/** Below these widths, as multiples of the size of the text, whole words leave holes in justified lines, and very short other ones. */
const NARROW_COLUMN = 30
const NARROWEST_COLUMN = 14

/** The browser divides words where it knows the language, which each section names, and adds no character to the text. */
const HYPHENS = `
  body { hyphens: auto; -webkit-hyphens: auto }
  h1, h2, h3, h4, h5, h6, pre, code, kbd, samp { hyphens: manual; -webkit-hyphens: manual }
`

/** Words with more room between their letters are read as a whole, and lines that are stretched as well would tear apart. */
const WHOLE_WORDS = 'body, body * { hyphens: manual !important; -webkit-hyphens: manual !important }'
const LINES_FROM_START = `:root { ${JUSTIFIED}: start }`

/** The browser's sign for a broken picture gives way to a notice, and the name of the picture stays for a screen reader. */
export const WITHOUT_SIGNS = `[${FAILED}] { opacity: 0 !important }`

const LINES = { printed: null, wide: 1.75, wider: 2.1 } as const

/** Pictures below this many lines of text belong to the text, as signs and letters do. */
export const LINES_OF_A_SIGN = 3

/** The same operation as the matrix of the tokens, which the filter of an SVG would need an element for. */
export const INVERTED = 'invert(1) hue-rotate(180deg)'

export interface PageRoom {
  /** How many pages stand side by side. */
  readonly shown: 1 | 2
  readonly page: Size
  /** Beside the text, above it and below it. */
  readonly margin: { readonly x: number; readonly y: number; readonly below: number }
}

function share([part, least, most]: readonly [number, number, number], of: number): number {
  return Math.round(clamp(of * part, least, most))
}

export function pagesShown(look: Look, stage: Size): 1 | 2 {
  if (look.flow === 'scroll' || look.pages === 'one') return 1

  return look.pages === 'two' || stage.width >= TWO_PAGES_FROM ? 2 : 1
}

/** What the text of a section asks of its page. */
export type PageKind = 'text' | 'vertical' | 'plate'

/**
 * The sheet of one or two pages in the middle of the stage. The lines of vertical text run from top to bottom and need its
 * height, and a section that is one picture has the whole sheet.
 */
export function pageRoom(look: Look, stage: Size, kind: PageKind): PageRoom {
  if (kind === 'plate') {
    const { shown, page, margin } = pageRoom(look, stage, 'text')

    return { shown: 1, page: { ...page, width: page.width * shown }, margin: { ...margin, below: margin.y } }
  }
  const isVertical = kind === 'vertical'
  const shown = isVertical ? 1 : pagesShown(look, stage)
  const slot = Math.floor(stage.width / shown)
  const margins = MARGINS[look.margins]
  const aside = share(margins.aside, slot)
  const hasButtonRoom = look.margins !== 'narrow' && slot >= BUTTON_ROOM.from
  const y = share(margins.above, stage.height)
  const margin = {
    x: hasButtonRoom ? Math.max(aside, BUTTON_ROOM.least) : aside,
    y,
    below: look.flow === 'pages' ? Math.max(y, look.roomBelow ?? 0) : y,
  }
  const widest = isVertical ? stage.height * 1.5 : LONGEST_LINE * look.size
  const width = Math.max(1, Math.min(slot, Math.round(widest) + 2 * margin.x))

  return { shown, page: { width, height: Math.floor(stage.height) }, margin }
}

export const paperTint = (look: Look): string | null => (
  look.paper === 'warm' || look.paper === 'dimmed' ? tokens.paper[look.paper].multiply : null
)

const inks = (look: Look) => tokens.marks[look.paper === 'inverted' ? 'inverted' : 'light']

/** `#rrggbbaa` in its color and its opacity, which counts for all lines of a mark together. */
function apart(color: string): { color: string; opacity: number } {
  return { color: color.slice(0, 7), opacity: parseInt(color.slice(7), 16) / 255 }
}

export interface Inks {
  readonly fill: (color: MarkColor) => { color: string; opacity: number }
  readonly line: (color: MarkColor) => string
  readonly selection: { color: string; opacity: number }
  readonly find: string
  readonly cursor: string
  readonly edge: string
  /** Ink is multiplied with light paper, which keeps the words below it as dark as they are. */
  readonly blend: 'multiply' | 'normal'
}

export function inksOf(look: Look): Inks {
  const colors = inks(look)

  return {
    fill: color => apart(colors[color].fill),
    line: color => colors[color].line,
    selection: apart(colors.selection),
    find: colors.find,
    cursor: colors.cursor,
    edge: colors.edge,
    blend: look.paper === 'inverted' ? 'normal' : 'multiply',
  }
}

const SIMPLE = (font: string) => `
  :root { color: #000 !important; background: #fff !important }
  body, body :not(svg, svg *, math, math *) {
    font-family: ${font} !important;
    color: #000 !important;
    background: none !important;
    border-color: currentColor !important;
    text-shadow: none !important;
    box-shadow: none !important;
  }
  body :is(pre, code, kbd, samp, tt), body :is(pre, code) * { font-family: monospace !important }
  a[href] { text-decoration: underline !important }
`

/** Scripts that join their letters, set them without gaps or divide no words, whose text space between letters tears apart. */
const NEVER_SPACED = ['ar', 'fa', 'ur', 'ps', 'sd', 'ug', 'ckb', 'hi', 'mr', 'ne', 'sa', 'bn', 'pa', 'zh', 'ja', 'ko', 'th', 'lo', 'km', 'my']
  .map(language => `:lang(${language})`)
  .join(', ')

const SPACING = ({ letters, words }: NonNullable<Look['simpleSpacing']>) => `
  body, body :not(svg, svg *, math, math *) { letter-spacing: ${letters}em !important; word-spacing: ${words}em !important }
  body :is(pre, code, kbd, samp, tt), body :is(pre, code) *, body:is(${NEVER_SPACED}), body :is(${NEVER_SPACED}) {
    letter-spacing: normal !important;
    word-spacing: normal !important;
  }
  svg, math { letter-spacing: normal; word-spacing: normal }
`

const SPACED = (height: number) => `
  body :is(p, li, dd, dt, div, blockquote, td, th, figcaption, pre):not(:is(h1, h2, h3, h4, h5, h6) *) {
    line-height: ${height} !important;
  }
`

/**
 * What the engine adds to the styles of a section with flowing text.
 *
 * @param column how long its lines are, in CSS pixels
 */
export function sectionStyle(look: Look, column: number): string {
  const height = LINES[look.lines]
  const spacing = look.simple ? look.simpleSpacing : undefined
  const isNarrow = column < (spacing ? NARROWEST_COLUMN : NARROW_COLUMN) * look.size

  return `
    *, *::before, *::after { transition: none !important; animation: none !important }
    body { overflow-wrap: break-word }
    ${isNarrow ? HYPHENS : spacing ? WHOLE_WORDS : ''}
    img, svg:not(svg svg), video { max-width: 100% !important; max-height: calc(100 * var(--book-height)) !important; break-inside: avoid }
    img { object-fit: contain }
    ${WITHOUT_SIGNS}
    pre { white-space: pre-wrap }
    h1, h2, h3, h4, h5, h6 { break-inside: avoid; break-after: avoid }
    ${height ? SPACED(height) : ''}
    ${look.simple ? SIMPLE(look.simpleFont ?? 'system-ui, sans-serif') : ''}
    ${spacing ? SPACING(spacing) + LINES_FROM_START : ''}
  `
}
