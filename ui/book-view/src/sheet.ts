import type { Box, BookSection, Look, Wording } from './messages.ts'
import type { Point, Size } from './geometry.ts'
import { Ink, type Marks, type Selected } from './ink.ts'
import type { Link } from './links.ts'
import type { PageKind, PageRoom } from './look.ts'
import { Notices, type Notice } from './notices.ts'
import { SectionDocument, type MissingPicture } from './section-document.ts'
import type { SectionPicture } from './section-pictures.ts'

/** A wait below this is over before anybody has read about it. */
const WAIT_IS_NAMED_AFTER_MS = 1000
/** How long a text waits for its pictures, which move it when they come. */
const PICTURES_WAIT_MS = 2000
const LOOK_AGAIN_MS = 250
/** How long a frame may stay empty, and how long a section may take that has begun. */
const NO_ANSWER_MS = 15_000
const GIVE_UP_MS = 45_000

/** What a section has from its book. */
export interface SheetBook {
  readonly language: string | null
  readonly rightToLeft: boolean
  readonly wording: Wording
}

export interface SheetEvents {
  /** The section can be laid out, again when its last pictures have come, or has failed. */
  readonly onChange: (sheet: Sheet) => void
  /** A link was pressed in the frame itself, as a screen reader does it. */
  readonly onPress: (sheet: Sheet, link: Link) => void
  /** Somebody asks for a picture again that has failed. */
  readonly onRetry: (sheet: Sheet, picture: SectionPicture) => void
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
  readonly notices = new Notices()
  /** Stands in the place of the picture that the section is, while that is on its way. */
  private readonly cover = document.createElement('img')
  private readonly events: SheetEvents
  private readonly book: SheetBook
  private readonly begun = performance.now()
  private looking: ReturnType<typeof setInterval> | undefined
  /** Whether the browser has everything that it asked for with the section. */
  private isLoaded = false
  /** What the last layout was made for, and where the text or the picture stands in it. */
  private laid: { readonly look: Look; readonly place: Box } | null = null
  private awaitsFonts = false
  private scrolled: Point = { x: 0, y: 0 }

