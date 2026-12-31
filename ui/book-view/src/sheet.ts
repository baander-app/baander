import type { BookSection, Look } from './messages.ts'
import type { Point, Size } from './geometry.ts'
import { Ink, type Marks, type Selected } from './ink.ts'
import type { Link } from './links.ts'
import type { PageRoom } from './look.ts'
import { SectionDocument } from './section-document.ts'

/** How long a section waits for its pictures before it shows its text without them. */
const PICTURES_WAIT_MS = 2000
const LOOK_AGAIN_MS = 250
/** How long a frame may stay empty, and how long a section may take that has begun. */
const NO_ANSWER_MS = 15_000
const GIVE_UP_MS = 45_000

/** What a section has from its book. */
export interface SheetBook {
  readonly language: string | null
  readonly rightToLeft: boolean
}

export interface SheetEvents {
  /** The section can be laid out, again when its last pictures have come, or has failed. */
  readonly onChange: (sheet: Sheet) => void
  /** A link was pressed in the frame itself, as a screen reader does it. */
  readonly onPress: (sheet: Sheet, link: Link) => void
}

/** A section in a frame that runs nothing, with its paper and marks above it. */
export class Sheet {
  readonly element = document.createElement('div')
  readonly section: BookSection
  state: 'loading' | 'ready' | 'failed' = 'loading'
  /** The document of the section once it is there. */
  content: SectionDocument | null = null
  /** The size of what is laid out, in the pixels of the window. */
  size: Size = { width: 0, height: 0 }
  /** What the layout was made for, so that the same one is not made again. */
  laidFor: string | null = null
  private readonly frame = document.createElement('iframe')
  private readonly ink = new Ink()
  private readonly events: SheetEvents
  private readonly language: string | null
  private readonly rightToLeft: boolean
  private readonly begun = performance.now()
  private looking: ReturnType<typeof setInterval> | undefined
  /** The pictures that have come so far, while others are still on their way. */
  private pictures = 0
  private awaitsFonts = false
  private scrolled: Point = { x: 0, y: 0 }

  constructor(section: BookSection, files: string, title: string, book: SheetBook, events: SheetEvents) {
    this.section = section
    this.events = events
    this.language = book.language
    this.rightToLeft = book.rightToLeft
    Object.assign(this.element.style, { position: 'absolute', overflow: 'hidden', isolation: 'isolate' })
    this.element.dataset.section = String(section.number)
    this.element.append(this.frame, ...this.ink.layers)
    Object.assign(this.frame.style, {
      position: 'absolute',
      left: '0',
      top: '0',
      border: '0',
      background: '#fff',
      colorScheme: 'light',
      transformOrigin: '0 0',
    })
    this.frame.setAttribute('sandbox', 'allow-same-origin')
    this.frame.title = title
    this.frame.tabIndex = -1
    this.frame.addEventListener('load', () => {
      this.stopLooking()
      this.onLoad()
    }, { once: true })
    this.looking = setInterval(() => this.lookAfter(), LOOK_AGAIN_MS)
    this.frame.src = `${files}${section.number}.xhtml`
  }

  private get page(): Document | null {
    const page = this.frame.contentDocument
    const isSection = page?.contentType === 'application/xhtml+xml' && page.body && !page.querySelector('parsererror')

    return isSection ? page : null
  }

  /**
   * Looks after a section on its way, since not every end of it comes as an event: Firefox shows a page of its own for an
   * error without a body, says nothing and lets nobody look at it.
   */
  private lookAfter(): void {
    if (!this.element.isConnected) return
    if (this.state === 'ready') return this.lookForPictures()
    const passed = performance.now() - this.begun
    const { contentDocument: inside } = this.frame
    const hasBegun = inside !== null && inside.URL !== 'about:blank'
    if (inside === null || passed > (hasBegun ? GIVE_UP_MS : NO_ANSWER_MS)) return this.fail()
    // The text and the styles are there, and the pictures are still on their way.
    const { page } = this
    const isReadable = passed > PICTURES_WAIT_MS && page && page.readyState !== 'loading'
      && [...page.querySelectorAll('link')].every(link => link.sheet !== null)
    if (!isReadable) return
    this.pictures = this.countPictures(page)
    this.onLoad()
  }

