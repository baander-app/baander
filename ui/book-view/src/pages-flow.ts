import type { Spread } from './book.ts'
import { animate, goalOf, TURN_MS, type Errand, type Flow, type FlowHost, type Goal, type Sight } from './flow.ts'
import type { Size } from './geometry.ts'
import { pageRoom, pagesShown, type PageRoom } from './look.ts'
import type { Box, Place, PlaceCause, ShownPage } from './messages.ts'
import type { Sheet } from './sheet.ts'

/** A spread and the first of its pages that are shown. */
interface Stop {
  readonly spread: Spread
  readonly page: number
}

/** What a finger moves beyond the last page follows it by this share. */
const BEYOND = 0.25

/** Shows a book page by page. The sections before and after the one in sight are laid out ahead. */
export class PagesFlow implements Flow {
  private readonly host: FlowHost
  /** Cuts the pages off at the edges of their sheet, also while they move. */
  private readonly window = document.createElement('div')
  private spreads: readonly Spread[] = []
  private stop: Stop | null = null
  /** Where to go once its section is there. */
  pending: Errand | null = null
  /** A turn that was asked for while the section was on its way. */
  private waiting: 1 | -1 | null = null
  /** The pages before and after those in sight, as long as neither these nor a layout change. */
  private readonly beside = new Map<1 | -1, Stop | null>()
  private finishMove: (() => void) | null = null
  private dragged = 0
  private preparing: ReturnType<typeof setTimeout> | undefined
  sight: Sight | null = null
  anchor: Place | null = null

  constructor(host: FlowHost) {
    this.host = host
    Object.assign(this.window.style, { position: 'absolute', top: '0', bottom: '0', overflow: 'hidden' })
    host.stage.append(this.window)
    this.spreads = host.book.spreads(pagesShown(host.look, host.size))
  }

  get sheets(): readonly Sheet[] {
    const sheets = this.stop ? this.sheetsOf(this.stop.spread) : []

    return this.host.book.rightToLeft ? sheets.toReversed() : sheets
  }

  private sheetsOf(spread: Spread): Sheet[] {
    return spread.map(section => this.host.sheet(section))
  }

  // Layout

  /** The room of a section's pages. The pages of vertical text are known when it is there. */
  private roomOf(sheet: Sheet): PageRoom {
    return pageRoom(this.host.look, this.host.size, sheet.content?.kind ?? 'text')
  }

  /** Puts the sheets of a spread into the window and lays them out, unless that is done already. */
  private prepare(spread: Spread): Sheet[] {
    const { look, size } = this.host
    const sheets = this.sheetsOf(spread)
    const fixed = spread.flatMap(({ fixedSize }) => fixedSize ? [fixedSize] : [])
    const height = this.fixedHeight(fixed)
    sheets.forEach((sheet, index) => {
      this.load(sheet)
      const layout = JSON.stringify([look, size, height, sheet.state === 'ready'])
      if (sheet.laidFor === layout) return
      sheet.laidFor = layout
      const own = fixed[index]
      if (own) sheet.layFixed(own, height / own.height, look)
      else sheet.layPages(this.roomOf(sheet), look)
      if (sheet.state === 'ready') this.host.onLaid(sheet)
    })

    return sheets
  }

  /** A frame loads as soon as it stands in the page, and again when it is moved to another place in it. */
  load(sheet: Sheet): void {
    if (sheet.element.isConnected) return
    sheet.element.style.visibility = 'hidden'
    this.window.append(sheet.element)
  }

  /** The height of a fixed page beside its partner, so that both are whole and equally high. */
  private fixedHeight(pages: readonly Size[]): number {
    const { width, height } = this.host.size
    const breadth = pages.reduce((sum, page) => sum + page.width / page.height, 0)

    return breadth === 0 ? height : Math.min(height, width / breadth)
  }

