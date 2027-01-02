/**
 * The characters of a section, which places count. The server counts by the same rule, and
 * `tests/Fixtures/Books/character-count.json` holds both to it: the text below `body` without the readings of ruby, a run
 * of white space as one character and none at the start, and a picture as U+FFFC. Everything else is a code point each.
 */

const PICTURE = '\uFFFC'
const XHTML = 'http://www.w3.org/1999/xhtml'
const SVG = 'http://www.w3.org/2000/svg'
const MATHML = 'http://www.w3.org/1998/Math/MathML'

const SPACES = /[\t\n\f\r ]+/g
const ASTRAL = /[\u{10000}-\u{10FFFF}]/gu

/** Everything else begins a line of its own, by which words and paragraphs end. */
const INLINE = new Set([
  'a', 'abbr', 'b', 'bdi', 'bdo', 'big', 'cite', 'code', 'data', 'del', 'dfn', 'em', 'font', 'i', 'ins', 'kbd', 'label',
  'mark', 'q', 'rb', 'ruby', 's', 'samp', 'small', 'span', 'strike', 'strong', 'sub', 'sup', 'time', 'tt', 'u', 'var', 'wbr',
])

/** A text node or a picture, with the characters that it holds. */
export interface Leaf {
  readonly node: Text | Element
  readonly start: number
  readonly end: number
  /** White space at the start of the node goes on with a run that is counted already. */
  readonly afterSpace: boolean
}

export function isText(node: Node): node is Text {
  return node.nodeType === Node.TEXT_NODE || node.nodeType === Node.CDATA_SECTION_NODE
}

function isElement(node: Node): node is Element {
  return node.nodeType === Node.ELEMENT_NODE
}

function isPicture({ namespaceURI, localName }: Element): boolean {
  return namespaceURI === XHTML ? localName === 'img' : namespaceURI === SVG
    ? localName === 'svg'
    : namespaceURI === MATHML && localName === 'math'
}

function isReading({ namespaceURI, localName }: Element): boolean {
  return namespaceURI === XHTML && (localName === 'rt' || localName === 'rp')
}

/** What a picture shows, as its publisher says it. */
export function nameOf(picture: Element): string {
  const name = picture.getAttribute('alt') ?? picture.getAttribute('aria-label') ?? picture.getAttribute('alttext')
    ?? (picture.localName === 'math' ? picture.textContent : picture.querySelector('title')?.textContent)

  return (name ?? '').replace(SPACES, ' ').trim()
}

function isSpace(code: number): boolean {
  return code === 0x20 || code === 0x0A || code === 0x09 || code === 0x0D || code === 0x0C
}

/** Calls `see` with the code unit at which each counted character begins, until it answers true. */
function walk(data: string, afterSpace: boolean, see: (unit: number) => boolean): void {
  let inSpace = afterSpace
  for (let unit = 0; unit < data.length; unit++) {
    const code = data.charCodeAt(unit)
    const space = isSpace(code)
    if ((!space || !inSpace) && see(unit)) return
    inSpace = space
    if (code >= 0xD800 && code < 0xDC00 && data.charCodeAt(unit + 1) >> 10 === 0x37) unit++
  }
}

/** The first index from `low` to `high` that `isThere` holds for, when it holds for all behind it too. */
export function firstIndex(low: number, high: number, isThere: (index: number) => boolean): number {
  while (low < high) {
    const middle = (low + high) >> 1
    if (isThere(middle)) high = middle
    else low = middle + 1
  }

  return low
}

export class SectionText {
  readonly leaves: readonly Leaf[]
  /** Where a paragraph or another line begins that the book itself begins. */
  readonly breaks: readonly number[]
  readonly length: number
  private readonly text: string
  /** The characters that take two code units. */
  private readonly astral: readonly number[]

  constructor(body: Element) {
    const leaves: Leaf[] = []
    const breaks: number[] = []
    let text = ''
    let length = 0
    let afterSpace = true
    let begins = true

    const settle = (character: number) => {
      if (begins && breaks.at(-1) !== character) breaks.push(character)
      begins = false
    }
    const addText = (node: Text) => {
      const spaced = node.data.replace(SPACES, ' ')
      const counted = afterSpace && spaced.startsWith(' ') ? spaced.slice(1) : spaced
      if (counted === '') return
      const size = counted.length - (counted.match(ASTRAL)?.length ?? 0)
      if (counted !== ' ') settle(length + (counted.startsWith(' ') ? 1 : 0))
      leaves.push({ node, start: length, end: length + size, afterSpace })
      text += counted
      length += size
      afterSpace = counted.endsWith(' ')
    }
    const addPicture = (node: Element) => {
      settle(length)
      leaves.push({ node, start: length, end: length + 1, afterSpace: false })
      text += PICTURE
      length++
      afterSpace = false
    }

    let node: Node | null = body.firstChild
    while (node) {
      let goesInside = false
      if (isText(node)) {
        addText(node)
      } else if (isElement(node)) {
        if (isPicture(node)) addPicture(node)
        else if (!isReading(node)) {
          if (!INLINE.has(node.localName)) begins = true
          goesInside = node.firstChild !== null
        }
      }
      if (goesInside) {
        node = node.firstChild
        continue
      }
      while (node && !node.nextSibling) {
        node = node.parentNode === body ? null : node.parentNode
        if (node && !INLINE.has((node as Element).localName)) begins = true
      }
      node = node?.nextSibling ?? null
    }

    this.leaves = leaves
    this.breaks = breaks
    this.text = text
    this.length = length
    this.astral = length === text.length ? [] : [...text].flatMap((character, index) => character.length > 1 ? [index] : [])
  }

