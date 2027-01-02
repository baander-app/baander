import type { Box, BookSection, Look } from './messages.ts'
import { distanceTo, linesOf, middleOf, moved, scaled, type Point, type Size } from './geometry.ts'
import { Fitting, put } from './fitting.ts'
import { SectionLinks, type Link } from './links.ts'
import { LINES_OF_A_SIGN, sectionStyle, WITHOUT_SIGNS, type PageKind, type PageRoom } from './look.ts'
import { freePages, reachInto } from './publisher-rules.ts'
import { SectionPictures, type SectionPicture } from './section-pictures.ts'
import { firstIndex, SectionText, type Leaf } from './section-text.ts'
import { SectionWords, type Word } from './words.ts'

const XHTML = 'http://www.w3.org/1999/xhtml'

/** A name that no rule of a publisher means. */
const TEXT_BOX = 'baander-text'

/** The gaps between the words of a line and between lines belong to the words, in CSS pixels. */
const GAP: Point = { x: 8, y: 5 }

/** How far apart the lines are looked for from a point between two of them, in CSS pixels. */
const PROBE = 6

/** From this value of each channel on, a color is light paper. */
const LIGHT = 200

/** How the text of a section is laid out. */
export type Layout =
  | { readonly kind: 'pages'; readonly room: PageRoom }
  /** One long page of this width. */
  | { readonly kind: 'strip'; readonly room: PageRoom }
  | { readonly kind: 'fixed'; readonly size: Size; readonly scale: number }

export interface Picture {
  readonly address: string
  readonly box: Box
  readonly fit: string
  readonly radius: string
}

/** A picture that is on its way or has failed. */
export interface MissingPicture {
  readonly picture: SectionPicture
  /** The place that it has on the pages. */
  readonly box: Box
  /** Whether it is all that the page shows, and no part of a text. */
  readonly isPage: boolean
}

/** One percent of the page's width and height, of which the server makes the units of the window. */
function hundredths({ width, height }: Size): Readonly<Record<string, string>> {
  return { '--book-width': `${width / 100}px`, '--book-height': `${height / 100}px` }
}