  /** How many pages of a spread are shown at once, and how many it has. */
  private countOf(spread: Spread): { shown: number; pages: number } {
    const [sheet] = this.sheetsOf(spread)
    if (spread[0].fixedSize || sheet.state !== 'ready') return { shown: 1, pages: 1 }

    return { shown: this.roomOf(sheet).shown, pages: sheet.content?.pages ?? 1 }
  }

  // Movement

  go(goal: Goal, by: PlaceCause): void {
    const spread = this.spreadOf(goal.section)
    if (!spread) return
    this.finishMove?.()
    this.pending = { goal, by }
    this.waiting = null
    this.stop = { spread, page: 0 }
    this.beside.clear()
    this.arrive()
  }

  /** A section that only a link leads to has a spread of its own. */
  private spreadOf(number: number): Spread | null {
    const section = this.host.book.section(number)

    return this.spreads.find(spread => spread.some(other => other.number === number)) ?? (section && [section])
  }

  /** Shows the spread of the goal, blank as long as it is on its way, and its page when it is there. */
  private arrive(): void {
    if (!this.stop) return
    const { spread } = this.stop
    const sheets = this.prepare(spread)
    const isThere = this.host.hasRoom && sheets.every(({ state }) => state === 'ready')
    // A section that failed keeps the goal for another try.
    if (isThere && this.pending) {
      const { goal, by } = this.pending
      const sheet = sheets.find(({ section }) => section.number === goal.section) ?? sheets[0]
      const character = goalOf(goal, sheet)
      this.pending = null
      this.stop = { spread, page: this.pageOf(sheet, character) }
      this.beside.clear()
      this.anchor = { section: sheet.section.number, character }
      this.paint(this.stop)
      this.look(by, by === 'turn')
    } else {
      this.paint(this.stop)
    }
    sheets.forEach(sheet => this.host.onState(sheet))
    this.prepareNeighbours()
    if (this.isLoading) return
    const { waiting } = this
    this.waiting = null
    if (waiting && isThere) this.turn(waiting)
  }

  /** Nobody has seen the pages in sight yet, so a turn would pass over them. */
  private get isLoading(): boolean {
    return this.sheets.some(({ state }) => state === 'loading')
  }

  /** The first of the pages that are shown with a character. */
  private pageOf(sheet: Sheet, character: number): number {
    const { shown } = this.countOf([sheet.section])
    const page = sheet.content?.layout?.kind === 'pages' ? sheet.content.pageAt(character) : 0

    return page - page % shown
  }

  /** Finds out what is in sight and says so. A turn is what the next layout holds on to. */
  private look(by: PlaceCause, holds: boolean): void {
    this.sight = this.see()
    if (this.sight && holds) this.anchor = this.sight.start
    this.host.onSight(by)
  }

  /** The pages that a turn leads to. A finger asks for them at each movement. */
  private neighbour(step: 1 | -1): Stop | null {
    const known = this.beside.get(step)
    if (known !== undefined) return known
    const found = this.findNeighbour(step)
    this.beside.set(step, found)

    return found
  }

  private findNeighbour(step: 1 | -1): Stop | null {
    const from = this.stop
    if (!from) return null
    const page = this.seek(from.spread, from.page + step * this.countOf(from.spread).shown, step)
    if (page !== null) return { spread: from.spread, page }
    const [section] = from.spread
    const index = this.spreads.indexOf(from.spread)
    const spread = index !== -1
      ? this.spreads[index + step]
      : step === 1
        ? this.spreads.find(([other]) => other.number > section.number)
        : this.spreads.findLast(([other]) => other.number < section.number)
    if (!spread) return null
    this.prepare(spread)
    const { shown, pages } = this.countOf(spread)
    const first = step === 1 ? 0 : Math.floor((pages - 1) / shown) * shown

    return { spread, page: this.seek(spread, first, step) ?? first }
  }

