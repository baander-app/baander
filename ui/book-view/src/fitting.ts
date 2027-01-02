import type { Size } from './geometry.ts'
import { LINES_OF_A_SIGN } from './look.ts'
import { isBreak, SOLID, type Traits } from './publisher-rules.ts'
import { isText, type SectionText } from './section-text.ts'

/** How often the zoom of a wide table is halved towards the best one. */
const ZOOM_ROUNDS = 4
/** A section of this many texts takes too long to be laid out for each of them. */
const MANY_LEAVES = 10_000

/** A picture that is alone in its section grows up to this multiple of its own size. */
const PLATE_GROWTH = 3

/** The place of a picture whose size nobody knows yet: as shares of the text's width and of a page, and in sizes of the text. */
const PLACE = { widest: 20, flat: 0.6, lowest: 8, highest: 0.5 } as const

/** Firefox has no break between columns that a style can ask for. */
const knowsBreaks = () => CSS.supports('break-before', 'column')

/** How far behind a heading its text is looked for, in characters. */
const NEAR_BEHIND = 200

/** What is seen of a box without words. */
const CONTENT = 'img, svg, math, hr'

type Styles = Readonly<Record<string, string>>

export function put(element: HTMLElement | SVGElement, styles: Styles): void {
  for (const [property, value] of Object.entries(styles)) element.style.setProperty(property, value, 'important')
}

/** Makes what is wider or higher than a page fit, after the columns stand. */
export class Fitting {
  /** The picture that is all of the section, if it is one. */
  readonly plate: HTMLElement | null
  private readonly view: Window & typeof globalThis
  private readonly body: HTMLElement
  /** What holds the paragraphs: the body, or the box in it that keeps the direction of the text. */
  private readonly box: Element
  private readonly images: readonly HTMLImageElement[]
  /** What a page shows as a whole. */
  private readonly pictures: readonly Element[]
  private readonly text: SectionText
  private readonly tables: readonly HTMLElement[]
  /** The boxes that a browser may not divide between two pages. */
  private readonly solid: readonly HTMLElement[]
  /** What is placed beside the text, at the height of the words that it belongs to. */
  private readonly placed: readonly HTMLElement[]
  private readonly hasManyLeaves: boolean
  private readonly isVertical: boolean
  /** The style attributes of the publisher that give way to a page, to be put back before the next layout. */
  private readonly former = new Map<HTMLElement, string | null>()
  /** The breaks that the last layout made before headings. */
  private readonly breaks: HTMLElement[] = []

  constructor(document: Document, box: Element, text: SectionText, { hasSolid, hasBreaks, placed }: Traits, isVertical: boolean) {
    this.view = document.defaultView as Window & typeof globalThis
    this.body = document.body
    this.box = box
    this.isVertical = isVertical
    this.hasManyLeaves = text.leaves.length > MANY_LEAVES
    this.images = [...document.images]
    this.pictures = [...document.querySelectorAll('img, svg:not(svg svg), video')]
    this.text = text
    this.tables = [...document.querySelectorAll('table')].filter(table => !table.parentElement?.closest('table'))
    this.solid = hasSolid
      ? [...this.body.querySelectorAll<HTMLElement>('*')].filter(element => SOLID.test(this.view.getComputedStyle(element).display))
      : [...document.querySelectorAll('table')]
    if (hasBreaks && !knowsBreaks()) this.makeBreaks()
    this.placed = placed.flatMap(selector => {
      try {
        return [...document.querySelectorAll<HTMLElement>(selector)]
      } catch {
        // A selector with a prefix of a namespace, which a document cannot look for.
        return []
      }
    })
    const [leaf, ...others] = text.leaves.filter(({ node }) => !isText(node))
    const isPlate = leaf && others.length === 0 && text.passage(0, text.length) === ''
    this.plate = isPlate ? leaf.node as HTMLElement : null
  }

  /**
   * A page break where the browser has none for columns. A box as high as a page, which may not be divided, goes to the next
   * one unless it stands at the top already, and its margin takes the text there along.
   */
  private makeBreak(): HTMLElement {
    const page = `100 * var(${this.isVertical ? '--book-width' : '--book-height'})`
    const box = this.body.ownerDocument.createElementNS(this.body.namespaceURI, 'div') as HTMLElement
    put(box, {
      'display': 'block',
      'break-inside': 'avoid',
      'block-size': `calc(${page})`,
      'margin': '0',
      'margin-block-end': `calc(-1 * ${page})`,
      'padding': '0',
      'border': '0',
    })
    box.setAttribute('aria-hidden', 'true')

    return box
  }

