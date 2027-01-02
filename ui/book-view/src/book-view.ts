import { Book } from './book.ts'
import { edgeWidth } from './edge.ts'
import { Enlarging, LARGEST } from './enlarging.ts'
import type { Flow, FlowHost, Goal, Sight } from './flow.ts'
import { around, distanceTo, middleOf, moved, overlaps, type Point, type Size } from './geometry.ts'
import { Hands, type HandTasks } from './hands.ts'
import type { Link } from './links.ts'
import { inksOf, LINES_OF_A_SIGN, pageRoom } from './look.ts'
import type {
  BookCommand,
  BookCommandOf,
  BookEvent,
  BookMark,
  BookSection,
  Box,
  EnlargedPart,
  Find,
  Hand,
  Look,
  Passage,
  Place,
  PlaceCause,
  Surroundings,
  Target,
  Wording,
} from './messages.ts'
import { looksLikeNote, noteAt, noteNumber, wayBack } from './notes.ts'
import { PagesFlow } from './pages-flow.ts'
import { ScrollFlow } from './scroll-flow.ts'
import type { SectionPicture } from './section-pictures.ts'
import { Sheet } from './sheet.ts'
import { goesOn, moveOf, wordAfter } from './word-cursor.ts'
import type { Word } from './words.ts'

/** How far beside a word or a link a finger finds it, in CSS pixels. */
const FINGER_REACH = 16

/** What is kept of the words beside a place. */
const SURROUNDINGS = 32

const KNOB = 14
/** What a finger needs to take a knob. */
const HANDLE_REACH = 22

/** How often the engine looks for what a screen reader did in the frames, which some browsers do not say. */
const WATCH_MS = 250

const ENGLISH: Wording = {
  loadingPage: 'Loading the page…',
  loadingPicture: 'Loading the picture…',
  pictureFailed: 'This picture could not be loaded.',
  retry: 'Retry',
}

const MODIFIERS = ['Shift', 'Control', 'Alt', 'Meta']

interface Selection {
  readonly section: number
  /** The word that the selection began at, or null while the word cursor only stands on a word. */
  readonly anchor: Word | null
  /** The word that the selection reaches to, and that the word cursor stands on. */
  readonly head: Word
  readonly hand: Hand
}

type HandleName = 'start' | 'end'

function rangeOf({ anchor, head }: Selection): { start: number; end: number } | null {
  return anchor && { start: Math.min(anchor.start, head.start), end: Math.max(anchor.end, head.end) }
}

/** A press enlarges nothing by less than this, and a double press a whole page by so much. */
const WORTH_ENLARGING = 1.1
const DOUBLE_PRESS_ZOOM = 2.5

/** Shows one book in an element. Commands go in with `send`, and events come out through `tell`. */
export class BookView implements FlowHost {
  readonly stage = document.createElement('div')
  book: Book = new Book([], [], false)
  look: Look = { flow: 'pages', pages: 'fitting', size: 18, margins: 'normal', lines: 'printed', paper: 'printed', simple: false }
  size: Size
  private readonly element: HTMLElement
  private readonly tell: (event: BookEvent) => void
  /** Takes the hands, because a browser may not say what they do in a frame that runs nothing. */
  private readonly layer = document.createElement('div')
  private readonly handles: Readonly<Record<HandleName, HTMLElement>>
  private readonly hands: Hands
  private readonly resizing: ResizeObserver
  private readonly watching: ReturnType<typeof setInterval>
  private readonly listening = new AbortController()
  private flow: Flow | null = null
  private readonly open = new Map<number, Sheet>()
  private files = ''
  private title = ''
  private language: string | null = null
  private wording: Wording = ENGLISH
  private cover: string | null = null
  private marks: readonly BookMark[] = []
  private finds: readonly Find[] = []
  private chosen: string | null = null
  private selection: Selection | null = null
  private isSettled = true
  private wasAsked = false
  private held: HandleName | null = null
  /** Whether the app has a way back from an enlarged part. */
  private enlarges = false
  private readonly enlarging: Enlarging
  /** The word on which the word cursor is put when the section is there that the keys have led to. */
  private awaited: { readonly section: number; readonly word: 'first' | 'last' } | null = null
  /** A note in another section, whose sheet is on its way. */
  private note: { from: Place; link: Link; label: string; box: Box; hand: Hand; sheet: Sheet } | null = null