  /** The first pages from `page` on that show something: books leave blank ones where a chapter begins on a new page. */
  private seek(spread: Spread, page: number, step: 1 | -1): number | null {
    const { shown, pages } = this.countOf(spread)
    const [{ content }] = this.sheetsOf(spread)
    for (let next = page; next >= 0 && next < pages; next += step * shown) {
      if (content?.layout?.kind !== 'pages' || !content.isBlank(next, shown)) return next
    }

    return null
  }

  turn(step: 1 | -1): void {
    if (this.isLoading) {
      this.waiting = step
      return
    }
    this.finishMove?.()
    const next = this.neighbour(step)
    if (!next) return this.host.onEdge(step === 1 ? 'end' : 'start')
    this.moveTo(next, step)
  }

  nudge(step: 1 | -1): boolean {
    this.turn(step)

    return true
  }

  /** Turns to the pages before or after, from where a finger has moved them to. */
  private moveTo(next: Stop, step: 1 | -1): void {
    const from = this.stop
    if (!from) return
    const { rightToLeft } = this.host.book
    const side = step === 1 === !rightToLeft ? 1 : -1
    const begun = Math.min(1, Math.abs(this.dragged) / this.stride(from, next))
    this.dragged = 0
    this.stop = next
    this.beside.clear()
    this.pending = null
    const sheets = this.prepare(next.spread)
    if (sheets.some(({ state }) => state !== 'ready')) {
      const number = (step === 1 ? next.spread[0] : next.spread[next.spread.length - 1]).number
      this.pending = { goal: step === 1 ? { section: number, character: 0 } : { section: number, end: true }, by: 'turn' }
      sheets.forEach(sheet => this.host.onState(sheet))
    }

    const isStill = this.host.isStill || [...this.sheetsOf(from.spread), ...sheets].some(sheet => sheet.content?.isVertical)
    const end = () => {
      this.finishMove = null
      this.paint(this.stop ?? next)
      this.prepareNeighbours()
    }
    if (isStill) {
      end()
    } else {
      this.paint(from, next, side, begun)
      this.finishMove = animate(TURN_MS, share => this.paint(from, next, side, begun + (1 - begun) * share), end)
    }
    if (!this.pending) {
      this.look('turn', true)
      sheets.forEach(sheet => this.host.onState(sheet))
    }
  }

  drag(by: number): void {
    const { stop } = this
    if (!stop || this.isLoading) return
    this.finishMove?.()
    this.dragged = by
    const side = by < 0 ? 1 : -1
    const next = this.neighbour(side === 1 === !this.host.book.rightToLeft ? 1 : -1)
    if (this.sheetsOf(stop.spread).some(sheet => sheet.content?.isVertical)) return
    if (!next) return this.paint(stop, null, side, Math.abs(by) * BEYOND / this.stride(stop, stop))
    this.prepare(next.spread)
    this.paint(stop, next, side, Math.min(1, Math.abs(by) / this.stride(stop, next)))
  }

  release(turns: boolean): void {
    const { stop, dragged } = this
    if (!stop || dragged === 0) return
    const side = dragged < 0 ? 1 : -1
    const step = side === 1 === !this.host.book.rightToLeft ? 1 : -1
    const next = this.neighbour(step)
    if (turns && next) return this.moveTo(next, step)
    const begun = Math.min(1, Math.abs(dragged) * (next ? 1 : BEYOND) / this.stride(stop, next ?? stop))
    this.dragged = 0
    const end = () => {
      this.finishMove = null
      this.paint(stop)
      if (turns) this.host.onEdge(step === 1 ? 'end' : 'start')
    }
    if (this.host.isStill) end()
    else this.finishMove = animate(TURN_MS, share => this.paint(stop, next, side, begun * (1 - share)), end)
  }

  // Drawing

  private widthOf(spread: Spread): number {
    return this.sheetsOf(spread).reduce((sum, sheet) => sum + sheet.size.width, 0)
  }

