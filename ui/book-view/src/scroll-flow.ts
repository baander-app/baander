import { animate, goalOf, TURN_MS, type Errand, type Flow, type FlowHost, type Goal, type Sight } from './flow.ts'
import { scaled } from './geometry.ts'
import { pageRoom, type PageRoom } from './look.ts'
import type { Box, BookSection, Place, PlaceCause } from './messages.ts'
import type { SectionDocument } from './section-document.ts'
import { firstIndex } from './section-text.ts'
import type { Sheet } from './sheet.ts'

/** What a turn and an arrow key move, as shares of the window. */
const TURN_STEP = 0.85
const ARROW_STEP = 0.25

/** Sections within this many windows of the sight are loaded. */
const AHEAD = 1.5

/** The place is said at most this often while the text moves. */
const SAY_EVERY_MS = 200

/** A guess at the room of a section that is not laid out: the width of a character and the height of a line, in sizes. */
const CHARACTER = 0.5
const LINE = 1.5

/** Of a section that ends within this many pixels of the upper edge nothing is in sight. A screen with a fractional scale rounds as much. */
const EDGE = 1

/** What is higher than this, in CSS pixels, is no line of text. */
const PICTURE = 160

/** Shows a book as one long page. Sections that are far away hold their place with a height that is guessed. */
export class ScrollFlow implements Flow {
  private readonly host: FlowHost
  private readonly scroller = document.createElement('div')
  private readonly strip = document.createElement('div')
  private sections: readonly BookSection[]
  private readonly heights = new Map<number, number>()
  /** Where each section begins, and the end of the last one. */
  private tops: number[] = [0]
  pending: Errand | null = null
  /** The line that stays where it is when heights change, with its height on the strip. */
  private held: { readonly place: Place; readonly top: number } | null = null
  /** The position that the engine itself has set, which is no scroll of the reader. */
  private own = 0
  /** The same before the browser rounds it, for a movement in many steps. */
  private exact = 0
  private saying: ReturnType<typeof setTimeout> | undefined
  private finishMove: (() => void) | null = null
  private readonly listening = new AbortController()
  sight: Sight | null = null
  anchor: Place | null = null

  constructor(host: FlowHost) {
    this.host = host
    this.sections = host.book.sections.filter(({ linear }) => linear)
    Object.assign(this.scroller.style, {
      position: 'absolute',
      inset: '0',
      overflowX: 'hidden',
      overflowY: 'auto',
      overflowAnchor: 'none',
      overscrollBehavior: 'contain',
      scrollbarWidth: 'none',
    })
    this.scroller.tabIndex = -1
    this.scroller.dataset.scroller = ''
    this.strip.style.position = 'relative'
    this.scroller.append(this.strip)
    this.scroller.addEventListener('scroll', () => this.onScroll(), { signal: this.listening.signal })
    host.stage.append(this.scroller)
  }

  // Layout

  private roomOf(sheet: Sheet | null): PageRoom {
    return pageRoom(this.host.look, this.host.size, sheet?.content?.kind ?? 'text')
  }

  /** A page with a fixed layout is shown whole. */
  private scaleOf({ fixedSize }: BookSection): number {
    const { width, height } = this.host.size

    return fixedSize ? Math.min(width / fixedSize.width, height / fixedSize.height) : 1
  }

  private guess(section: BookSection): number {
    if (section.fixedSize) return section.fixedSize.height * this.scaleOf(section)
    const { page, margin } = this.roomOf(null)
    const { size } = this.host.look
    const lines = section.length * CHARACTER * size / (page.width - 2 * margin.x)

    return Math.max(this.host.size.height / 2, lines * LINE * size + 2 * margin.y)
  }

  private measure(): void {
    let top = 0
    // The browser scrolls to whole pixels, so sections begin at them.
    this.tops = [0, ...this.sections.map(section => {
      top += Math.ceil(this.heights.get(section.number) ?? this.guess(section))

      return top
    })]
    this.strip.style.height = `${top}px`
  }

  private indexOf(number: number): number {
    return this.sections.findIndex(section => section.number === number)
  }