  constructor(element: HTMLElement, tell: (event: BookEvent) => void) {
    this.element = element
    this.tell = tell
    this.size = { width: element.clientWidth, height: element.clientHeight }
    if (getComputedStyle(element).position === 'static') element.style.position = 'relative'
    element.style.overflow = 'hidden'
    element.style.userSelect = 'none'
    element.style.setProperty('-webkit-user-select', 'none')
    if (!element.hasAttribute('tabindex')) element.tabIndex = 0
    if (!element.hasAttribute('role')) element.setAttribute('role', 'group')
    Object.assign(this.stage.style, { position: 'absolute', inset: '0', isolation: 'isolate' })
    Object.assign(this.layer.style, { position: 'absolute', inset: '0', zIndex: '1' })
    this.layer.dataset.layer = ''
    this.handles = { start: this.makeHandle('start'), end: this.makeHandle('end') }
    element.append(this.stage, this.layer, this.handles.start, this.handles.end)

    this.enlarging = new Enlarging(this, part => {
      // What a hand does belongs to the enlarged part then, and not to the scrolling text.
      this.layer.style.touchAction = part || this.look.flow === 'pages' ? 'none' : 'pan-y'
      if (part) this.select(null)
      this.tell({ type: 'enlarged', part })
    })
    this.hands = new Hands(element, this.handTasks())
    const { signal } = this.listening
    element.addEventListener('keydown', event => this.onKey(event), { signal })
    this.stage.addEventListener('scroll', () => this.placeHandles(), { signal, capture: true, passive: true })
    this.resizing = new ResizeObserver(() => this.resize())
    this.resizing.observe(element)
    this.watching = setInterval(() => this.watch(), WATCH_MS)
    this.tell({ type: 'ready' })
  }

  // Commands

  send(command: BookCommand): void {
    switch (command.type) {
      case 'open': return this.openBook(command)
      case 'files': this.files = command.files; return
      case 'cover': return this.setCover(command.address)
      case 'look': return this.setLook(command.look)
      case 'marks': this.marks = command.marks; return this.drawAll()
      case 'finds': this.finds = command.finds; return this.drawAll()
      case 'choose': this.chosen = command.mark; return this.drawAll()
      case 'go': return this.go(command.to, 'jump')
      case 'turn': return this.turn(command.by)
      case 'key': this.press(command.key, command.shift); return
      case 'select': return this.selectPassage(command.passage)
      case 'retry': return this.retry()
      case 'focus': return this.element.focus({ preventScroll: true })
    }
  }

  private openBook(command: BookCommandOf<'open'>): void {
    this.closeBook()
    this.book = new Book(command.sections, command.chapters, command.rightToLeft)
    this.files = command.files
    this.title = command.title
    this.language = command.language
    this.look = command.look
    this.marks = command.marks
    this.enlarges = command.enlarges ?? false
    this.wording = { ...ENGLISH, ...command.wording }
    this.element.setAttribute('aria-label', command.title)
    this.startFlow()
    // An address can name a section that the book has no more.
    const goal = this.goalFor(command.at)
    if (goal && this.book.section(goal.section)) this.flow?.go(goal, 'open')
    else this.go('start', 'open')
  }

  private startFlow(): void {
    this.flow = this.look.flow === 'scroll' ? new ScrollFlow(this) : new PagesFlow(this)
    this.layer.style.touchAction = this.look.flow === 'scroll' ? 'pan-y' : 'none'
    if (this.look.flow === 'scroll') this.stage.querySelector('[data-scroller] > div')?.append(this.layer)
    else this.stage.after(this.layer)
  }

  private closeBook(): void {
    this.enlarging.end(true)
    this.stage.after(this.layer)
    this.flow?.dispose()
    this.flow = null
    this.selection = null
    this.finds = []
    this.chosen = null
    this.note = null
    this.awaited = null
    this.said = { sight: '', states: new Map() }
    this.saidOfPictures = ''
    this.cover = null
    for (const sheet of this.open.values()) sheet.dispose()
    this.open.clear()
    this.placeHandles()
  }

  private setLook(look: Look): void {
    const former = this.look
    this.enlarging.end(true)
    this.look = look
    if (!this.flow) return
    if (former.flow === look.flow) return this.flow.relay()
    const { pending, anchor } = this.flow
    this.stage.after(this.layer)
    this.flow.dispose()
    for (const sheet of this.open.values()) sheet.dispose()
    this.open.clear()
    this.startFlow()
    if (pending) this.flow.go(pending.goal, pending.by)
    else if (anchor) this.flow.go(anchor, 'layout')
  }

  private turn(step: 1 | -1): void {
    this.enlarging.end(true)
    this.flow?.turn(step)
  }

  private go(to: Target, by: PlaceCause): void {
    this.enlarging.end(true)
    const goal = this.goalFor(to)
    if (goal) this.flow?.go(goal, by)
  }

  private goalFor(to: Target): Goal | null {
    const linear = this.book.sections.filter(section => section.linear)
    if (to === 'start') return linear.length > 0 ? { section: linear[0].number, character: 0 } : null
    if (to === 'end') return linear.length > 0 ? { section: linear[linear.length - 1].number, end: true } : null
    if ('share' in to) return this.book.sections.length > 0 ? this.book.placeAt(to.share) : null
    if ('character' in to) return to

    return to.element === null
      ? { section: to.section, character: 0 }
      : { section: to.section, element: to.element }
  }