  slice(start: number, end: number): string {
    return this.text.slice(this.unitAt(start), this.unitAt(end))
  }

  /** The code unit in `slice(0, …)` at which a character begins. */
  private unitAt(character: number): number {
    const inside = Math.max(0, Math.min(character, this.length))

    return inside + firstIndex(0, this.astral.length, index => this.astral[index] >= inside)
  }

  /** The leaf that holds a character. */
  leafOf(character: number): Leaf | null {
    const index = firstIndex(0, this.leaves.length, leaf => this.leaves[leaf].end > character)

    return this.leaves[index] ?? null
  }

  /** The leaves that hold a part of a passage. */
  leavesOf(start: number, end: number): readonly Leaf[] {
    const first = firstIndex(0, this.leaves.length, leaf => this.leaves[leaf].end > start)
    const last = firstIndex(first, this.leaves.length, leaf => this.leaves[leaf].start >= end)

    return this.leaves.slice(first, last)
  }

  /** The part of a leaf's node that holds the characters from `start` to `end`. */
  rangeIn(leaf: Leaf, start: number, end: number): Range {
    const { node } = leaf
    const range = node.ownerDocument.createRange()
    if (!isText(node)) {
      range.selectNode(node)
      return range
    }

    range.setStart(node, start <= leaf.start ? this.firstUnit(leaf) : this.unitIn(leaf, start))
    range.setEnd(node, end >= leaf.end ? node.data.length : this.unitIn(leaf, end))

    return range
  }

  private firstUnit(leaf: Leaf): number {
    return this.unitIn(leaf, leaf.start)
  }

  private unitIn(leaf: Leaf, character: number): number {
    const { data } = leaf.node as Text
    let found = data.length
    let count = leaf.start
    walk(data, leaf.afterSpace, unit => {
      if (count++ < character) return false
      found = unit
      return true
    })

    return found
  }

  /** The character at a point in the document, as `caretPositionFromPoint` gives it: the one that stands behind it. */
  characterAt(node: Node, offset: number): number {
    if (!isText(node)) {
      const child = node.childNodes[offset]
      return child ? this.leavesFrom(child)?.start ?? this.length : this.endOf(node)
    }
    const leaf = this.leaves[this.indexOfLeaf(node)]
    if (leaf?.node !== node) return leaf?.start ?? this.length

    let count = leaf.start
    walk(node.data, leaf.afterSpace, unit => {
      if (unit >= offset) return true
      count++
      return false
    })

    return count
  }

  /** The first leaf that is `node`, lies in it or follows it. */
  private leavesFrom(node: Node): Leaf | null {
    return this.leaves[this.indexOfLeaf(node)] ?? null
  }

  private indexOfLeaf(node: Node): number {
    return firstIndex(0, this.leaves.length, index => {
      const other = this.leaves[index].node

      return other === node || (node.compareDocumentPosition(other) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0
    })
  }

  /** The end of what an element holds. */
  endOf(element: Node): number {
    const index = firstIndex(0, this.leaves.length, leaf => {
      const { node } = this.leaves[leaf]
      const position = element.compareDocumentPosition(node)

      return node !== element
        && (position & Node.DOCUMENT_POSITION_FOLLOWING) !== 0
        && (position & Node.DOCUMENT_POSITION_CONTAINED_BY) === 0
    })

    return index === 0 ? 0 : this.leaves[index - 1].end
  }

  /** The first character of an element that is no white space, or the last one of the section. */
  placeOf(element: Element): number {
    const from = this.leavesFrom(element)?.start ?? this.length

    return from >= this.length ? Math.max(0, this.length - 1) : this.pastSpace(from)
  }

  /** The first character from `from` on that is no white space. */
  pastSpace(from: number): number {
    let character = from
    while (character < this.length && this.slice(character, character + 1) === ' ') character++

    return character < this.length ? character : Math.max(0, this.length - 1)
  }

  /** The start and end of the paragraph that holds a character. */
  paragraphOf(character: number): { start: number; end: number } {
    const next = firstIndex(0, this.breaks.length, index => this.breaks[index] > character)

    return { start: this.breaks[next - 1] ?? 0, end: this.breaks[next] ?? this.length }
  }

  /** The parts of a passage that stand in one node and one paragraph. A picture has the words that name it. */
  * pieces(start: number, end: number): Generator<{ node: Text | Element; paragraph: number; text: string }> {
    for (const leaf of this.leavesOf(start, end)) {
      for (let from = Math.max(leaf.start, start); from < Math.min(leaf.end, end);) {
        const paragraph = this.paragraphOf(from)
        const to = Math.min(paragraph.end, leaf.end, end)
        const text = isText(leaf.node) ? this.slice(from, to) : nameOf(leaf.node)
        yield { node: leaf.node, paragraph: paragraph.start, text }
        from = to
      }
    }
  }

  /** A passage as it is read aloud, with a new line for each paragraph and with the names of pictures. */
  spoken(start: number, end: number): string {
    const paragraphs = new Map<number, string>()
    for (const { paragraph, text } of this.pieces(start, end)) {
      paragraphs.set(paragraph, (paragraphs.get(paragraph) ?? '') + text)
    }

    return [...paragraphs.values()].map(text => text.trim()).filter(text => text !== '').join('\n')
  }

  /** A passage as one copies it, with a new line for each paragraph and without pictures. */
  passage(start: number, end: number): string {
    const parts: string[] = []
    for (let from = start; from < end;) {
      const to = Math.min(this.paragraphOf(from).end, end)
      parts.push(this.slice(from, to).replaceAll(PICTURE, '').trim())
      from = Math.max(to, from + 1)
    }

    return parts.filter(part => part !== '').join('\n')
  }
}