  /** Makes the page breaks of the publisher. */
  private makeBreaks(): void {
    for (const element of [...this.body.querySelectorAll('*')]) {
      const { breakBefore, breakAfter, display } = this.view.getComputedStyle(element)
      if (display.startsWith('table-') || display === 'inline') continue
      if (isBreak(breakBefore)) this.outermost(element, 'previousSibling')?.before(this.makeBreak())
      if (isBreak(breakAfter)) this.outermost(element, 'nextSibling')?.after(this.makeBreak())
    }
  }

  /**
   * The largest box that begins, or ends, with an element. A break before a chapter's heading is one before the chapter, whose
   * own space would otherwise stay on the page before. Null when nothing of the section stands on that side.
   */
  private outermost(element: Element, side: 'previousSibling' | 'nextSibling'): Element | null {
    const hasContent = (node: Node) => (node.textContent ?? '').trim() !== ''
      || (node instanceof this.view.Element && (node.matches(CONTENT) || node.querySelector(CONTENT) !== null))
    let box = element
    for (;;) {
      for (let node = box[side]; node; node = node[side]) if (hasContent(node)) return box
      if (!box.parentElement || box.parentElement === this.body) return null
      box = box.parentElement
    }
  }

  /**
   * @param room of the text on a page
   * @param page the width of a page, or null where the text is not divided
   * @param missing the pictures that are on their way or have failed
   * @param size of the text
   */
  fit(room: Size, page: number | null, missing: readonly Element[], size: number): void {
    this.restore()
    this.fitPlate(room, missing)
    this.fitPictures()
    this.keepPlaces(room, missing, size)
    this.fitTables(this.isVertical ? room.height : room.width)
    if (page === null) return
    if (!this.isVertical) {
      this.openTallBoxes(room.height)
      this.placeBesideText(page)
      this.keepHeadings(page)
    }
    this.keepWhole()
  }

  /**
   * WebKit keeps a picture on one page, and the lines of a table that goes on over pages, when it lays a section out for the
   * first time. When it does so again, for another size or window, it can leave the first lines of the picture on the page
   * before, and a line of the table in the margin below it. Then the section is laid out from the start.
   */
  private keepWhole(): void {
    if (![...this.pictures, ...this.tables].some(element => element.getClientRects().length > 1)) return
    const style = this.body.getAttribute('style')
    put(this.body, { display: 'none' })
    this.body.getBoundingClientRect()
    if (style === null) this.body.removeAttribute('style')
    else this.body.setAttribute('style', style)
  }

  /**
   * Keeps headings on the page of their text, which Chromium does by itself. Some that follow one another go to the next
   * page together. A title that has a page for itself stays, and so does a heading before a picture or a box that needs a
   * whole one.
   */
  private keepHeadings(page: number): void {
    const headings = [...this.body.querySelectorAll<HTMLElement>('h1, h2, h3, h4, h5, h6')]
    const pageOf = ({ left, width }: DOMRect) => Math.floor((left + this.view.scrollX + width / 2) / page)
    const stands = (heading: HTMLElement) => {
      const [own, next] = [[...heading.getClientRects()].at(-1), this.boxBehind(heading)]

      return !own || own.height === 0 || next === null || pageOf(own) === pageOf(next)
    }
    const follows = (index: number) => index > 0
      && this.text.slice(this.text.endOf(headings[index - 1]), this.text.placeOf(headings[index])).trim() === ''
    headings.forEach((heading, index) => {
      if (stands(heading)) return
      let first = index
      while (follows(first)) first--
      const box = this.outermost(headings[first], 'previousSibling')
      if (!(box instanceof this.view.HTMLElement)) return
      const takeBack = this.breakBefore(box)
      if (!stands(heading)) takeBack()
    })
  }

  /** Lets a box begin a page until the next layout, and answers how to take that back. */
  private breakBefore(box: HTMLElement): () => void {
    if (!knowsBreaks()) {
      const made = this.makeBreak()
      box.before(made)
      this.breaks.push(made)

      return () => made.remove()
    }
    const before = [box.style.getPropertyValue('break-before'), box.style.getPropertyPriority('break-before')] as const
    this.lend(box, { 'break-before': 'column' })

    return () => box.style.setProperty('break-before', ...before)
  }

  /** The first box of what follows an element. */
  private boxBehind(element: Element): DOMRect | null {
    const end = this.text.endOf(element)
    for (const leaf of this.text.leavesOf(end, end + NEAR_BEHIND)) {
      const box = [...this.text.rangeIn(leaf, leaf.start, leaf.end).getClientRects()].find(({ width, height }) => width > 0 && height > 0)
      if (box) return box
    }

    return null
  }