  private retry(): void {
    const sheets = this.flow?.sheets ?? []
    for (const sheet of sheets) sheet.retryPictures()
    const failed = sheets.filter(({ state }) => state === 'failed')
    for (const sheet of failed) {
      sheet.dispose()
      this.open.delete(sheet.section.number)
    }
    if (failed.length > 0) this.flow?.relay()
  }

  private resize(): void {
    const size = { width: this.element.clientWidth, height: this.element.clientHeight }
    if (size.width === 0 || size.height === 0) return
    if (size.width === this.size.width && size.height === this.size.height) return
    this.size = size
    this.enlarging.end(true)
    this.flow?.relay()
  }

  // What the pages need

  get hasRoom(): boolean {
    return this.size.width > 0 && this.size.height > 0
  }

  get isStill(): boolean {
    return this.look.still ?? matchMedia('(prefers-reduced-motion: reduce)').matches
  }

  sheet(section: BookSection): Sheet {
    const known = this.open.get(section.number)
    if (known) return known
    const title = this.book.titleOf(section, this.title)
    const { language, wording, book: { rightToLeft } } = this
    const sheet = new Sheet(section, this.files, title, { language, rightToLeft, wording }, {
      onChange: changed => this.onSheet(changed),
      onPress: (pressed, link) => this.follow(pressed, link, 'keys'),
      onRetry: (failed, picture) => this.retryPicture(failed, picture),
    })
    if (this.isCover(section)) sheet.setCover(this.cover)
    this.open.set(section.number, sheet)

    return sheet
  }

  /** Whether the book begins with a section that is one picture. */
  private isCover(section: BookSection): boolean {
    return section.length === 1 && section === this.book.sections.find(({ linear }) => linear)
  }

  private setCover(address: string | null): void {
    this.cover = address
    for (const sheet of this.open.values()) if (this.isCover(sheet.section)) sheet.setCover(address)
  }

  /** The button goes with its notice, and hands the focus to the pages when it has it. */
  private retryPicture(sheet: Sheet, picture: SectionPicture): void {
    const hadFocus = sheet.element.contains(document.activeElement)
    sheet.retryPictures(picture)
    if (hadFocus) this.element.focus({ preventScroll: true })
  }

  opened(section: number): Sheet | null {
    return this.open.get(section) ?? null
  }

  keep(sections: ReadonlySet<number>): void {
    for (const [number, sheet] of this.open) {
      if (sections.has(number) || sheet === this.note?.sheet) continue
      sheet.dispose()
      this.open.delete(number)
    }
  }

  private onSheet(sheet: Sheet): void {
    if (this.open.get(sheet.section.number) !== sheet) return
    if (sheet === this.note?.sheet) this.showNote()
    this.flow?.onSheet(sheet)
  }

  onLaid(sheet: Sheet): void {
    this.draw(sheet)
  }

  onState({ section, state }: Sheet): void {
    const now = state === 'ready' ? 'shown' : state
    const sight = this.flow?.sheets.map(sheet => sheet.section.number).join() ?? ''
    if (sight !== this.said.sight) this.said = { sight, states: new Map() }
    if (this.said.states.get(section.number) === now) return
    this.said.states.set(section.number, now)
    this.tell({ type: 'section', section: section.number, state: now })
  }

  /** What was said of the sections in sight, since each layout says it again. */
  private said = { sight: '', states: new Map<number, string>() }

  private saidOfPictures = ''

  /**
   * Says how many pictures in sight have a notice in their place, also when another try has ended as the one before it.
   * While a part is enlarged, no others count.
   */
  private sayPictures(): void {
    if (this.enlarging.part) return
    const window = this.element.getBoundingClientRect()
    const seen = (this.flow?.sheets ?? []).flatMap(({ section: { number }, notices }) => (
      notices.inSight(window).map(outcome => ({ ...outcome, section: number }))
    ))
    const now = seen.length === 0 ? '' : JSON.stringify(seen)
    if (now === this.saidOfPictures) return
    this.saidOfPictures = now
    const count = (sought: string) => seen.filter(({ state }) => state === sought).length
    this.tell({ type: 'pictures', loading: count('loading'), failed: count('failed') })
  }

  onEdge(side: 'start' | 'end'): void {
    this.tell({ type: 'edge', side })
  }

  onSight(by: PlaceCause): void {
    const sight = this.flow?.sight
    if (!sight) return
    this.leaveSelection(sight)
    const held = this.flow?.anchor ?? sight.start
    this.tell({
      type: 'place',
      by,
      start: sight.start,
      end: sight.end,
      held,
      share: { start: this.book.shareOf(sight.start), end: this.book.shareOf(sight.end) },
      chapter: this.book.chapterAt(held),
      pages: sight.pages,
      around: this.around(sight.start.section, sight.start.character, sight.start.character),
    })
    this.takeAwaited()
  }

  private around(section: number, start: number, end: number): Surroundings {
    const text = this.open.get(section)?.content?.text

    return {
      before: text?.slice(start - SURROUNDINGS, start) ?? '',
      after: text?.slice(end, end + SURROUNDINGS) ?? '',
    }
  }