  /** How far the pages move at a turn: by their sheet, or by the window where the next sheet has another size. */
  private stride(from: Stop, to: Stop): number {
    const [one, other] = [this.widthOf(from.spread), this.widthOf(to.spread)]

    return one === other && !from.spread[0].fixedSize ? one : this.host.size.width
  }

  /**
   * Draws the pages, moved by a share of the way to others that lie at one side. Pages of one section move inside of their
   * frame, and sections with their frames.
   */
  private paint(from: Stop, to: Stop | null = null, side: 1 | -1 = 1, share = 0): void {
    const stride = to || share > 0 ? this.stride(from, to ?? from) : Math.max(this.widthOf(from.spread), 1)
    const isInside = to === null || to.spread === from.spread
    this.window.style.width = `${stride}px`
    this.window.style.left = `${Math.floor((this.host.size.width - stride) / 2)}px`
    const seen = new Set<Sheet>()
    const draw = (stop: Stop, slide: number, inside: number) => {
      let left = Math.floor((stride - this.widthOf(stop.spread)) / 2)
      for (const sheet of this.sheetsOf(stop.spread)) {
        seen.add(sheet)
        const top = Math.floor((this.host.size.height - sheet.size.height) / 2)
        Object.assign(sheet.element.style, {
          left: `${left}px`,
          top: `${top}px`,
          visibility: 'visible',
          transform: slide === 0 ? '' : `translateX(${slide}px)`,
        })
        this.scroll(sheet, stop.page, inside)
        left += sheet.size.width
      }
    }

    draw(from, isInside ? 0 : -side * share * stride, isInside ? side * share * stride : 0)
    if (to && !isInside) draw(to, side * (1 - share) * stride, 0)
    for (const element of this.window.children) {
      const isSeen = [...seen].some(sheet => sheet.element === element)
      if (!isSeen) (element as HTMLElement).style.visibility = 'hidden'
    }
  }

  private scroll(sheet: Sheet, page: number, by: number): void {
    const { content, size } = sheet
    if (content?.layout?.kind !== 'pages') return
    const { room } = content.layout
    if (content.isVertical) return sheet.scrollTo({ x: 0, y: page * room.page.height })
    const x = page / room.shown * size.width

    sheet.scrollTo({ x: (content.turnsLeft ? -x : x) + by, y: 0 })
  }

  // What is in sight

  private see(): Sight | null {
    const sheets = this.sheets.filter(({ state }) => state === 'ready')
    const pages = sheets.flatMap(sheet => this.pagesOn(sheet))
    const [first] = pages
    const last = pages.at(-1)

    return first && last ? { start: first.start, end: last.end, pages } : null
  }

  private pagesOn(sheet: Sheet): ShownPage[] {
    const { content, section: { number: section } } = sheet
    if (!content || !this.stop) return []
    const { page } = this.stop
    const frame = this.boxOn(sheet)
    if (content.layout?.kind !== 'pages') {
      return [{
        start: { section, character: 0 },
        end: { section, character: content.text.length },
        text: content.text.spoken(0, content.text.length),
        box: frame,
      }]
    }

    const { room } = content.layout
    const ends = Array.from({ length: room.shown + 1 }, (_, index) => content.firstOnPage(page + index) ?? content.text.length)

    return ends.slice(0, -1).flatMap((character, index) => page + index >= content.pages ? [] : [{
      start: { section, character },
      end: { section, character: ends[index + 1] },
      text: content.text.spoken(character, ends[index + 1]),
      box: {
        left: frame.left + (content.turnsLeft ? room.shown - 1 - index : index) * room.page.width,
        top: frame.top,
        width: room.page.width,
        height: room.page.height,
      },
    }])
  }