/** The rules for fonts of the page around the engine, with whole addresses, for the families that `list` names. */
function facesFor(list: string): string {
  const families = list.split(',').map(family => family.trim().replace(/^["']|["']$/g, '').toLowerCase())
  const faces: string[] = []
  for (const sheet of document.styleSheets) {
    let rules: CSSRuleList
    try {
      rules = sheet.cssRules
    } catch {
      // The sheet of another origin, which has no font for a book.
      continue
    }
    for (const rule of rules) {
      if (!(rule instanceof CSSFontFaceRule)) continue
      const family = rule.style.getPropertyValue('font-family').replace(/^["']|["']$/g, '').toLowerCase()
      if (!families.includes(family)) continue
      faces.push(rule.cssText.replace(/url\((["']?)(.*?)\1\)/g, (_, _quote, address: string) => (
        `url(${JSON.stringify(new URL(address, sheet.href ?? document.baseURI).href)})`
      )))
    }
  }

  return faces.join('\n')
}

/** The document of a section in its frame: its text, its layout, and the way between places and points. */
export class SectionDocument {
  readonly text: SectionText
  readonly words: SectionWords
  readonly links: SectionLinks
  readonly pictures: SectionPictures
  readonly isVertical: boolean
  /** Whether the next page lies at the left, as in every section of a book from right to left, whatever its language. */
  readonly turnsLeft: boolean
  layout: Layout | null = null
  /** The number of pages, or 1 in one long page. */
  pages = 1
  private readonly document: Document
  private readonly section: BookSection
  private readonly view: Window
  private readonly root: HTMLElement
  private readonly body: HTMLElement
  private readonly style: HTMLStyleElement
  /** Lets the document scroll to the end of its last page. */
  private readonly reach: HTMLElement
  /** What the publisher sets for the text, before the engine sets it for the pages. */
  private readonly writing: { mode: string; direction: string }
  private readonly fitting: Fitting

  constructor(document: Document, section: BookSection, language: string | null, rightToLeft: boolean, onPicture: () => void) {
    this.document = document
    this.section = section
    this.view = document.defaultView as Window
    this.root = document.documentElement
    this.body = document.body
    this.text = new SectionText(this.body)
    this.words = new SectionWords(this.text, this.body.closest('[lang]')?.getAttribute('lang') || language)
    this.links = new SectionLinks(document, section.number)
    this.pictures = new SectionPictures(document, onPicture)
    this.reach = document.createElementNS(XHTML, 'div') as HTMLElement
    this.style = document.createElementNS(XHTML, 'style') as HTMLStyleElement
    const { writingMode, direction } = this.view.getComputedStyle(this.body)
    this.writing = { mode: writingMode, direction }
    this.isVertical = section.fixedSize === null && writingMode !== 'horizontal-tb'
    this.turnsLeft = rightToLeft && !this.isVertical && section.fixedSize === null
    const traits = section.fixedSize ? { hasSolid: false, hasBreaks: false, placed: [] } : freePages(document)
    if (section.fixedSize === null && !this.isVertical && this.readsLeft !== this.turnsLeft) this.keepDirection()
    this.fitting = new Fitting(document, this.body.querySelector(`:scope > ${TEXT_BOX}`) ?? this.body, this.text, traits, this.isVertical)
    if (section.fixedSize) {
      // A publisher who sets a margin sets it later in the document.
      this.style.textContent = `body { margin: 0 } ${WITHOUT_SIGNS}`
      document.head.prepend(this.style)
    } else {
      document.head.append(this.style)
    }
    put(this.reach, { position: 'absolute', top: '0', left: '0', width: '1px', height: '1px', visibility: 'hidden' })
    this.reach.setAttribute('aria-hidden', 'true')
    this.root.append(this.reach)
  }

  // Layout

  /**
   * Puts the text into a box of its own, which keeps the direction of its lines. Browsers take the direction of the columns
   * from the body, and there it has to be the one in which the book turns.
   */
  private keepDirection(): void {
    const box = this.document.createElementNS(XHTML, TEXT_BOX) as HTMLElement
    box.append(...this.body.childNodes)
    this.body.append(box)
    put(box, { 'all': 'unset', 'display': 'block', 'direction': this.writing.direction })
    reachInto(this.document, TEXT_BOX)
  }

  layPages(room: PageRoom, look: Look): void {
    const { turnsLeft } = this
    this.layout = { kind: 'pages', room }
    this.dress(room, look, `${room.page.height}px`)
    put(this.reach, { top: '0', left: '0', right: 'auto' })
    const [size, page] = this.isVertical
      ? [this.root.scrollHeight, room.page.height]
      : [this.root.scrollWidth, room.page.width]
    this.pages = Math.max(1, Math.min(Math.ceil((size - 1) / page), this.lastPage() + 1))
    const end = Math.ceil(this.pages / room.shown) * room.shown * page - 1
    const far = `${end}px`
    put(this.reach, this.isVertical ? { top: far } : turnsLeft ? { left: 'auto', right: far } : { left: far })
  }

  /** Lays the text out as one long page and answers its height. Vertical text has its pages below one another. */
  layStrip(room: PageRoom, look: Look): number {
    if (this.isVertical) {
      this.layPages(room, look)

      return this.pages * room.page.height
    }
    this.layout = { kind: 'strip', room }
    this.dress(room, look, 'auto')
    put(this.reach, { top: '0', left: '0', right: 'auto' })
    this.pages = 1

    return Math.ceil(this.root.getBoundingClientRect().height)
  }

  layFixed(size: Size, scale: number): void {
    this.layout = { kind: 'fixed', size, scale }
    this.pages = 1
    put(this.root, {
      ...hundredths(size),
      'width': `${size.width}px`,
      'height': `${size.height}px`,
      'margin': '0',
      'overflow': 'hidden',
      'scroll-behavior': 'auto',
    })
  }

  private dress(room: PageRoom, look: Look, height: string): void {
    const { page, margin, shown } = room
    const direction = this.isVertical ? this.writing.direction : this.turnsLeft ? 'rtl' : 'ltr'
    const text = { width: page.width - 2 * margin.x, height: page.height - margin.y - margin.below }
    const isPaged = height !== 'auto'
    const style = sectionStyle(look, this.isVertical ? Infinity : text.width) + (look.simple && look.simpleFont ? facesFor(look.simpleFont) : '')
    if (this.style.textContent !== style) this.style.textContent = style
    put(this.root, {
      ...hundredths(text),
      'display': 'block',
      'position': 'static',
      'float': 'none',
      'transform': 'none',
      'box-sizing': 'border-box',
      'width': `${page.width * shown}px`,
      'height': height,
      'min-width': '0',
      'max-width': 'none',
      'min-height': '0',
      'max-height': 'none',
      'margin': '0',
      'border': '0',
      'padding': this.isVertical ? `0 ${margin.x}px` : `${margin.y}px 0 ${margin.below}px`,
      'columns': 'auto',
      // A column is a whole page, and the body has the margins beside the lines in each of them. What a book places by the
      // width of the page is then measured by the page.
      'column-width': isPaged ? `${this.isVertical ? page.height : page.width}px` : 'auto',
      'column-gap': '0',
      'column-fill': 'auto',
      'column-rule': 'none',
      'overflow': 'hidden',
      'scroll-behavior': 'auto',
      'font-size': `${look.size}px`,
      '-webkit-text-size-adjust': 'none',
      'writing-mode': this.writing.mode,
      'direction': direction,
    })
    put(this.body, {
      'display': 'block',
      // What a book places beside its text, such as the number of a note, then stands on the page of that text.
      'position': 'relative',
      'inset': 'auto',
      'float': 'none',
      'transform': 'none',
      'width': 'auto',
      'height': 'auto',
      'min-width': '0',
      'max-width': 'none',
      'min-height': '0',
      'max-height': 'none',
      'margin': '0',
      'padding': this.isVertical ? `${margin.y}px 0 ${margin.below}px` : `0 ${margin.x}px`,
      'box-sizing': 'border-box',
      'columns': 'auto',
      'overflow': 'visible',
      'direction': direction,
    })
    this.fitting.fit(text, isPaged ? page.width : null, this.pictures.missing.map(({ element }) => element), look.size)
  }

  get kind(): PageKind {
    return this.isVertical ? 'vertical' : this.fitting.plate ? 'plate' : 'text'
  }

  /** The last page that shows something: empty boxes at the end would leave blank pages behind it. */
  private lastPage(): number {
    let last = 0
    let seen = 0
    for (let index = this.text.leaves.length - 1; index >= 0 && seen < 12; index--) {
      const box = this.lastBoxOf(this.text.leaves[index])
      if (!box) continue
      last = Math.max(last, this.pageOf(box))
      seen++
    }

    return last
  }

  // Places in the document. Boxes are in the coordinates of its content, which scrolling does not change.

  private get offset(): Point {
    return { x: this.view.scrollX, y: this.view.scrollY }
  }

  private rects(leaf: Leaf, start: number, end: number): Box[] {
    return [...this.text.rangeIn(leaf, start, end).getClientRects()]
      .filter(({ width, height }) => width > 0 && height > 0)
      .map(box => moved(box, this.offset))
  }

  private lastBoxOf(leaf: Leaf): Box | null {
    return this.rects(leaf, leaf.start, leaf.end).at(-1) ?? null
  }

  boxOf(character: number): Box | null {
    const leaf = this.text.leafOf(character)

    return leaf && (this.rects(leaf, character, character + 1)[0] ?? null)
  }

  /** The page of a box, from 0. In one long page every box is on page 0. */
  pageOf(box: Box): number {
    if (this.layout?.kind !== 'pages') return 0
    const { page, shown } = this.layout.room
    const { x, y } = middleOf(box)
    if (this.isVertical) return Math.floor(y / page.height)

    return Math.floor((this.turnsLeft ? page.width * shown - x : x) / page.width)
  }

  /** Whether the lines run from right to left. */
  get readsLeft(): boolean {
    return this.writing.direction === 'rtl'
  }

  /** The first character whose box `isThere`, when that is so for all behind it; null when there is none. */
  firstWhere(isThere: (box: Box) => boolean): number | null {
    const { leaves } = this.text
    // What is hidden has no box and goes with what follows it.
    const boxFrom = (index: number) => {
      for (let at = index; at < leaves.length; at++) {
        const box = this.lastBoxOf(leaves[at])
        if (box) return { at, box }
      }

      return null
    }
    let index = firstIndex(0, leaves.length, at => {
      const found = boxFrom(at)

      return found === null || isThere(found.box)
    })
    index = boxFrom(index)?.at ?? leaves.length
    if (index === leaves.length) return null
    const { start, end } = leaves[index]
    const character = firstIndex(start, end - 1, at => {
      for (let next = at; next < end; next++) {
        const box = this.boxOf(next)
        if (box) return isThere(box)
      }

      return true
    })

    return this.text.pastSpace(character)
  }

  firstOnPage(page: number): number | null {
    return page <= 0 ? 0 : this.firstWhere(box => this.pageOf(box) >= page)
  }

  /** Whether no character stands on some pages. */
  isBlank(page: number, count: number): boolean {
    const first = this.firstOnPage(page)

    return first === null || first === this.firstOnPage(page + count)
  }

  /** The page that shows a character. What is hidden stands on the page of what follows it. */
  pageAt(character: number): number {
    const box = this.boxNear(character)

    return box ? Math.min(this.pageOf(box), this.pages - 1) : character > 0 ? this.pages - 1 : 0
  }

  /** The box of a character, or of the next one that is not hidden. */
  boxNear(character: number): Box | null {
    const own = this.boxOf(character)
    if (own) return own
    const from = this.text.leafOf(character)
    if (!from) return null
    for (let next = character + 1; next < from.end; next++) {
      const box = this.boxOf(next)
      if (box) return box
    }
    for (const leaf of this.text.leavesOf(from.end, this.text.length)) {
      const [box] = this.rects(leaf, leaf.start, leaf.end)
      if (box) return box
    }

    return null
  }

  /** A box for each line of a passage. */
  linesOf(start: number, end: number): Box[] {
    const boxes = this.text.leavesOf(start, end).flatMap(leaf => (
      this.rects(leaf, Math.max(start, leaf.start), Math.min(end, leaf.end))
    ))

    return linesOf(boxes, this.isVertical, box => this.pageOf(box))
  }

  // Points on the sheet, in the pixels of the window

  get scale(): number {
    return this.layout?.kind === 'fixed' ? this.layout.scale : 1
  }

  scrollTo({ x, y }: Point): void {
    this.view.scrollTo(x, y)
  }

  get scrolled(): Point {
    return this.offset
  }

  /** From the coordinates of the content to those of the sheet. */
  onSheet(box: Box): Box {
    const { x, y } = this.offset

    return scaled(moved(box, { x: -x, y: -y }), this.scale)
  }

  /** The character behind the point where a text cursor would stand. */
  characterAt({ x, y }: Point): number | null {
    const at = [x / this.scale, y / this.scale] as const
    if (this.document.caretPositionFromPoint) {
      const position = this.document.caretPositionFromPoint(...at)

      return position && this.text.characterAt(position.offsetNode, position.offset)
    }
    const range = this.document.caretRangeFromPoint(...at)

    return range && this.text.characterAt(range.startContainer, range.startOffset)
  }

  /** The word at a point, or beside it by `reach`, which a finger needs. */
  wordAt(point: Point, reach = 0): Word | null {
    const character = this.characterAt(point)
    if (character === null) return null
    const isNear = (word: Word) => this.linesOf(word.start, word.end).some(line => {
      const { x, y } = distanceTo(this.onSheet(line), point)

      return x <= Math.max(GAP.x, reach) && y <= Math.max(GAP.y, reach)
    })
    const words = [character, character - 1]
      .filter(at => at >= 0 && at < this.text.length)
      .flatMap(at => this.words.at(at) ?? [])

    return words.find(isNear) ?? null
  }

  /** The word nearest to a point in `area`, to which a selection reaches while the hand is anywhere. */
  wordNear({ x, y }: Point, area: Box): Word | null {
    const inside = {
      x: Math.max(area.left + 1, Math.min(x, area.left + area.width - 1)),
      y: Math.max(area.top + 1, Math.min(y, area.top + area.height - 1)),
    }
    const steps = (this.isVertical ? area.width : area.height) / PROBE
    for (let step = 0; step < steps; step++) {
      for (const way of step === 0 ? [0] : [-step, step]) {
        const probe = this.isVertical
          ? { x: inside.x + way * PROBE, y: inside.y }
          : { x: inside.x, y: inside.y + way * PROBE }
        const word = this.nearestInLine(probe)
        if (word) return word
      }
    }

    return null
  }

  private nearestInLine(point: Point): Word | null {
    const character = this.characterAt(point)
    if (character === null || character < 0) return null
    const candidates = [character, character - 1].flatMap(at => this.words.at(Math.max(0, at)) ?? [])
    const distances = candidates.map(word => Math.min(...this.linesOf(word.start, word.end).map(line => {
      const { x, y } = distanceTo(this.onSheet(line), point)
      const [along, across] = this.isVertical ? [y, x] : [x, y]

      return across <= PROBE ? along : Infinity
    }), Infinity))
    const nearest = Math.min(...distances)

    return nearest === Infinity ? null : candidates[distances.indexOf(nearest)]
  }

  /** The link at a point, or beside it by `reach`: the number of a note is smaller than a finger. */
  linkAt({ x, y }: Point, reach = 0): Link | null {
    const around = reach === 0 ? [[0, 0]] : [0, reach / 2, reach].flatMap(far => (
      [[0, 0], [far, 0], [-far, 0], [0, -far], [0, far], [far, -far], [-far, -far], [far, far], [-far, far]]
    ))
    for (const [aside, below] of around) {
      const element = this.document.elementFromPoint((x + aside) / this.scale, (y + below) / this.scale)
      const link = this.links.holding(element)
      if (link) return link
    }

    return null
  }

  /** The picture or the table at a point, with how much narrower than its own width a table was made. */
  partAt({ x, y }: Point): { part: 'picture' | 'table'; box: Box; shrunk: number } | null {
    const at = { x: x / this.scale, y: y / this.scale }
    const element = this.document.elementFromPoint(at.x, at.y)
    const picture = element?.closest('img, svg, video')
    const found = picture ?? element?.closest<HTMLElement>('table')
    if (!found || this.pictures.missing.some(missing => found === missing.element)) return null
    // A table that goes on over pages has a box on each of them.
    const boxes = [...found.getClientRects()]
    const own = boxes.find(box => {
      const away = distanceTo(box, at)

      return away.x === 0 && away.y === 0
    }) ?? found.getBoundingClientRect()
    const box = scaled(own, this.scale)

    return { part: picture ? 'picture' : 'table', box, shrunk: picture ? 1 : Number((found as HTMLElement).style.zoom) || 1 }
  }

  boxesOfLink({ element }: Link): Box[] {
    return [...element.getClientRects()].map(box => scaled(box, this.scale))
  }

  elementNamed(id: string): Element | null {
    return this.document.getElementById(id)
  }

  /**
   * The larger pictures in the text, with where they stand. Those in a line of text are part of it. The caller draws them
   * outside of the frame, where its walls do not reach, so only files of the book are named.
   */
  drawnPictures(size: number): Picture[] {
    return this.pictures.shown.flatMap(({ element, address }) => {
      const box = element.getBoundingClientRect()
      if (box.height < LINES_OF_A_SIGN * size || box.width === 0) return []
      const { objectFit, borderTopLeftRadius: radius, ...style } = this.view.getComputedStyle(element)
      const inner = (side: 'Left' | 'Right' | 'Top' | 'Bottom') => (
        parseFloat(style[`border${side}Width`] || '0') + parseFloat(style[`padding${side}`] || '0')
      )
      const isImage = 'naturalWidth' in element

      return [{
        address,
        box: moved({
          left: box.left + (isImage ? inner('Left') : 0),
          top: box.top + (isImage ? inner('Top') : 0),
          width: box.width - (isImage ? inner('Left') + inner('Right') : 0),
          height: box.height - (isImage ? inner('Top') + inner('Bottom') : 0),
        }, this.offset),
        fit: isImage ? objectFit : 'contain',
        radius,
      }]
    })
  }

  /** The larger pictures that are not there. For a small one in a line of text the browser shows its name. */
  missingPictures(size: number): MissingPicture[] {
    const { pictures: { missing }, layout } = this
    const page = layout?.kind === 'fixed' ? layout.size : null

    return missing.flatMap(picture => {
      const own = moved(picture.element.getBoundingClientRect(), this.offset)
      const isSeen = own.width > 0 && own.height >= LINES_OF_A_SIGN * size
      // On a page with a fixed layout a picture can have no size of its own until its file is there.
      if (!isSeen && !(page && missing.length === 1)) return []
      const box = isSeen || !page ? own : { left: 0, top: 0, ...page }
      const isPage = this.fitting.plate !== null || (page !== null && box.width * box.height > page.width * page.height / 2)

      return [{ picture, box: scaled(box, this.scale), isPage }]
    })
  }

  /** The color of the page where dark words can be read on it, and otherwise white. */
  get lightPaper(): string {
    for (const element of [this.body, this.root]) {
      const color = this.view.getComputedStyle(element).backgroundColor
      const [red, green, blue, alpha = 1] = (color.match(/[\d.]+/g) ?? []).map(Number)
      if (alpha === 1 && Math.min(red, green, blue) > LIGHT) return color
    }

    return '#fff'
  }

  /** Whether the section is one picture, and that is there. */
  get hasPlate(): boolean {
    return this.fitting.plate !== null && this.pictures.missing.length === 0
  }

  // What a screen reader does in the frame

  /** The link that the browser itself followed, whose address is then forgotten. */
  takeFollowed(): Link | null {
    const link = this.links.named(this.view.location.hash)
    if (link) this.view.history.replaceState(null, '', this.view.location.pathname + this.view.location.search)

    return link
  }

  /** Listens to presses in the document, where the browser lets a page do that in a frame without scripts. */
  listen(onPress: (link: Link) => void): void {
    this.document.addEventListener('click', event => {
      const link = this.links.holding(event.target as Element | null)
      if (!link) return
      event.preventDefault()
      onPress(link)
    })
  }

  get number(): number {
    return this.section.number
  }
}
