import type { NoteParagraph, NoteRun } from './messages.ts'
import type { SectionText } from './section-text.ts'

const EPUB = 'http://www.idpf.org/2007/ops'
const XLINK = 'http://www.w3.org/1999/xlink'

/** A fragment that no publisher uses. A browser that follows a link itself then leaves the section where it is. */
const FRAGMENT = '#baander-link-'

/** What an app may hand to the browser. */
const OUTSIDE = /^(?:https?|mailto):/i

const LONGEST_NOTE = 20_000

export interface Link {
  readonly element: Element
  /** Another place of the book, or an address out of it. */
  readonly to: { readonly section: number; readonly element: string | null } | { readonly address: string }
  readonly isNote: boolean
}

function marks(element: Element, attribute: 'role' | 'type', values: readonly string[]): boolean {
  const named = attribute === 'role' ? element.getAttribute('role') : element.getAttributeNS(EPUB, 'type')

  return (named ?? '').split(/\s+/).some(value => values.includes(value))
}

const isNoteLink = (link: Element) => marks(link, 'role', ['doc-noteref']) || marks(link, 'type', ['noteref'])
const isBackLink = (link: Element) => marks(link, 'role', ['doc-backlink']) || marks(link, 'type', ['backlink'])

/** The section and element that a relative address such as `7.xhtml#n1` or `#n1` names. */
function placeIn(address: string, section: number): { section: number; element: string | null } | null {
  const parts = /^(?:(\d+)\.xhtml)?(?:#(.*))?$/s.exec(address)
  if (!parts) return null
  const [, file, fragment] = parts
  let element: string | null = fragment ?? null
  try {
    element &&= decodeURIComponent(element)
  } catch {
    // A percent sign that encodes nothing stands for itself.
  }

  return { section: file ? Number(file) : section, element: element === '' ? null : element }
}

/** The links of a section, whose addresses become fragments of the engine's own. */
export class SectionLinks {
  private readonly links: Link[] = []

  constructor(document: Document, section: number) {
    for (const element of document.querySelectorAll('a, area')) {
      const address = element.getAttribute('href') ?? element.getAttributeNS(XLINK, 'href')
      const outside = element.getAttribute('data-outside')
      const to = outside
        ? OUTSIDE.test(outside) ? { address: outside } : null
        : address === null ? null : placeIn(address, section)
      if (!to) continue
      element.removeAttributeNS(XLINK, 'href')
      element.setAttribute('href', FRAGMENT + this.links.length)
      element.setAttribute('tabindex', '-1')
      this.links.push({ element, to, isNote: isNoteLink(element) })
    }
  }

  /** The link that holds an element, if one does. */
  holding(element: Element | null): Link | null {
    const holder = element?.closest('a, area')

    return holder ? this.named(holder.getAttribute('href') ?? '') : null
  }

  /** The link that holds a part of some words. */
  over(text: SectionText, start: number, end: number): Link | null {
    for (const { node } of text.leavesOf(start, end)) {
      const link = this.holding(node.parentElement)
      if (link) return link
    }

    return null
  }

  /** The link that an address leads to. */
  named(address: string): Link | null {
    const at = address.indexOf(FRAGMENT)

    return at === -1 ? null : this.links[Number(address.slice(at + FRAGMENT.length))] ?? null
  }
}

/** Where the text of a note stands: the element itself, or the paragraph around it when it only marks the place. */
function holderOf(target: Element): Element {
  const inline = 'a, span, sup, sub, b, i, em, strong, small'
  let holder = target
  while (holder.matches(inline) && holder.parentElement && holder.parentElement.localName !== 'body') {
    holder = holder.parentElement
  }

  return holder.localName === 'dt' && holder.nextElementSibling ? holder.nextElementSibling : holder
}

/** What a note says, as plain paragraphs, so that every app shows it in its own type. */
export function noteAt(target: Element, text: SectionText): NoteParagraph[] {
  const holder = holderOf(target)
  const start = text.placeOf(holder)
  const end = Math.min(text.endOf(holder), start + LONGEST_NOTE)
  const paragraphs: NoteRun[][] = []
  let paragraph = -1

  for (const { node, paragraph: own, text: said } of text.pieces(start, end)) {
    const parent = node.parentElement
    const link = parent?.closest('a') ?? null
    if (!parent || said === '' || (link && isBackLink(link))) continue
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
