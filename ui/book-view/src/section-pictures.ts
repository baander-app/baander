import { nameOf } from './section-text.ts'

const XLINK = 'http://www.w3.org/1999/xlink'

/** How long a picture may be on its way before the page offers another try. */
const GIVE_UP_MS = 45_000

/** Marks a picture that has failed. The styles of a section hide the sign that browsers draw for it. */
export const FAILED = 'data-baander-failed'

export type PictureState = 'loading' | 'shown' | 'failed'

type Shown = HTMLImageElement | SVGImageElement

const isImage = (element: Shown): element is HTMLImageElement => 'naturalWidth' in element

/** A picture of a section and what became of its file. */
export class SectionPicture {
  readonly element: Shown
  /** What its publisher calls it. */
  readonly name: string
  readonly address: string
  state: PictureState = 'loading'
  /** Whether its own size is known, which comes before the rest of it. */
  isSized = false
  /** How often it was asked for again. */
  tries = 0
  /** A drawing does not say what became of its pictures, so their files are asked for beside it too. The cache answers that. */
  private beside: HTMLImageElement | null = null
  private readonly onAnswer: () => void
  private begun = performance.now()

  constructor(element: Shown, address: string, onAnswer: () => void) {
    this.element = element
    this.address = address
    this.onAnswer = onAnswer
    this.name = nameOf(isImage(element) ? element : element.ownerSVGElement ?? element)
    this.askBeside()
  }

  private askBeside(): void {
    if (isImage(this.element)) return
    this.beside = new Image()
    // A failure waits for the next look, so that somebody who has asked again sees that something happens.
    this.beside.onload = this.onAnswer
    this.beside.src = this.address
  }

  /** Finds out what became of it, and says whether that is news. A frame without scripts reports nothing in WebKit. */
  look(): boolean {
    const { complete, naturalWidth } = this.beside ?? this.element as HTMLImageElement
    const isSized = naturalWidth > 0
    const hasGivenUp = performance.now() - this.begun > GIVE_UP_MS
    const state = complete && isSized ? 'shown' : complete || hasGivenUp ? 'failed' : 'loading'
    const isNews = state !== this.state || isSized !== this.isSized
    if (!isNews) return false
    this.state = state
    this.isSized = isSized
    this.element.toggleAttribute(FAILED, state === 'failed')
    if (state === 'shown' && this.beside && !this.isInDrawing()) this.load()

    return true
  }

  /** Whether the drawing got its own answer, as far as the browser tells. */
  private isInDrawing(): boolean {
    const answers = this.element.ownerDocument.defaultView?.performance.getEntriesByName(this.address) ?? []

    return answers.some(answer => {
      const { responseStatus: status } = answer as PerformanceResourceTiming

      return status >= 200 && status < 400
    })
  }

  tryAgain(): void {
    this.load()
    this.askBeside()
    this.element.removeAttribute(FAILED)
    Object.assign(this, { state: 'loading', isSized: false, tries: this.tries + 1, begun: performance.now() })
  }

  /** WebKit takes the address that it has once more only after that was gone. */
  private load(): void {
    for (const [namespace, name] of [[null, 'src'], [null, 'href'], [XLINK, 'xlink:href']] as const) {
      const address = this.element.getAttributeNS(namespace, name.replace('xlink:', ''))
      if (address === null) continue
      this.element.removeAttributeNS(namespace, name.replace('xlink:', ''))
      this.element.setAttributeNS(namespace, name, address)
    }
  }
}

/** The pictures of a section that are files of the book. */
export class SectionPictures {
  private readonly pictures: readonly SectionPicture[]

  /** @param onAnswer hears at once of a picture that has come beside the frame */
  constructor(document: Document, onAnswer: () => void) {
    const files = new URL('.', document.URL).href
    const drawn = [...document.querySelectorAll<SVGImageElement>('svg image')]
      .filter(image => !image.closest('defs, mask, pattern, clipPath'))

    this.pictures = [...document.images, ...drawn].flatMap(element => {
      const address = isImage(element) ? element.src : new URL(element.href.baseVal, document.URL).href

      return address.startsWith(files) && address !== document.URL ? [new SectionPicture(element, address, onAnswer)] : []
    })
  }

  /** Finds out what became of them, and says whether that is news. */
  look(): boolean {
    return this.pictures.map(picture => picture.look()).includes(true)
  }

  get areComing(): boolean {
    return this.pictures.some(({ state }) => state === 'loading')
  }

  get shown(): readonly SectionPicture[] {
    return this.pictures.filter(({ state }) => state === 'shown')
  }

  get missing(): readonly SectionPicture[] {
    return this.pictures.filter(({ state }) => state !== 'shown')
  }
}