  /** Where a sheet rests on the stage once the pages stand still. */
  private boxOn(sheet: Sheet): Box {
    const spread = this.stop?.spread ?? []
    const left = (this.host.size.width - this.widthOf(spread)) / 2
    const before = this.sheetsOf(spread)
      .slice(0, spread.indexOf(sheet.section))
      .reduce((sum, other) => sum + other.size.width, 0)

    return {
      left: Math.floor(left) + before,
      top: Math.floor((this.host.size.height - sheet.size.height) / 2),
      ...sheet.size,
    }
  }

  areasOf(sheet: Sheet): readonly Box[] {
    const { layout, turnsLeft, pages } = sheet.content ?? { layout: null, turnsLeft: false, pages: 1 }
    if (layout?.kind !== 'pages') return [{ left: 0, top: 0, ...sheet.size }]
    const { room: { shown, page, margin } } = layout
    const count = Math.min(shown, pages - (this.stop?.page ?? 0))

    return Array.from({ length: count }, (_, index) => ({
      left: (turnsLeft ? shown - 1 - index : index) * page.width + margin.x,
      top: margin.y,
      width: page.width - 2 * margin.x,
      height: page.height - margin.y - margin.below,
    }))
  }

  // Changes

  relay(): void {
    this.finishMove?.()
    const { look, size, book } = this.host
    this.spreads = book.spreads(pagesShown(look, size))
    if (!this.stop) return
    const [section] = this.stop.spread
    const { waiting } = this
    const kept = this.pending ?? { goal: this.anchor ?? { section: section.number, character: 0 }, by: 'layout' as const }
    this.go(kept.goal, kept.by)
    if (this.isLoading) this.waiting = waiting
  }

  onSheet(sheet: Sheet): void {
    this.beside.clear()
    if (!this.stop) return
    if (this.stop.spread.includes(sheet.section)) {
      if (this.pending) this.arrive()
      else this.relay()
    } else {
      this.prepareNeighbours()
    }
  }

  /** Loads and lays out what a turn needs next, after the pages have been drawn. */
  private prepareNeighbours(): void {
    clearTimeout(this.preparing)
    this.preparing = setTimeout(() => {
      if (!this.stop || this.finishMove) return
      const near = this.nearSpreads(this.stop.spread)
      this.host.keep(new Set([this.stop.spread, ...near].flat().map(({ number }) => number)))
      near.forEach(spread => this.prepare(spread))
    })
  }

  private nearSpreads(spread: Spread): Spread[] {
    const [first] = spread
    const last = spread[spread.length - 1]
    const numbers = [first.number, last.number]
    const next = this.spreads.find(([other]) => other.number > Math.max(...numbers))
    const before = this.spreads.findLast(other => other[other.length - 1].number < Math.min(...numbers))

    return [next, before].filter(other => other !== undefined)
  }

  show(sheet: Sheet, character: number): void {
    const { stop } = this
    if (!stop) return
    if (!stop.spread.includes(sheet.section)) return this.go({ section: sheet.section.number, character }, 'turn')
    const page = this.pageOf(sheet, character)
    if (page === stop.page) return
    this.finishMove?.()
    this.stop = { spread: stop.spread, page }
    this.beside.clear()
    this.paint(this.stop)
    this.look('turn', true)
  }

  mend(): void {
    if (!this.stop || this.finishMove || this.dragged !== 0) return
    for (const sheet of this.sheets) {
      const to = sheet.wasScrolled()
      if (!to || sheet.content?.layout?.kind !== 'pages') continue
      const { room } = sheet.content.layout
      const page = sheet.content.isVertical
        ? Math.round(to.y / room.page.height)
        : Math.round(Math.abs(to.x) / sheet.size.width) * room.shown
      const isOther = page !== this.stop.page
      this.stop = { spread: this.stop.spread, page: Math.max(0, Math.min(page, sheet.content.pages - 1)) }
      this.beside.clear()
      this.paint(this.stop)
      if (isOther) this.look('turn', true)
    }
  }

  dispose(): void {
    clearTimeout(this.preparing)
    this.finishMove?.()
    this.stop = null
    this.window.remove()
  }
}
