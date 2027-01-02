/**
 * Publishers write for one reading device: boxes of a fixed height that cut larger text off, scrolling areas, columns, and
 * elements that hold on to the window. In columns such rules hide words or draw them over others, so they are changed in the
 * style sheets of a section before it is laid out. What a book looks like otherwise stays as it is.
 */

const LENGTH = /\d(?:px|r?em|ex|ch|cm|mm|in|pt|pc|q)\b/i
/** A box without a size hides its text on purpose, often for screen readers. */
const NO_SIZE = /^(?:0(?:\.0+)?[a-z]*|1px)$/i
/** Where a height is no box around text, or where a row grows with it anyway. */
const KEEPS_HEIGHT = 'img, svg, svg *, math, math *, hr, br, table, thead, tbody, tfoot, tr, td, th, col, video, canvas, object'

/** A forced break that every browser can read. The server writes it before `column`, which Firefox does not know. */
const BREAK = /^(?:always|page|left|right|recto|verso)$/

/** What a browser may not divide between two pages. */
export const SOLID = /^inline-|grid|table/

/** How the lines of justified text stand, which a look can change for the whole section. Centered lines stay as they are. */
export const JUSTIFIED = '--book-justified'

/** Rules of another window are no instances of this window's classes. */
function hasStyle(rule: CSSRule): rule is CSSStyleRule {
  return 'selectorText' in rule && 'style' in rule
}

function hasRules(rule: CSSRule): rule is CSSGroupingRule {
  return 'cssRules' in rule && 'insertRule' in rule
}

function change(style: CSSStyleDeclaration, property: string, value: string, like = property): void {
  style.setProperty(property, value, style.getPropertyPriority(like))
}

function changeStyle(style: CSSStyleDeclaration): void {
  if (style.textAlign === 'justify') change(style, 'text-align', `var(${JUSTIFIED}, justify)`)
  if (NO_SIZE.test(style.height) || NO_SIZE.test(style.width) || style.clip) return
  if (/fixed|sticky/.test(style.position)) change(style, 'position', 'static')
  if (/auto|scroll|hidden|clip/.test(style.overflow || style.overflowX + style.overflowY)) {
    change(style, 'overflow', 'visible', style.overflow ? 'overflow' : style.overflowX ? 'overflow-x' : 'overflow-y')
  }
  if (style.columnCount || style.columnWidth) change(style, 'columns', 'auto', 'column-count')
  if (/^(?:nowrap|pre)$/.test(style.whiteSpace)) {
    change(style, 'white-space', style.whiteSpace === 'pre' ? 'pre-wrap' : 'normal')
  }
  if (LENGTH.test(style.width) && !style.maxWidth) change(style, 'max-width', '100%', 'width')
  if (LENGTH.test(style.minWidth)) change(style, 'min-width', `min(100%, ${style.minWidth})`)
}

/** What makes a box of a fixed height at least as high instead, or null when the style sets no such height. */
function freedHeight(style: CSSStyleDeclaration): string | null {
  const { height, maxHeight } = style
  if (NO_SIZE.test(height) || NO_SIZE.test(maxHeight)) return null
  const important = (property: string) => style.getPropertyPriority(property) ? ' !important' : ''
  const parts = [
    LENGTH.test(height) || height.includes('var(')
      ? `height: auto${important('height')}; min-height: ${height}${important('height')}`
      : '',
    // A box as high as the page stands on one of its own.
    height.includes('var(') ? 'break-inside: avoid' : '',
    LENGTH.test(maxHeight) || maxHeight.includes('var(') ? `max-height: none${important('max-height')}` : '',
  ].filter(part => part !== '')

  return parts.length > 0 ? parts.join('; ') : null
}

/** The paper is the reader's choice and white at first, so a book has no look of its own for a dark system. */
function changeMedia(rule: CSSRule): void {
  if (!('media' in rule)) return
  const media = rule.media as MediaList
  const changed = media.mediaText
    .replace(/\(\s*prefers-color-scheme\s*:\s*dark\s*\)/gi, '(max-width: 0px)')
    .replace(/\(\s*prefers-color-scheme\s*:\s*light\s*\)/gi, '(min-width: 0px)')
  if (changed !== media.mediaText) media.mediaText = changed
}

/** What the rules of a section do that has to be looked after at each layout. */
export interface Traits {
  /** A rule makes boxes that a browser may not divide between two pages. */
  hasSolid: boolean
  /** A rule asks for a new page. */
  hasBreaks: boolean
  /** The selectors of what is placed beside the text at its height, such as the numbers of notes and pages. */
  readonly placed: string[]
}

function changeRules(holder: CSSStyleSheet | CSSGroupingRule, traits: Traits): void {
  for (let index = 0; index < holder.cssRules.length; index++) {
    const rule = holder.cssRules[index]
    changeMedia(rule)
    if (hasRules(rule) && rule.cssRules.length > 0) changeRules(rule, traits)
    if (!hasStyle(rule)) continue
    traits.hasSolid ||= SOLID.test(rule.style.display)
    traits.hasBreaks ||= isBreak(rule.style.breakBefore) || isBreak(rule.style.breakAfter)
    if (isPlaced(rule.style)) traits.placed.push(rule.selectorText)
    changeStyle(rule.style)
    const height = freedHeight(rule.style)
    if (!height) continue
    try {
      holder.insertRule(`:is(${rule.selectorText}):where(:not(${KEEPS_HEIGHT})) { ${height} }`, index + 1)
      index++
    } catch {
      // A selector that cannot stand in `:is()` keeps its height.
    }
  }
}

export const isBreak = (value: string) => BREAK.test(value)

function isPlaced({ position, top, bottom }: CSSStyleDeclaration): boolean {
  return position === 'absolute' && /^(?:auto)?$/.test(top) && /^(?:auto)?$/.test(bottom)
}

const CHILD_OF_BODY = /(^|[\s,(])(body(?:[.#:[][^\s>+~,]*)?)\s*>\s*/gi

/** Lets rules for the children of the body reach the same elements in a box that the body holds instead. */
export function reachInto(document: Document, box: string): void {
  const change = (holder: CSSStyleSheet | CSSGroupingRule) => {
    for (const rule of holder.cssRules) {
      if (hasRules(rule)) change(rule)
      if (!hasStyle(rule)) continue
      const selector = rule.selectorText.replace(CHILD_OF_BODY, `$1$2 > :where(${box}) > `)
      if (selector !== rule.selectorText) rule.selectorText = selector
    }
  }
  for (const sheet of document.styleSheets) {
    try {
      change(sheet)
    } catch {
      // A sheet that did not load has no rules to read.
    }
  }
}

export function freePages(document: Document): Traits {
  const traits: Traits = { hasSolid: false, hasBreaks: false, placed: [] }
  for (const sheet of document.styleSheets) {
    try {
      changeRules(sheet, traits)
    } catch {
      // A sheet that did not load has no rules to read.
    }
  }
  for (const element of document.querySelectorAll<HTMLElement>('[style]')) {
    if (!('style' in element)) continue
    changeStyle(element.style)
    traits.hasSolid ||= SOLID.test(element.style.display)
    traits.hasBreaks ||= isBreak(element.style.breakBefore) || isBreak(element.style.breakAfter)
    const height = element.matches(KEEPS_HEIGHT) ? null : freedHeight(element.style)
    if (height) element.style.cssText += `; ${height}`
  }

  return traits
}