  private restore(): void {
    for (const [element, style] of this.former) {
      if (style === null) element.removeAttribute('style')
      else element.setAttribute('style', style)
    }
    this.former.clear()
    this.breaks.splice(0).forEach(made => made.remove())
  }

  private lend(element: HTMLElement, styles: Styles): void {
    if (!this.former.has(element)) this.former.set(element, element.getAttribute('style'))
    put(element, styles)
  }

  /** The picture of a plate fills the page, whatever boxes stand around it. What these draw would stand beside it as a frame. */
  private fitPlate(room: Size, missing: readonly Element[]): void {
    const picture = this.plate
    const own = picture && (this.ownSize(picture) ?? (missing.includes(picture) ? room : null))
    if (!picture || !own) return
    const scale = Math.min(room.width / own.width, room.height / own.height, PLATE_GROWTH)
    for (let holder = picture.parentElement; holder && holder !== this.body; holder = holder.parentElement) {
      this.lend(holder, {
        'display': 'block',
        'position': 'static',
        'float': 'none',
        'width': 'auto',
        'height': 'auto',
        'min-height': '0',
        'max-width': 'none',
        'margin': '0',
        'padding': '0',
        'border': '0',
        'background': 'none',
        'box-shadow': 'none',
        'transform': 'none',
      })
    }
    const height = own.height * scale
    this.lend(picture, {
      'display': 'block',
      'position': 'static',
      'float': 'none',
      'box-sizing': 'border-box',
      'width': `${Math.floor(own.width * scale)}px`,
      'height': `${Math.floor(height)}px`,
      'margin': `${Math.floor((room.height - height) / 2)}px auto 0`,
      'padding': '0',
    })
  }

  private ownSize(picture: Element): Size | null {
    if ('naturalWidth' in picture) {
      const { naturalWidth, naturalHeight } = picture as HTMLImageElement

      return naturalWidth > 0 && naturalHeight > 0 ? { width: naturalWidth, height: naturalHeight } : null
    }
    const box = (picture as SVGSVGElement).viewBox?.baseVal

    return box && box.width > 0 && box.height > 0 ? { width: box.width, height: box.height } : null
  }

  /** A picture that the page makes narrower keeps its proportions, also where its height is set. */
  private fitPictures(): void {
    if (this.plate) return
    const flattened = this.images.filter(({ naturalWidth, naturalHeight, clientWidth, clientHeight }) => (
      naturalWidth > 0 && clientHeight > 0 && clientWidth / clientHeight < naturalWidth / naturalHeight * 0.98
    ))
    for (const image of flattened) this.lend(image, { height: 'auto' })
  }

  /** Gives a picture that is not there the place that it will have, so that the words below it stay where they are. */
  private keepPlaces(room: Size, missing: readonly Element[], size: number): void {
    if (this.plate) return
    const places = this.images.filter(image => missing.includes(image)).map(image => ({ image, set: this.setSize(image) }))
    for (const { image, set } of places) {
      const isKnown = set.width > 0 && set.height > 0
      // A sign in a line of text, for which the browser shows its name.
      if (set.height > 0 ? !isKnown || set.height < LINES_OF_A_SIGN * size : !this.standsAlone(image)) continue
      const width = set.width || Math.min(room.width, PLACE.widest * size)
      const height = set.height || Math.max(PLACE.lowest * size, Math.min(width * PLACE.flat, room.height * PLACE.highest))
      this.lend(image, { display: isKnown ? 'inline-block' : 'block', width: `${width}px`, height: `${height}px`, ...(isKnown ? {} : { 'margin-inline': 'auto' }) })
    }
  }

  /** The size that the publisher sets for a picture, or 0 where it follows from the file. Browsers measure its name instead once it has failed. */
  private setSize(image: HTMLImageElement): Size {
    // A copy of the whole element would begin to load the file.
    const twin = image.ownerDocument.createElementNS(image.namespaceURI, 'img') as HTMLImageElement
    for (const { namespaceURI, name, value } of image.attributes) {
      if (!['src', 'srcset', 'alt', 'id'].includes(name)) twin.setAttributeNS(namespaceURI, name, value)
    }
    twin.style.setProperty('display', 'inline-block', 'important')
    image.after(twin)
    const { width, height } = twin.getBoundingClientRect()
    twin.remove()

    return { width, height }
  }

  /** Whether no words stand in the same paragraph. */
  private standsAlone(image: HTMLImageElement): boolean {
    const { start, end } = this.text.paragraphOf(this.text.placeOf(image))

    return this.text.passage(start, end) === ''
  }

