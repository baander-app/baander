import { isBackLink, type Link, type SectionLinks } from './links.ts'
import type { NoteParagraph, NoteRun } from './messages.ts'
import type { SectionText } from './section-text.ts'

const LONGEST_NOTE = 20_000

/** What a link to a note shows: a number, a sign such as * or †, or one of both or a letter in brackets. */
const NUMBER = /^\d{1,4}$/
const SIGN = /^[*†‡§¶‖]{1,4}$/
const IN_BRACKETS = /^[[({]\s*(?:\d{1,4}|\p{L}|[*†‡§¶‖]{1,4})\s*[\])}]$/u

/** A note that no book marks is no longer than this, and its target stands within so many characters of its start. */
const SHORT_NOTE = 3000
const AT_START = 12
/** A way back leads this close to the number, where it does not lead into the same paragraph. */
const NEAR = 200

/** What is needed of a section to tell its notes. */
export interface NoteSection {
  readonly number: number
  readonly text: SectionText
  readonly links: SectionLinks
  elementNamed(id: string): Element | null
}

/** Whether a link stands higher than the words beside it. */
function isRaised(link: Element): boolean {
  if (link.closest('sup') || link.querySelector('sup')) return true
  const view = link.ownerDocument.defaultView
  const inline = [link, link.firstElementChild, link.parentElement].filter(element => element !== null)

  return inline.some(element => {
    const { verticalAlign = '', display = '' } = view?.getComputedStyle(element) ?? {}

    return display.startsWith('inline') && (verticalAlign === 'super' || verticalAlign === 'text-top' || parseFloat(verticalAlign) > 0)
  })
}

/** The label of a link with the brackets that stand around it in the text. */
function labelOf({ element }: Link): string {
  const label = element.textContent?.trim() ?? ''
  const before = element.previousSibling?.textContent?.trimEnd().at(-1) ?? ''
  const behind = element.nextSibling?.textContent?.trimStart().at(0) ?? ''

  return '[({'.includes(before || ' ') && '])}'.includes(behind || ' ') ? before + label + behind : label
}

/**
 * Whether a link that the book does not mark looks like the number of a note: a raised number, one in brackets, or a sign,
 * behind words of the same paragraph. The number at the start of a note, which leads back, has none before it.
 */
export function looksLikeNote(link: Link, { text }: Pick<NoteSection, 'text'>): boolean {
  if (!('section' in link.to) || link.to.element === null || isBackLink(link.element) || link.element.closest('nav')) return false
  const label = labelOf(link)
  if (!SIGN.test(label) && !IN_BRACKETS.test(label) && !(NUMBER.test(label) && isRaised(link.element))) return false
  const place = text.placeOf(link.element)

  return /\p{L}/u.test(text.slice(text.paragraphOf(place).start, place))
}

/**
 * The way back from what a link leads to, which makes a note of it: a short paragraph that begins at the target, is no
 * heading, and has a link to the number or to the words around it. Null for everything else, such as a chapter.
 */
export function wayBack(link: Link, from: NoteSection, target: Element, { text, links }: NoteSection): Element | null {
  const holder = holderOf(target)
  const heading = 'h1, h2, h3, h4, h5, h6'
  const start = text.placeOf(holder)
  const isShort = text.endOf(holder) - start <= SHORT_NOTE && text.placeOf(target) - start <= AT_START
  if (!isShort || holder.localName === 'body' || holder.closest(heading) || holder.querySelector(heading)) return null
  const number = from.text.placeOf(link.element)
  const paragraph = from.text.paragraphOf(number)
  const leadsBack = ({ to }: Link) => {
    const named = 'section' in to && to.section === from.number && to.element !== null ? from.elementNamed(to.element) : null
    if (!named) return false
    const place = from.text.placeOf(named)

    return (place >= paragraph.start && place < paragraph.end) || Math.abs(place - number) <= NEAR
  }

  return links.within(holder).find(other => other.element !== link.element && leadsBack(other))?.element ?? null
}

/** The label of a note without its brackets. */
export const noteNumber = (label: string) => label.replaceAll(/^[[({]\s*|\s*[\])}]$/g, '')

/** Where the text of a note stands: the element itself, or the paragraph around it when it only marks the place. */
function holderOf(target: Element): Element {
  const inline = 'a, span, sup, sub, b, i, em, strong, small'
  let holder = target
  while (holder.matches(inline) && holder.parentElement && holder.parentElement.localName !== 'body') {
    holder = holder.parentElement
  }

  return holder.localName === 'dt' && holder.nextElementSibling ? holder.nextElementSibling : holder
}

/**
 * What a note says, as plain paragraphs, so that every app shows it in its own type.
 *
 * @param back the link to its number, if the book does not mark that
 */
export function noteAt(target: Element, text: SectionText, back: Element | null = null): NoteParagraph[] {
  const holder = holderOf(target)
  const start = text.placeOf(holder)
  const end = Math.min(text.endOf(holder), start + LONGEST_NOTE)
  const paragraphs: NoteRun[][] = []
  let paragraph = -1

  for (const { node, paragraph: own, text: said } of text.pieces(start, end)) {
    const parent = node.parentElement
    const link = parent?.closest('a') ?? null
    if (!parent || said === '' || (link && (link === back || isBackLink(link)))) continue
    if (own !== paragraph) paragraphs.push([])
    paragraph = own
    paragraphs.at(-1)?.push({
      text: said,
      bold: parent.closest('b, strong') !== null,
      italic: parent.closest('i, em, cite') !== null,
      raised: parent.closest('sup') !== null,
    })
  }

  return paragraphs.map(trimmed).filter(runs => runs.length > 0)
}

function trimmed(runs: readonly NoteRun[]): NoteRun[] {
  return runs
    .map((run, index) => ({
      ...run,
      text: (index === 0 ? run.text.trimStart() : run.text).replace(index === runs.length - 1 ? /\s+$/ : /$^/, ''),
    }))
    .filter(({ text }) => text !== '')
}