  /** Each picture that comes later moves the text below it. */
  private lookForPictures(): void {
    const { page } = this
    const count = page ? this.countPictures(page) : 0
    if (count === this.pictures) return
    this.pictures = count
    this.onLoad()
  }

  private countPictures(page: Document): number {
    return [...page.images].filter(({ complete }) => complete).length
  }

  private onLoad(): void {
    if (this.state === 'failed') return
    const { page } = this
    if (!page) return this.fail()
    if (!this.content) {
      this.content = new SectionDocument(page, this.section, this.language, this.rightToLeft)
      if (Sheet.hearsFrames(page)) this.content.listen(link => this.events.onPress(this, link))
    }
    this.state = 'ready'
    this.laidFor = null
    this.events.onChange(this)
  }

  /** Fonts that come after the layout make other lines. */
  private async awaitFonts(): Promise<void> {
    const fonts = this.page?.fonts
    if (fonts?.status !== 'loading' || this.awaitsFonts) return
    this.awaitsFonts = true
    await fonts.ready
    this.awaitsFonts = false
    if (this.state !== 'ready') return
    this.laidFor = null
    this.events.onChange(this)
  }

  private fail(): void {
    this.state = 'failed'
    this.stopLooking()
    this.events.onChange(this)
  }

  private static hears: boolean | null = null

  /** WebKit runs no listener in a frame without scripts, and says so in the console at each try. One try is enough. */
  private static hearsFrames(page: Document): boolean {
    if (Sheet.hears === null) {
      let heard = false
      page.addEventListener('baander', () => { heard = true }, { once: true })
      page.dispatchEvent(new Event('baander'))
      Sheet.hears = heard
    }

    return Sheet.hears
  }

  // Layout

  layPages(room: PageRoom, look: Look): void {
    const size = { width: room.page.width * room.shown, height: room.page.height }
    this.resize(size)
    this.content?.layPages(room, look)
    this.finish(look)
  }

  layStrip(room: PageRoom, look: Look): void {
    this.resize({ width: room.page.width, height: this.size.height || room.page.height })
    const height = this.content?.layStrip(room, look)
    if (height !== undefined) this.resize({ width: room.page.width, height })
    this.finish(look)
  }

  layFixed(own: Size, scale: number, look: Look): void {
    this.resize({ width: own.width * scale, height: own.height * scale }, scale)
    this.content?.layFixed(own, scale)
    this.finish(look)
  }

  private resize(size: Size, scale = 1): void {
    this.size = size
    Object.assign(this.element.style, { width: `${size.width}px`, height: `${size.height}px` })
    Object.assign(this.frame.style, {
      width: `${size.width / scale}px`,
      height: `${size.height / scale}px`,
      transform: scale === 1 ? '' : `scale(${scale})`,
    })
  }

  private finish(look: Look): void {
    this.scrollTo({ x: 0, y: 0 })
    this.awaitFonts().catch(() => undefined)
    this.ink.setPaper(this.content, this.frame, look, this.section.fixedSize !== null)
  }

  draw(marks: Marks, look: Look): void {
    if (this.content) this.ink.draw(this.content, marks, look)
  }

  drawSelection(selected: Selected, look: Look): void {
    if (this.content) this.ink.drawSelection(this.content, selected, look)
  }

  /** Moves the content below the sheet's edges, and what is drawn on it along. */
  scrollTo(point: Point): void {
    this.content?.scrollTo(point)
    this.scrolled = this.content?.scrolled ?? point
    this.ink.move(this.scrolled)
  }

  /** Whether a screen reader has scrolled the frame to something that it reads. */
  wasScrolled(): Point | null {
    const now = this.content?.scrolled
    const isMoved = now && (Math.abs(now.x - this.scrolled.x) > 2 || Math.abs(now.y - this.scrolled.y) > 2)

    return isMoved ? now : null
  }

  private stopLooking(): void {
    clearInterval(this.looking)
  }

  dispose(): void {
    this.stopLooking()
    this.state = 'failed'
    this.element.remove()
  }
}
