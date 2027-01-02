import type { SectionText } from './section-text.ts'

const EPUB = 'http://www.idpf.org/2007/ops'
const XLINK = 'http://www.w3.org/1999/xlink'

/** A fragment that no publisher uses. A browser that follows a link itself then leaves the section where it is. */
const FRAGMENT = '#baander-link-'

/** What an app may hand to the browser. */
const OUTSIDE = /^(?:https?|mailto):/i

export interface Link {
  readonly element: Element
  /** Another place of the book, or an address out of it. */
  readonly to: { readonly section: number; readonly element: string | null } | { readonly address: string }
  /** Whether the book itself marks it as the number of a note. */
  readonly isNote: boolean
}

function marks(element: Element, attribute: 'role' | 'type', values: readonly string[]): boolean {
  const named = attribute === 'role' ? element.getAttribute('role') : element.getAttributeNS(EPUB, 'type')

  return (named ?? '').split(/\s+/).some(value => values.includes(value))
}

const isNoteLink = (link: Element) => marks(link, 'role', ['doc-noteref']) || marks(link, 'type', ['noteref'])
export const isBackLink = (link: Element) => marks(link, 'role', ['doc-backlink']) || marks(link, 'type', ['backlink'])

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

  /** The links in an element. */
  within(element: Element): readonly Link[] {
    return this.links.filter(link => element.contains(link.element))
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