  /** The index of the section at a height of the strip. */
  private indexAt(top: number): number {
    return Math.max(0, firstIndex(0, this.sections.length, index => this.tops[index + 1] > top))
  }

  private near(): { first: number; last: number } {
    const { height } = this.host.size
    const top = this.pending ? this.tops[this.indexOf(this.pending.goal.section)] : this.scroller.scrollTop
    const last = this.sections.length - 1

    return {
      first: Math.min(last, this.indexAt(top - AHEAD * height)),
      last: Math.min(last, this.indexAt(top + (1 + AHEAD) * height)),
    }
  }

  /** Loads the sections near the sight, lays out those that are there, and lets go of all others. */
  private fill(): void {
    const { look, size } = this.host
    const { first, last } = this.near()
    const near = this.sections.slice(first, last + 1)
    this.host.keep(new Set(near.map(({ number }) => number)))
    let isLaid = false
    for (const section of near) {
      const sheet = this.host.sheet(section)
      this.load(sheet)
      const layout = JSON.stringify([look, size, sheet.state === 'ready'])
      if (sheet.laidFor !== layout) {
        sheet.laidFor = layout
        if (section.fixedSize) sheet.layFixed(section.fixedSize, this.scaleOf(section), look)
        else sheet.layStrip(this.roomOf(sheet), look)
        if (sheet.state === 'ready') {
          isLaid = true
          this.heights.set(section.number, sheet.size.height)
          this.host.onLaid(sheet)
        }
      }
    }
    if (isLaid) this.settle()
    for (const section of near) this.put(this.host.sheet(section))
  }

  load(sheet: Sheet): void {
    if (sheet.element.isConnected) return
    sheet.element.style.visibility = 'hidden'
    this.strip.append(sheet.element)
  }

  private put(sheet: Sheet): void {
    const index = this.indexOf(sheet.section.number)
    if (index === -1) return
    Object.assign(sheet.element.style, {
      left: `${Math.floor((this.host.size.width - sheet.size.width) / 2)}px`,
      top: `${this.tops[index]}px`,
      visibility: 'visible',
      transform: '',
    })
  }

  /**
   * Puts the sections where their real heights lead to, without moving the words in sight: a font or a picture that comes
   * late changes the lines above them in their own section too.
   */
  private settle(): void {
    const { pending, held } = this
    const top = Math.abs(this.scroller.scrollTop - this.own) < 1 ? this.exact : this.scroller.scrollTop
    const index = this.indexAt(top + EDGE)
    const inside = top - this.tops[index]
    this.measure()
    if (pending) return this.scrollTo(this.tops[this.indexOf(pending.goal.section)])
    const now = held && this.topOf(held.place)
    if (held && now !== null) {
      this.held = { place: held.place, top: now }
      this.scrollTo(top + now - held.top)
    } else {
      this.scrollTo(this.tops[index] + inside)
    }
  }

  /** Where the line of a character begins on the strip, or the page of vertical text. */
  private topOf({ section, character }: Place): number | null {
    const sheet = this.host.opened(section)
    const index = this.indexOf(section)
    const box = sheet?.state === 'ready' && sheet.laidFor !== null ? sheet.content?.boxNear(character) : null
    if (!sheet?.content || !box || index === -1) return null
    const { content } = sheet
    const inside = content.isVertical ? content.pageOf(box) * this.host.size.height : box.top * content.scale

    return this.tops[index] + inside
  }

  private hold(place: Place): void {
    const top = this.topOf(place)
    this.held = top === null ? null : { place, top }
  }

  private scrollTo(top: number): void {
    this.exact = top
    this.scroller.scrollTop = top
    this.own = this.scroller.scrollTop
  }

  // Movement

  go(goal: Goal, by: PlaceCause): void {
    this.finishMove?.()
    const section = this.host.book.section(goal.section)
    if (!section) return
    // A section that only a link leads to stands alone.
    const sections = section.linear ? this.host.book.sections.filter(({ linear }) => linear) : [section]
    if (sections.length !== this.sections.length || !this.sections.includes(section)) this.sections = sections
    this.pending = { goal, by }
    this.measure()
    this.scrollTo(this.tops[this.indexOf(section.number)])
    this.arrive()
  }