  // Marks

  private drawAll(): void {
    for (const sheet of this.open.values()) this.draw(sheet)
  }

  private draw(sheet: Sheet): void {
    const here = ({ section }: { section: number }) => section === sheet.section.number
    sheet.draw({ highlights: this.marks.filter(here), chosen: this.chosen, finds: this.finds.filter(here) }, this.look)
    this.drawSelection(sheet)
  }

  private drawSelection(sheet: Sheet): void {
    const selection = this.selection?.section === sheet.section.number ? this.selection : null
    sheet.drawSelection({
      range: selection && rangeOf(selection),
      cursor: selection?.hand === 'keys' ? selection.head : null,
    }, this.look)
  }

  // From points to words

  private originOf(sheet: Sheet): Point {
    const [own, host] = [sheet.element.getBoundingClientRect(), this.element.getBoundingClientRect()]

    return { x: own.left - host.left, y: own.top - host.top }
  }

  private onSheetAt(sheet: Sheet, { x, y }: Point): Point {
    const origin = this.originOf(sheet)

    return { x: x - origin.x, y: y - origin.y }
  }

  /** The sheet under a point. */
  private sheetAt(point: Point): Sheet | null {
    return this.flow?.sheets.find(sheet => {
      const { x, y } = this.onSheetAt(sheet, point)

      return x >= 0 && y >= 0 && x < sheet.size.width && y < sheet.size.height
    }) ?? null
  }

  private wordUnder(point: Point, reach: number): { sheet: Sheet; word: Word } | null {
    const sheet = this.sheetAt(point)
    const word = sheet?.content?.wordAt(this.onSheetAt(sheet, point), reach)

    return sheet && word ? { sheet, word } : null
  }

  private wordNearest(section: number, point: Point): Word | null {
    const sheet = this.open.get(section)
    if (!sheet?.content || !this.flow) return null
    const at = this.onSheetAt(sheet, point)
    const [area] = [...this.flow.areasOf(sheet)].sort((one, other) => distanceTo(one, at).x - distanceTo(other, at).x)

    return area ? sheet.content.wordNear(at, area) : null
  }

  /** The lines of a passage that are in sight, on the engine's element. */
  private linesInSight(sheet: Sheet, start: number, end: number): Box[] {
    const { content } = sheet
    if (!content) return []
    const seen = { left: 0, top: 0, ...this.size }

    return content.linesOf(start, end)
      .map(line => moved(content.onSheet(line), this.originOf(sheet)))
      .filter(line => overlaps(line, seen))
  }

  private boxOf(sheet: Sheet, start: number, end: number): Box {
    const lines = this.linesInSight(sheet, start, end)

    return lines.length > 0 ? around(lines) : { left: this.size.width / 2, top: this.size.height / 2, width: 0, height: 0 }
  }

  // Selecting

  private select(selection: Selection | null, isSettled = true, isAsked = false): void {
    const former = this.selection
    this.selection = selection
    this.isSettled = isSettled
    this.wasAsked = isAsked
    for (const section of new Set([former?.section, selection?.section])) {
      const sheet = section === undefined ? null : this.open.get(section)
      if (sheet) this.drawSelection(sheet)
    }
    this.placeHandles()
    const hadRange = former !== null && rangeOf(former) !== null
    if (hadRange || (selection && rangeOf(selection))) this.saySelection()
  }

  private saySelection(): void {
    const { selection } = this
    const range = selection && rangeOf(selection)
    const sheet = selection && this.open.get(selection.section)
    const text = sheet?.content?.text
    if (!range || !text) return this.tell({ type: 'selection', selected: null })
    this.tell({
      type: 'selection',
      selected: {
        section: selection.section,
        ...range,
        text: text.passage(range.start, range.end),
        around: this.around(selection.section, range.start, range.end),
        box: this.boxOf(sheet, range.start, range.end),
        hand: selection.hand,
        settled: this.isSettled,
        asked: this.wasAsked,
      },
    })
  }

  private selectPassage(passage: Passage | null): void {
    const words = passage && this.open.get(passage.section)?.content?.words
    const first = passage && words?.from(passage.start)
    const last = passage && words?.upTo(passage.end - 1)
    this.select(passage && first && last && first.start <= last.start
      ? { section: passage.section, anchor: first, head: last, hand: 'mouse' }
      : null)
  }

  /** A selection ends when the word that it reaches to is out of sight, and otherwise its bar moves with it. */
  private leaveSelection(sight: Sight): void {
    const { selection } = this
    if (!selection) return
    const { section, head } = selection
    const isBefore = section < sight.start.section || (section === sight.start.section && head.end <= sight.start.character)
    const isBehind = section > sight.end.section || (section === sight.end.section && head.start >= sight.end.character)
    if (isBefore || isBehind) return this.select(null)
    this.placeHandles()
    if (rangeOf(selection)) this.saySelection()
  }