  constructor(section: BookSection, files: string, title: string, book: SheetBook, events: SheetEvents) {
    this.section = section
    this.events = events
    this.book = book
    Object.assign(this.element.style, { position: 'absolute', overflow: 'hidden', isolation: 'isolate' })
    this.element.dataset.section = String(section.number)
    this.element.append(this.frame, this.notices.layer, this.cover, ...this.ink.layers)
    this.cover.alt = ''
    Object.assign(this.cover.style, { position: 'absolute', display: 'none', objectFit: 'contain', pointerEvents: 'none' })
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
      this.isLoaded = true
      this.onLoad()
    }, { once: true })
    this.keepLooking()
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
    if (this.state === 'ready') return this.lookAtPictures()
    const passed = performance.now() - this.begun
    const { contentDocument: inside } = this.frame
    const hasBegun = inside !== null && inside.URL !== 'about:blank'
    if (inside === null || passed > (hasBegun ? GIVE_UP_MS : NO_ANSWER_MS)) return this.fail()
    // The text and the styles are there, and the pictures are still on their way.
    const { page } = this
    const isReadable = passed > (this.isText ? PICTURES_WAIT_MS : WAIT_IS_NAMED_AFTER_MS) && page && page.readyState !== 'loading'
      && [...page.querySelectorAll('link')].every(link => link.sheet !== null)
    if (isReadable) this.onLoad()
    else this.sayWhatIsMissing()
  }

  /** Pictures move the words that flow around them, and no others. */
  private get isText(): boolean {
    return this.section.fixedSize === null && this.section.length > 1
  }

  /** What the section asks of its page. One that is a single character is a picture, as far as is known before it is there. */
  get kind(): PageKind {
    return this.content?.kind ?? (this.section.length === 1 ? 'plate' : 'text')
  }

  /** Each picture that comes later moves the text below it. */
  private lookAtPictures(): void {
    if (this.state !== 'ready') return
    const pictures = this.content?.pictures
    if (pictures?.look()) this.change()
    else this.sayWhatIsMissing()
    if (this.isLoaded && !pictures?.areComing) this.stopLooking()
    else this.keepLooking()
  }

  private change(): void {
    this.laidFor = null
    this.events.onChange(this)
  }

  private onLoad(): void {
    if (this.state === 'failed') return
    const { page } = this
    if (!page) return this.fail()
    if (!this.content) {
      const { language, rightToLeft } = this.book
      this.content = new SectionDocument(page, this.section, language, rightToLeft, () => this.lookAtPictures())
      if (Sheet.hearsFrames(page)) this.content.listen(link => this.events.onPress(this, link))
    }
    this.state = 'ready'
    this.content.pictures.look()
    if (this.isLoaded && !this.content.pictures.areComing) this.stopLooking()
    this.change()
  }

  /** Fonts that come after the layout make other lines. */
  private async awaitFonts(): Promise<void> {
    const fonts = this.page?.fonts
    if (fonts?.status !== 'loading' || this.awaitsFonts) return
    this.awaitsFonts = true
    await fonts.ready
    this.awaitsFonts = false
    if (this.state === 'ready') this.change()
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
    this.finish(look, this.placeIn(room))
  }

  layStrip(room: PageRoom, look: Look): void {
    this.resize({ width: room.page.width, height: this.size.height || room.page.height })
    const height = this.content?.layStrip(room, look)
    if (height !== undefined) this.resize({ width: room.page.width, height })
    this.finish(look, this.placeIn(room))
  }

  layFixed(own: Size, scale: number, look: Look): void {
    this.resize({ width: own.width * scale, height: own.height * scale }, scale)
    this.content?.layFixed(own, scale)
    this.finish(look, { left: 0, top: 0, ...this.size })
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

  /** The room of the text on the first pages in sight. */
  private placeIn({ page, shown, margin }: PageRoom): Box {
    return { left: margin.x, top: margin.y, width: page.width * shown - 2 * margin.x, height: page.height - margin.y - margin.below }
  }

  private finish(look: Look, place: Box): void {
    this.laid = { look, place }
    this.scrollTo({ x: 0, y: 0 })
    this.awaitFonts().catch(() => undefined)
    this.ink.setPaper(this.content, this.frame, look, this.section.fixedSize !== null)
    this.notices.layer.style.filter = this.frame.style.filter
    this.sayWhatIsMissing()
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
    this.notices.move(this.scrolled, this.size)
  }

  // What is not there

  /** A small picture of what the section shows, for as long as that is on its way. */
  setCover(address: string | null): void {
    if (address) this.cover.src = address
    else this.cover.removeAttribute('src')
    this.sayWhatIsMissing()
  }

  private sayWhatIsMissing(): void {
    if (!this.laid) return
    const { look, place } = this.laid
    const missing = this.content?.missingPictures(look.size) ?? []
    const isComing = this.state === 'loading'
    const covered = isComing ? place : missing.find(({ picture, isPage }) => isPage && picture.state === 'loading')?.box
    const hasCover = covered !== undefined && this.cover.hasAttribute('src')
    Object.assign(this.cover.style, hasCover
      ? { display: 'block', left: `${covered.left}px`, top: `${covered.top}px`, width: `${covered.width}px`, height: `${covered.height}px` }
      : { display: 'none' })
    const isLong = performance.now() - this.begun > WAIT_IS_NAMED_AFTER_MS
    const text = this.section.length === 1 ? this.book.wording.loadingPicture : this.book.wording.loadingPage
    const notices: Notice[] = isComing
      ? isLong && !hasCover ? [{ of: null, box: place, hasEdge: false, text, isName: false, retry: null }] : []
      : missing.flatMap(one => this.noticeOf(one, isLong, hasCover) ?? [])
    this.notices.draw(notices, look, notices.length > 0 && this.content ? this.content.lightPaper : '#fff')
    this.notices.move(this.scrolled, this.size)
  }

  /** A page that is one picture says what became of it. Within the text the name of the picture does, in its place. */
  private noticeOf({ picture, box, isPage }: MissingPicture, isLong: boolean, hasCover: boolean): Notice | null {
    const { wording } = this.book
    const hasFailed = picture.state === 'failed'
    if (!hasFailed && !isLong && picture.tries === 0) return null
    // The small cover needs no words, but what it stands for is on its way all the same.
    const said = hasFailed ? wording.pictureFailed : isPage && !hasCover ? wording.loadingPicture : ''
    const isName = !isPage && picture.name !== ''

    return {
      of: { state: picture.state, tries: picture.tries },
      box,
      hasEdge: !isPage,
      text: isName ? picture.name : said,
      isName,
      retry: hasFailed ? { label: wording.retry, name: picture.name, run: () => this.events.onRetry(this, picture) } : null,
    }
  }

  /** Loads pictures again that have failed: one, or all of the section. */
  retryPictures(one?: SectionPicture): boolean {
    const failed = (one ? [one] : this.content?.pictures.missing ?? []).filter(({ state }) => state === 'failed')
    if (this.state !== 'ready' || failed.length === 0) return false
    failed.forEach(picture => picture.tryAgain())
    this.keepLooking()
    this.change()

    return true
  }

  /** Whether a screen reader has scrolled the frame to something that it reads. */
  wasScrolled(): Point | null {
    const now = this.content?.scrolled
    const isMoved = now && (Math.abs(now.x - this.scrolled.x) > 2 || Math.abs(now.y - this.scrolled.y) > 2)

    return isMoved ? now : null
  }

  private keepLooking(): void {
    this.looking ??= setInterval(() => this.lookAfter(), LOOK_AGAIN_MS)
  }

  private stopLooking(): void {
    clearInterval(this.looking)
    this.looking = undefined
  }

  dispose(): void {
    this.stopLooking()
    this.state = 'failed'
    this.element.remove()
  }
}