  private arrive(): void {
    this.fill()
    if (!this.pending) return
    const { goal, by } = this.pending
    const section = this.host.book.section(goal.section)
    if (!section) return
    const sheet = this.host.sheet(section)
    this.host.onState(sheet)
    if (!this.host.hasRoom || sheet.state !== 'ready' || !sheet.content) return
    this.pending = null
    this.anchor = { section: section.number, character: goalOf(goal, sheet) }
    const top = this.tops[this.indexOf(section.number)]
    this.scrollTo('end' in goal ? top + sheet.size.height - this.host.size.height : this.topFor(this.anchor, sheet))
    this.hold(this.anchor)
    this.fill()
    this.look(by, false)
  }

  /** Where the window begins for a character: a little above its line, or at the start of its section or page. */
  private topFor(place: Place, { content }: Sheet): number {
    const line = this.topOf(place)
    const top = this.tops[this.indexOf(place.section)]
    if (line === null || !content || place.character <= content.text.pastSpace(0)) return top

    return content.isVertical ? line : line - pageRoom(this.host.look, this.host.size, 'text').margin.y / 2
  }

  private look(by: PlaceCause, holds: boolean): void {
    this.sight = this.see()
    if (this.sight) this.hold(this.sight.start)
    if (this.sight && holds) this.anchor = this.sight.start
    this.host.onSight(by)
  }

  private onScroll(): void {
    if (Math.abs(this.scroller.scrollTop - this.own) < 1) return
    this.own = NaN
    this.pending = null
    this.fill()
    this.saying ??= setTimeout(() => {
      this.saying = undefined
      this.look('scroll', true)
      for (const sheet of this.sheets) this.host.onState(sheet)
    }, SAY_EVERY_MS)
  }

  private get isAtEnd(): boolean {
    const { scrollTop, scrollHeight, clientHeight } = this.scroller

    return scrollTop + clientHeight >= scrollHeight - 1
  }

  private moveBy(share: number, by: 'turn' | 'scroll'): void {
    this.finishMove?.()
    const step = share > 0 ? 1 : -1
    if (step === 1 ? this.isAtEnd : this.scroller.scrollTop <= 0) {
      const aside = this.beside(step)
      if (aside) return this.go(aside, 'turn')
      if (by === 'turn') this.host.onEdge(step === 1 ? 'end' : 'start')
      return
    }
    const way = share * this.host.size.height
    let done = 0
    this.exact = this.scroller.scrollTop
    const end = () => {
      this.finishMove = null
      this.fill()
      this.look(by, true)
    }
    // Step by step, because a section above can find its real height on the way.
    const paint = (part: number) => {
      this.scrollTo(this.exact + way * (part - done))
      done = part
    }
    if (this.host.isStill) {
      paint(1)
      end()
    } else {
      this.finishMove = animate(TURN_MS, paint, end)
    }
  }

  /** The way on from a section that stands alone. */
  private beside(step: 1 | -1): Goal | null {
    const [section] = this.sections
    if (section.linear) return null
    const next = this.host.book.beside(section.number, step)

    return next ? step === 1 ? { section: next.number, character: 0 } : { section: next.number, end: true } : null
  }

  turn(step: 1 | -1): void {
    this.moveBy(step * TURN_STEP, 'turn')
  }

  nudge(step: 1 | -1): boolean {
    this.moveBy(step * ARROW_STEP, 'scroll')

    return true
  }

  drag(): void {}

  release(): void {}

  // What is in sight

  get sheets(): readonly Sheet[] {
    const top = this.scroller.scrollTop
    const first = this.indexAt(top + EDGE)
    const last = this.indexAt(top + this.host.size.height - 1)

    return this.sections.slice(first, last + 1).map(section => this.host.sheet(section))
  }