  // Handles

  private makeHandle(name: HandleName): HTMLElement {
    const handle = document.createElement('div')
    Object.assign(handle.style, {
      position: 'absolute',
      left: '0',
      top: '0',
      width: `${KNOB}px`,
      height: `${KNOB}px`,
      margin: `${-KNOB / 2}px 0 0 ${-KNOB / 2}px`,
      boxSizing: 'content-box',
      borderRadius: '9999px',
      pointerEvents: 'none',
      display: 'none',
    })
    handle.dataset.handle = name
    handle.setAttribute('aria-hidden', 'true')

    return handle
  }

  /** The first and last line of what a finger has selected, whose ends it can take. */
  private get grips(): Readonly<Record<HandleName, { line: Box; knob: Point; middle: Point }>> | null {
    const { selection } = this
    const range = selection?.hand === 'finger' ? rangeOf(selection) : null
    const sheet = selection && this.open.get(selection.section)
    const lines = range && sheet ? this.linesInSight(sheet, range.start, range.end) : []
    const first = lines[0]
    const last = lines.at(-1)
    if (!first || !last) return null
    const isVertical = sheet?.content?.isVertical ?? false
    const readsLeft = sheet?.content?.readsLeft ?? false
    const grip = (line: Box, isStart: boolean) => {
      const { x, y } = middleOf(line)
      if (isVertical) {
        const end = isStart ? line.top : line.top + line.height

        return { line, knob: { x, y: end + (isStart ? -KNOB / 2 : KNOB / 2) }, middle: { x, y: end } }
      }
      const end = isStart === readsLeft ? line.left + line.width : line.left

      return { line, knob: { x: end, y: line.top + line.height + KNOB / 2 }, middle: { x: end, y } }
    }

    return { start: grip(first, true), end: grip(last, false) }
  }

  private placeHandles(): void {
    const { grips } = this
    const { cursor, edge } = inksOf(this.look)
    for (const name of ['start', 'end'] as const) {
      const { style } = this.handles[name]
      style.display = grips ? 'block' : 'none'
      if (!grips) continue
      style.transform = `translate(${grips[name].knob.x}px, ${grips[name].knob.y}px)`
      style.border = `2px solid ${edge}`
      style.background = cursor
    }
  }

  // Hands

  private handTasks(): HandTasks {
    const view = () => this

    return {
      get swipes() { return view().look.flow === 'pages' },
      get width() { return view().size.width },
      get rightToLeft() { return view().book.rightToLeft },
      press: (at, hand) => this.onPress(at, hand),
      hover: at => { this.layer.style.cursor = this.cursorAt(at) },
      doublePress: (at, hand) => this.onDoublePress(at, hand),
      get isEnlarged() { return view().enlarging.part !== null },
      pan: by => this.enlarging.move(by),
      beginPinch: at => this.beginPinch(at),
      pinch: (factor, from, to) => this.enlarging.pinch(this.pinched, factor, from, to),
      endPinch: () => this.enlarging.endPinch(),
      beginSelection: (at, hand) => this.beginSelection(at, hand),
      extendSelection: to => this.extendSelection(to),
      endSelection: () => this.endSelection(),
      takeHandle: at => this.takeHandle(at),
      moveHandle: to => this.moveHandle(to),
      drag: by => this.flow?.drag(by),
      release: turns => this.flow?.release(turns),
      turn: step => this.turn(step),
    }
  }

  private cursorAt(at: Point): string {
    if (this.enlarging.part) return 'grab'
    const sheet = this.sheetAt(at)
    if (!sheet?.content) return ''
    if (this.retryAt(at) || sheet.content.linkAt(this.onSheetAt(sheet, at)) || this.markAt(at)) return 'pointer'

    return this.enlargeableAt(at) ? 'zoom-in' : this.wordUnder(at, 0) ? 'text' : ''
  }

  private beginSelection(at: Point, hand: 'mouse' | 'finger'): boolean {
    const found = this.wordUnder(at, hand === 'finger' ? FINGER_REACH : 0)
    if (!found) return false
    this.select({ section: found.sheet.section.number, anchor: found.word, head: found.word, hand }, false)

    return true
  }

  private extendSelection(to: Point): void {
    const { selection } = this
    const word = selection && this.wordNearest(selection.section, to)
    if (selection && word && word.start !== selection.head.start) this.select({ ...selection, head: word }, false)
  }

  private endSelection(): void {
    this.held = null
    if (this.selection) this.select(this.selection)
  }

  private takeHandle(at: Point): Point | null {
    const { grips } = this
    if (!grips) return null
    const away = (name: HandleName) => Math.hypot(at.x - grips[name].knob.x, at.y - grips[name].knob.y)
    const name = away('end') <= away('start') ? 'end' : 'start'
    if (away(name) > HANDLE_REACH) return null
    this.held = name

    return grips[name].middle
  }

