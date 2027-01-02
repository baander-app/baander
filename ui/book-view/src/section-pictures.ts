import { nameOf } from './section-text.ts'

const XLINK = 'http://www.w3.org/1999/xlink'

/** How long a picture may be on its way before the page offers another try. */
const GIVE_UP_MS = 45_000
/** How long a failure has to last before it counts, since the mark of a picture in line comes a moment after it. */
const CONFIRM_MS = 200

/** An app puts it on a picture that it has given up for a while, and takes it away when it asks for that again. */
const WAITS = 'data-baander-waiting'

/** Marks a picture that has failed. The styles of a section hide the sign that browsers draw for it. */
export const FAILED = 'data-baander-failed'

export type PictureState = 'loading' | 'shown' | 'failed'

/** TypeScript does not know yet that a picture in a drawing can be decoded as well. */
type DrawnImage = SVGImageElement & Pick<HTMLImageElement, 'decode'>
type Shown = HTMLImageElement | DrawnImage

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
  /** What a drawing has answered, which has to be asked what became of its picture. */
  private drawn: { isOver: boolean; isSized: boolean } | null = null
  private readonly onAnswer: () => void
  private begun = performance.now()
  private failedSince: number | null = null

  constructor(element: Shown, address: string, onAnswer: () => void) {
    this.element = element
    this.address = address
    this.onAnswer = onAnswer
    this.name = nameOf(isImage(element) ? element : element.ownerSVGElement ?? element)
  }

  /** Finds out what became of it, and says whether that is news. A frame without scripts reports nothing in WebKit. */
  look(): boolean {
    const { state, isSized } = this.element.hasAttribute(WAITS) ? this.begin() : this.whatIsTold()
    const isNews = state !== this.state || isSized !== this.isSized
    if (!isNews) return false
    this.state = state
    this.isSized = isSized
    this.element.toggleAttribute(FAILED, state === 'failed')

    return true
  }

  /** Waits for the file from now on. */
  begin(): { state: PictureState; isSized: boolean } {
    Object.assign(this, { begun: performance.now(), failedSince: null, drawn: null })

    return { state: 'loading', isSized: false }
  }

  private whatIsTold(): { state: PictureState; isSized: boolean } {
    const { isOver, isSized } = this.ask()
    if (isOver && isSized) return { state: 'shown', isSized }
    const now = performance.now()
    this.failedSince = isOver ? this.failedSince ?? now : null
    const hasFailed = this.failedSince !== null && now - this.failedSince >= CONFIRM_MS

    return { state: hasFailed || now - this.begun > GIVE_UP_MS ? 'failed' : 'loading', isSized }
  }

  private ask(): { isOver: boolean; isSized: boolean } {
    const { element } = this
    if (isImage(element)) return { isOver: element.complete, isSized: element.naturalWidth > 0 }
    if (this.drawn) return this.drawn
    const answer = this.drawn = { isOver: false, isSized: false }
    element.decode().then(() => true, () => false).then(isSized => {
      Object.assign(answer, { isOver: true, isSized })
      if (this.drawn === answer) this.onAnswer()
    })

    return answer
  }

  tryAgain(): void {
    Object.assign(this, this.begin(), { tries: this.tries + 1 })
    this.load()
    this.element.removeAttribute(FAILED)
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

  /** @param onAnswer hears at once what a drawing says of its picture, and of one that the app has put in line */
  constructor(document: Document, onAnswer: () => void) {
    const files = new URL('.', document.URL).href
    const drawn = [...document.querySelectorAll<DrawnImage>('svg image')]
      .filter(image => !image.closest('defs, mask, pattern, clipPath'))

    this.pictures = [...document.images, ...drawn].flatMap(element => {
      const address = isImage(element) ? element.src : new URL(element.href.baseVal, document.URL).href

      return address.startsWith(files) && address !== document.URL ? [new SectionPicture(element, address, onAnswer)] : []
    })
    new MutationObserver(changes => {
      for (const { target } of changes) this.pictures.find(({ element }) => element === target)?.begin()
      onAnswer()
    }).observe(document, { subtree: true, attributeFilter: [WAITS] })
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