  private see(): Sight | null {
    const top = this.scroller.scrollTop
    const bottom = top + this.host.size.height
    const seen = this.sheets.filter(({ state }) => state === 'ready')
    const starts = seen.flatMap(sheet => {
      const { content, section: { number: section } } = sheet
      const from = (top - this.tops[this.indexOf(section)]) / (content?.scale ?? 1)
      const character = content && this.startIn(content, from)

      return character === null ? [] : [{ section, character }]
    })
    const last = seen.at(-1)
    if (!last) return null
    // Of a section that has just come into sight there may be nothing but its margin.
    const ends = seen.flatMap(sheet => {
      const { content, section: { number: section } } = sheet
      const to = (bottom - this.tops[this.indexOf(section)]) / (content?.scale ?? 1)
      const character = content ? this.endIn(content, to) : 0

      return character > 0 ? [{ section, character }] : []
    })
    const end = ends.at(-1) ?? starts[0] ?? { section: last.section.number, character: 0 }
    const start = starts[0] ?? end
    const { page } = this.roomOf(last)
    const box = { left: Math.floor((this.host.size.width - page.width) / 2), top: 0, width: page.width, height: this.host.size.height }

    const text = seen
      .map(({ content, section: { number } }) => content?.text.spoken(
        number === start.section ? start.character : 0,
        number === end.section ? end.character : number < end.section ? content.text.length : 0,
      ) ?? '')
      .filter(said => said !== '')
      .join('\n')

    return { start, end, pages: [{ start, end, text, box }] }
  }

  /** The first character of a section that is in sight below a height of it, or null when there is none. */
  private startIn(content: SectionDocument, from: number): number | null {
    if (from <= 0) return 0
    // The lines of vertical text all begin at the top of their page, so its pages are what follows one another.
    if (content.isVertical) return content.firstOnPage(Math.ceil(from / this.host.size.height - 0.5))

    // A picture that is cut off at the top is in sight while its middle is.
    return content.firstWhere(({ top, height }) => top >= from - 1 || (height > PICTURE && top + height / 2 > from))
  }

  /** The end of what is in sight of a section above a height of it. */
  private endIn(content: SectionDocument, to: number): number {
    const next = content.isVertical
      ? content.firstOnPage(Math.floor(to / this.host.size.height + 0.5))
      : content.firstWhere(({ top, height }) => top + height > to + 1)

    return next ?? content.text.length
  }

  areasOf(sheet: Sheet): readonly Box[] {
    const top = this.scroller.scrollTop - this.tops[this.indexOf(sheet.section.number)]
    const from = Math.max(0, top)
    const to = Math.min(sheet.size.height, top + this.host.size.height)

    return [{ left: 0, top: from, width: sheet.size.width, height: Math.max(0, to - from) }]
  }

  show(sheet: Sheet, character: number): void {
    const { section: { number: section }, content } = sheet
    const index = this.indexOf(section)
    const box = sheet.laidFor === null ? null : content?.boxNear(character)
    if (!content || !box || index === -1) return this.go({ section, character }, 'turn')
    const line = scaled(box, content.scale)
    const { height } = this.host.size
    const { margin } = this.roomOf(sheet)
    const top = this.tops[index] + line.top - this.scroller.scrollTop
    const by = top < margin.y ? top - margin.y : Math.max(0, top + line.height + margin.y - height)
    if (by === 0) return
    this.scrollTo(this.scroller.scrollTop + by)
    this.fill()
    this.look('scroll', true)
  }

  // Changes

  relay(): void {
    this.heights.clear()
    const kept = this.pending ?? (this.anchor && { goal: this.anchor, by: 'layout' as const })
    if (kept) this.go(kept.goal, kept.by)
  }

  onSheet(sheet: Sheet): void {
    if (this.pending) return this.arrive()
    this.fill()
    if (!this.sheets.includes(sheet)) return
    this.look('layout', false)
    this.host.onState(sheet)
  }

  /** A screen reader moves the frames within the scrolling text, which the browser does by itself. */
  mend(): void {}

  dispose(): void {
    // An event can still be on its way, and the sheets belong to another flow by then.
    this.listening.abort()
    clearTimeout(this.saying)
    this.finishMove?.()
    this.pending = null
    this.scroller.remove()
  }
}