  /** An end that passes the other one becomes that end. */
  private moveHandle(to: Point): void {
    const { selection, held } = this
    const words = selection && this.open.get(selection.section)?.content?.words
    const range = selection && rangeOf(selection)
    const word = selection && this.wordNearest(selection.section, to)
    if (!words || !range || !held || !word || word.start === selection.head.start) return
    const fixed = this.anchorFor(selection, held)
    this.select({ ...selection, anchor: fixed, head: word }, false)
    this.held = word.start < fixed.start ? 'start' : 'end'
  }

  /** The word at the end that is not held. */
  private anchorFor({ anchor, head }: Selection, held: HandleName): Word {
    const other = anchor ?? head
    const [first, last] = other.start <= head.start ? [other, head] : [head, other]

    return held === 'start' ? last : first
  }

  private markAt(at: Point): BookMark | null {
    const sheet = this.sheetAt(at)
    if (!sheet?.content) return null
    const { content } = sheet
    const point = this.onSheetAt(sheet, at)
    const character = content.characterAt(point)
    if (character === null) return null
    // Of several the smallest, because the larger one can be pressed beside it.
    const [mark] = this.marks
      .filter(({ section, start, end }) => section === sheet.section.number && start <= character && character <= end)
      .filter(({ start, end }) => content.linesOf(start, end).some(line => {
        const { x, y } = distanceTo(content.onSheet(line), point)

        return x === 0 && y === 0
      }))
      .sort((one, other) => one.end - one.start - (other.end - other.start))

    return mark ?? null
  }

  /** The button at a point that loads a picture again. */
  private retryAt({ x, y }: Point): HTMLElement | null {
    const { left, top } = this.element.getBoundingClientRect()

    return this.sheetAt({ x, y })?.notices.buttonAt({ x: left + x, y: top + y }) ?? null
  }

  private onPress(at: Point, hand: 'mouse' | 'finger'): void {
    if (this.enlarging.part) return this.enlarging.end()
    const button = this.retryAt(at)
    if (button) return button.click()
    const sheet = this.sheetAt(at)
    const link = sheet?.content?.linkAt(this.onSheetAt(sheet, at), hand === 'finger' ? FINGER_REACH : 0)
    if (sheet && link) return this.follow(sheet, link, hand)
    const mark = this.markAt(at)
    if (sheet && mark) {
      this.select(null)
      return this.tell({ type: 'mark', mark: mark.id, box: this.boxOf(sheet, mark.start, mark.end), hand })
    }
    if (this.selection) {
      const hadRange = rangeOf(this.selection) !== null
      this.select(null)
      // A press that ends a selection does nothing else.
      if (hadRange) return
    }
    const found = this.isEdgeTap(at, hand) ? null : this.enlargeableAt(at)
    if (found) return this.enlarging.show(found.part, found.box, found.zoom)
    this.tell({ type: 'tap', zone: this.zoneOf(at), hand })
  }

  private zoneOf(at: Point): 'left' | 'middle' | 'right' {
    const edge = edgeWidth(this.size.width, pageRoom(this.look, this.size, this.sheetAt(at)?.content?.kind ?? 'text').shown)
    if (at.x < edge) return 'left'

    return at.x > this.size.width - edge ? 'right' : 'middle'
  }

  /** A tap that turns the pages, which goes before whatever lies below it. */
  private isEdgeTap(at: Point, hand: 'mouse' | 'finger'): boolean {
    return hand === 'finger' && this.look.flow === 'pages' && this.zoneOf(at) !== 'middle'
  }

  /** Enlarges what fills the view already, or selects the word for a mouse. A link or a highlight takes each click for itself. */
  private onDoublePress(at: Point, hand: 'mouse' | 'finger'): void {
    if (!this.enlarging.part && this.isEdgeTap(at, hand)) return this.onPress(at, hand)
    const sheet = this.sheetAt(at)
    const isTaken = this.retryAt(at) || sheet?.content?.linkAt(this.onSheetAt(sheet, at)) || this.markAt(at)
    const filling = isTaken || this.enlarging.part ? null : this.partOfWhole(sheet) ?? this.partOfTextAt(at)?.part
    if (filling) return this.enlarging.show(filling, { left: at.x, top: at.y, width: 0, height: 0 }, DOUBLE_PRESS_ZOOM)
    if (isTaken || this.enlarging.part || hand === 'finger' || !this.beginSelection(at, 'mouse')) return this.onPress(at, hand)
    this.endSelection()
  }

  // Enlarging

  /** What a sheet is that shows one thing as a whole, whose single press belongs to the app. */
  private partOfWhole(sheet: Sheet | null): EnlargedPart | null {
    if (!this.enlarges || sheet?.state !== 'ready') return null
    if (sheet.section.fixedSize) return 'page'

    return sheet.content?.hasPlate ? 'picture' : null
  }