  /** Makes tables smaller that are wider than the page. Browsers reckon their width anew at each zoom, so it is tried. */
  private fitTables(room: number): void {
    // A table that goes on over pages has a box on each of them.
    const widthOf = (table: HTMLElement) => Math.max(1, ...[...table.getClientRects()].map(({ width, height }) => (
      this.isVertical ? height : width
    )))
    const zoomTo = (table: HTMLElement, zoom: number) => this.lend(table, { zoom: String(zoom) })
    const rounds = this.hasManyLeaves ? 0 : ZOOM_ROUNDS

    let open = this.tables
      .map(table => ({ table, low: room / widthOf(table), high: 1 }))
      .filter(({ low }) => low < 0.999)
    open.forEach(({ table, low }) => zoomTo(table, low))
    open = open.filter(({ table }) => widthOf(table) < room * 0.95)
    for (let round = 0; round < rounds && open.length > 0; round++) {
      open.forEach(({ table, low, high }) => zoomTo(table, (low + high) / 2))
      open = open.map(({ table, low, high }) => widthOf(table) <= room + 1
        ? { table, low: (low + high) / 2, high }
        : { table, low, high: (low + high) / 2 })
    }
    open.forEach(({ table, low }) => zoomTo(table, low))
  }

  /**
   * Opens boxes that are higher than a page and stand on one all the same, where their end would be cut off. No browser
   * divides an `inline-block`, and Firefox divides no table and no grid either.
   */
  private openTallBoxes(height: number): void {
    const isTall = (element: HTMLElement) => [...element.getClientRects()].some(box => box.height > height + 1)
    for (const element of this.solid.filter(isTall)) {
      const { display } = this.view.getComputedStyle(element)
      if (display === 'table') this.openTable(element)
      else if (/^inline-|grid|table-cell/.test(display)) this.lend(element, { display: 'block', width: 'auto' })
    }
  }

  /**
   * Ties what stands beside the text to the paragraph that it belongs to. Firefox reckons its height from the start of the
   * section and forgets the space that is left at the end of each page, so it would slip further with each of them.
   */
  private placeBesideText(page: number): void {
    const { scrollX } = this.view
    const ties = this.placed.flatMap(element => {
      let holder = element.parentElement
      while (holder && this.view.getComputedStyle(holder).display.startsWith('inline')) holder = holder.parentElement
      if (!holder || holder === this.box || element.offsetParent !== this.body) return []
      const { position, left } = this.view.getComputedStyle(element)
      const [box] = holder.getClientRects()
      const aside = parseFloat(left)
      // What is left of the page is there for screen readers alone.
      if (position !== 'absolute' || !box || !(aside >= 0)) return []
      const inside = (((box.left + scrollX) % page) + page) % page + holder.clientLeft

      return [{ element, holder, left: aside - inside }]
    })
    if (ties.length === 0) return
    for (const { element, holder, left } of ties) {
      this.lend(holder, { position: 'relative' })
      this.lend(element, { left: `${left}px`, right: 'auto', position: 'static' })
    }
    // Firefox measures an element by its former holder until it has been in the text once.
    this.body.getBoundingClientRect()
    for (const { element } of ties) this.lend(element, { position: 'absolute' })
  }

  /** Makes a table of rows that keep the widths of their cells, since a browser divides the space between those. */
  private openTable(table: HTMLElement): void {
    const zoom = Number(table.style.zoom) || 1
    const displayOf = (element: Element) => this.view.getComputedStyle(element).display
    const groups: HTMLElement[] = [table]
    const rows: { row: HTMLElement; cells: { cell: HTMLElement; width: number; before: number }[] }[] = []
    const visit = (holder: Element) => {
      for (const child of holder.children as HTMLCollectionOf<HTMLElement>) {
        const display = displayOf(child)
        if (display === 'table-row') {
          let end = table.getBoundingClientRect().left
          const cells = ([...child.children] as HTMLElement[]).map(cell => {
            const { left, width } = cell.getBoundingClientRect()
            const before = Math.max(0, left - end)
            end = left + width

            return { cell, width: width / zoom, before: before / zoom }
          })
          rows.push({ row: child, cells })
        } else if (display.endsWith('-group')) {
          groups.push(child)
          visit(child)
        }
      }
    }
    visit(table)

    for (const group of groups) this.lend(group, { display: 'block' })
    for (const { row, cells } of rows) {
      this.lend(row, { display: cells.length === 1 ? 'block' : 'flex' })
      for (const { cell, width, before } of cells) {
        this.lend(cell, {
          'display': 'block',
          'box-sizing': 'border-box',
          'width': `${width}px`,
          'flex': `0 0 ${width}px`,
          'margin-left': `${before}px`,
        })
      }
    }
  }
}