  /** A picture within the text or a table that was made narrower, and how much larger the whole of it can be seen. */
  private partOfTextAt(at: Point): { part: EnlargedPart; box: Box; zoom: number } | null {
    const sheet = this.enlarges ? this.sheetAt(at) : null
    if (!sheet || this.partOfWhole(sheet)) return null
    const found = sheet.content?.partAt(this.onSheetAt(sheet, at))
    if (!found) return null
    const box = moved(found.box, this.originOf(sheet))
    if (found.part === 'table') {
      const zoom = Math.min(LARGEST, 1 / found.shrunk)

      return zoom < WORTH_ENLARGING ? null : { part: 'table', box, zoom }
    }
    // A small picture belongs to the text, as a sign does.
    if (box.height < LINES_OF_A_SIGN * this.look.size) return null

    return { part: 'picture', box, zoom: Math.min(LARGEST, this.size.width / box.width, this.size.height / box.height) }
  }

  /** What a press enlarges. A picture that fills the view already leaves a single press to the app. */
  private enlargeableAt(at: Point): { part: EnlargedPart; box: Box; zoom: number } | null {
    const found = this.partOfTextAt(at)

    return found && found.zoom >= WORTH_ENLARGING ? found : null
  }

  /** What two fingers take hold of. */
  private pinched: EnlargedPart = 'page'

  private beginPinch(at: Point): boolean {
    const sheet = this.sheetAt(at)
    const part = this.enlarging.part ?? this.partOfWhole(sheet) ?? this.partOfTextAt(at)?.part ?? null
    if (part === null) return false
    this.pinched = part
    this.enlarging.beginPinch()

    return true
  }

  // Links

  private follow(sheet: Sheet, link: Link, hand: Hand): void {
    const { content, section: { number: section } } = sheet
    if (!content) return
    const boxes = content.boxesOfLink(link).map(box => moved(box, this.originOf(sheet)))
    const pressed = {
      from: { section, character: content.text.placeOf(link.element) },
      label: link.element.textContent?.trim() ?? '',
      box: boxes.length > 0 ? around(boxes) : this.boxOf(sheet, 0, 0),
      hand,
    }
    const { to } = link
    const isNote = link.isNote || looksLikeNote(link, content)
    const target = isNote && 'section' in to && to.element !== null ? this.book.section(to.section) : null
    if (!target) return this.tell({ type: 'link', to, ...pressed })
    this.note = { ...pressed, link, sheet: this.sheet(target) }
    if (this.note.sheet.state === 'loading') this.flow?.load(this.note.sheet)
    else this.showNote()
  }

  /** Says what the pressed note holds. One that is not there is a link like any other. */
  private showNote(): void {
    if (!this.note) return
    const { link, sheet: { content, section: { number: section } }, from, label, box, hand } = this.note
    const { to } = link
    this.note = null
    if (!('section' in to)) return
    const element = to.element === null ? null : content?.elementNamed(to.element)
    const pressed = this.open.get(from.section)?.content
    const back = element && content && pressed ? wayBack(link, pressed, element, content) : null
    const paragraphs = element && content && (link.isNote || back) ? noteAt(element, content.text, back) : []
    this.tell(element && content && paragraphs.length > 0
      ? { type: 'note', from, to: { section, character: content.text.placeOf(element) }, content: paragraphs, label: noteNumber(label), box, hand }
      : { type: 'link', from, to, label, box, hand })
  }

  /** Finds what a screen reader did in a frame: a link that it followed, or a page that it scrolled to. */
  private watch(): void {
    for (const sheet of this.flow?.sheets ?? []) {
      const link = sheet.content?.takeFollowed()
      if (link) this.follow(sheet, link, 'keys')
    }
    this.flow?.mend()
    this.sayPictures()
  }

  // Keys

  private onKey(event: KeyboardEvent): void {
    const { key, shiftKey: shift, ctrlKey: control, altKey: alt, metaKey: meta } = event
    if (event.defaultPrevented || MODIFIERS.includes(key)) return
    // The browser presses the button that has the focus.
    if ((key === 'Enter' || key === ' ') && event.target instanceof HTMLButtonElement) return
    if (!control && !alt && !meta && this.press(key, shift)) return event.preventDefault()
    this.tell({ type: 'key', key, shift, control, alt, meta })
  }

  /** Takes a key, or says that the pages have no use for it. */
  private press(key: string, isShifted: boolean): boolean {
    if (!this.flow) return false
    if (key === 'Escape' && this.enlarging.part) {
      this.enlarging.end()

      return true
    }
    if (this.pressForWords(key, isShifted)) return true
    if (isShifted) return false
    const { rightToLeft } = this.book
    switch (key) {
      case 'ArrowRight': this.turn(rightToLeft ? -1 : 1); return true
      case 'ArrowLeft': this.turn(rightToLeft ? 1 : -1); return true
      case 'ArrowDown': return this.nudge(1)
      case 'ArrowUp': return this.nudge(-1)
      case 'PageDown':
      case ' ': this.turn(1); return true
      case 'PageUp': this.turn(-1); return true
      case 'Home': this.go('start', 'jump'); return true
      case 'End': this.go('end', 'jump'); return true
      default: return false
    }
  }

  private nudge(step: 1 | -1): boolean {
    this.enlarging.end(true)

    return this.flow!.nudge(step)
  }

  private pressForWords(key: string, isShifted: boolean): boolean {
    const { selection } = this
    if (key === 'Enter' && !isShifted) {
      if (selection) this.ask(selection)
      else if (!this.putCursor()) this.flow?.sheets.forEach(sheet => sheet.retryPictures())

      return true
    }
    if (!selection) return false
    if (key === 'Escape') {
      const isCursorLeft = selection.anchor !== null && selection.hand === 'keys'
      this.select(isCursorLeft ? { ...selection, anchor: null } : null)

      return true
    }
    const sheet = this.open.get(selection.section)
    const move = sheet?.content ? moveOf(key, sheet.content) : null
    if (!sheet?.content || !move) return false
    const word = wordAfter(move, selection.head, sheet.content)
    if (word) this.lead({ ...selection, anchor: isShifted ? selection.anchor ?? selection.head : null, head: word, hand: 'keys' })
    else if (!isShifted) this.leaveSection(goesOn(move))

    return true
  }

  /** Goes on with the cursor in the section before or after, which may be in sight already. */
  private leaveSection(isForward: boolean): void {
    const next = this.selection && this.book.beside(this.selection.section, isForward ? 1 : -1)
    if (!next) return
    const awaited = { section: next.number, word: isForward ? 'first' : 'last' } as const
    if (this.putCursorIn(awaited)) return
    this.select(null)
    this.awaited = awaited
    this.flow?.go(isForward ? { section: next.number, character: 0 } : { section: next.number, end: true }, 'turn')
  }

  /** Puts the word cursor on the first word in sight, if there is one. */
  private putCursor(): boolean {
    const sight = this.flow?.sight
    if (!sight) return false
    for (const { section: { number: section }, content } of this.flow?.sheets ?? []) {
      const head = content?.words.from(section === sight.start.section ? sight.start.character : 0)
      const isInSight = head && (section < sight.end.section || (section === sight.end.section && head.start < sight.end.character))
      if (!head || !isInSight) continue
      this.lead({ section, anchor: null, head, hand: 'keys' })

      return true
    }

    return false
  }

  /** Puts the word cursor into a section, if that is there and has words. */
  private putCursorIn({ section, word }: { section: number; word: 'first' | 'last' }): boolean {
    const sheet = this.open.get(section)
    const { words, text } = sheet?.state === 'ready' ? sheet.content ?? {} : {}
    const head = word === 'first' ? words?.from(0) : words?.upTo((text?.length ?? 0) - 1)
    if (head) this.lead({ section, anchor: null, head, hand: 'keys' })

    return Boolean(head)
  }

  private takeAwaited(): void {
    const { awaited } = this
    this.awaited = null
    if (awaited) this.putCursorIn(awaited)
  }

  /** Leads the word cursor to a word and brings it into sight. */
  private lead(selection: Selection): void {
    const sheet = this.open.get(selection.section)
    const text = sheet?.content?.text
    if (!sheet || !text) return
    this.select(selection)
    this.flow?.show(sheet, selection.head.start)
    const range = rangeOf(selection)
    this.tell({
      type: 'cursor',
      word: text.slice(selection.head.start, selection.head.end),
      selected: range ? this.countWords(sheet, range) : 0,
    })
  }

  private countWords(sheet: Sheet, { start, end }: { start: number; end: number }): number {
    const words = sheet.content?.words
    let count = 0
    for (let word = words?.at(start) ?? null; word && word.start < end; word = words?.next(word) ?? null) count++

    return count
  }

  /** Enter on the word cursor presses the link or highlight there, or selects the word and asks for the bar. */
  private ask(selection: Selection): void {
    const sheet = this.open.get(selection.section)
    const { content } = sheet ?? {}
    if (!sheet || !content) return
    if (rangeOf(selection)) return this.select(selection, true, true)
    const { start, end } = selection.head
    const link = content.links.over(content.text, start, end)
    if (link) return this.follow(sheet, link, 'keys')
    const [mark] = this.marks
      .filter(other => other.section === selection.section && other.start < end && other.end > start)
      .sort((one, other) => one.end - one.start - (other.end - other.start))
    if (mark) {
      return this.tell({ type: 'mark', mark: mark.id, box: this.boxOf(sheet, mark.start, mark.end), hand: 'keys' })
    }
    this.select({ ...selection, anchor: selection.head }, true, true)
  }

  close(): void {
    this.closeBook()
    clearInterval(this.watching)
    this.resizing.disconnect()
    this.listening.abort()
    this.hands.dispose()
    this.stage.remove()
    this.layer.remove()
    this.handles.start.remove()
    this.handles.end.remove()
  }
}
