import { clamp, overlaps, type Point, type Size } from './geometry.ts'
import type { Box, Look } from './messages.ts'
import type { PictureState } from './section-pictures.ts'

/** What became of a picture, and how often it was asked for again. */
export interface Outcome {
  readonly state: PictureState
  readonly tries: number
}

/** The size of the words as a share of the size of the text, and the least and the most in CSS pixels. */
const WORDS = { share: 0.9, least: 15, most: 28 } as const

/** What a button measures at least, for a mouse and for a finger. */
const BUTTON = { mouse: 32, finger: 44 } as const

/** Says in the place of something on the pages that it is not there yet, or has failed. */
export interface Notice {
  /** Null for a whole section on its way. */
  readonly of: Outcome | null
  /** In the pixels of the content. */
  readonly box: Box
  /** Whether the place shows its edge, as that of a picture within the text does. */
  readonly hasEdge: boolean
  readonly text: string
  /** Whether the text is the name of a picture, which a screen reader has from the picture itself. */
  readonly isName: boolean
  /** What loads it again once it has failed. */
  readonly retry: { readonly label: string; readonly name: string; readonly run: () => void } | null
}

interface Drawn {
  readonly of: Outcome | null
  readonly box: Box
  readonly place: HTMLElement
  readonly button: HTMLElement | null
}

function styled<Name extends 'div' | 'button'>(name: Name, styles: Partial<CSSStyleDeclaration>): HTMLElementTagNameMap[Name] {
  const element = document.createElement(name)
  Object.assign(element.style, { boxSizing: 'border-box', margin: '0' }, styles)

  return element
}

/**
 * Draws notices above the frame of a section, in its colors: the paper lies over them, and the filter that turns the frame
 * turns them too. Presses go to the layer above all sheets, so a button only takes the keys and a screen reader by itself.
 */
export class Notices {
  readonly layer = styled('div', { position: 'absolute', left: '0', top: '0', width: '100%', height: '100%', pointerEvents: 'none' })
  private drawn: readonly Drawn[] = []
  private now = ''

  /** Draws them anew only when something about them has changed, so that a button keeps the focus. */
  draw(notices: readonly Notice[], look: Look, paper: string): void {
    const now = JSON.stringify([notices, look.size, look.simpleFont, paper])
    if (now === this.now) return
    this.now = now
    const held = this.drawn.findIndex(({ button }) => button !== null && button === document.activeElement)
    this.drawn = notices.map(notice => this.drawnOf(notice, look, paper))
    this.layer.replaceChildren(...this.drawn.map(({ place }) => place))
    this.drawn[held]?.button?.focus({ preventScroll: true })
  }

  private drawnOf({ of, box, hasEdge, text, isName, retry }: Notice, look: Look, paper: string): Drawn {
    const place = styled('div', {
      position: 'absolute',
      left: `${box.left}px`,
      top: `${box.top}px`,
      width: `${box.width}px`,
      height: `${box.height}px`,
      display: 'flex',
      alignItems: 'center',
      justifyContent: 'center',
      overflow: 'hidden',
      // Seen on the white paper of the engine and on any color of a publisher.
      border: hasEdge ? '1px solid rgb(128 128 128 / 0.6)' : '0',
    })
    const size = Math.round(clamp(look.size * WORDS.share, WORDS.least, WORDS.most))
    const card = styled('div', {
      display: 'flex',
      flexDirection: 'column',
      alignItems: 'center',
      gap: '8px',
      maxWidth: '100%',
      maxHeight: '100%',
      padding: '8px 12px',
      background: paper,
      color: '#4a4a4a',
      font: `${size}px/1.4 ${look.simpleFont ?? 'system-ui, sans-serif'}`,
      textAlign: 'center',
    })
    if (text !== '') {
      const words = styled('div', { minHeight: '0', overflow: 'hidden', overflowWrap: 'anywhere' })
      words.textContent = text
      if (isName) words.setAttribute('aria-hidden', 'true')
      card.append(words)
    }
    const button = retry && this.buttonOf(retry)
    if (button) card.append(button)
    if (card.childElementCount > 0) place.append(card)

    return { of, box, place, button }
  }

  private buttonOf({ label, name, run }: NonNullable<Notice['retry']>): HTMLElement {
    const height = matchMedia('(pointer: coarse)').matches ? BUTTON.finger : BUTTON.mouse
    const button = styled('button', {
      flex: 'none',
      minHeight: `${height}px`,
      padding: '0 16px',
      border: '1px solid #767676',
      borderRadius: '6px',
      background: 'none',
      color: '#1a1a1a',
      font: 'inherit',
    })
    button.type = 'button'
    button.dataset.retry = ''
    button.textContent = label
    if (name !== '') button.setAttribute('aria-label', `${label}, ${name}`)
    button.addEventListener('click', run)

    return button
  }

  /** Moves them with the content. What is out of the window takes no focus, which would scroll to it. */
  move({ x, y }: Point, window: Size): void {
    this.layer.style.transform = `translate(${-x}px, ${-y}px)`
    for (const { box, place } of this.drawn) {
      place.style.visibility = overlaps(box, { left: x, top: y, ...window }) ? '' : 'hidden'
    }
  }

  /** What became of the pictures that the notices in sight are about, each with its number among them. */
  inSight(window: DOMRect): (Outcome & { readonly index: number })[] {
    return this.drawn.flatMap(({ of, place }, index) => (
      of && place.style.visibility === '' && overlaps(place.getBoundingClientRect(), window) ? [{ ...of, index }] : []
    ))
  }

  /** The button at a point of the window of the browser. */
  buttonAt({ x, y }: Point): HTMLElement | null {
    return this.drawn.find(({ button }) => {
      const box = button?.getBoundingClientRect()

      return box && x >= box.left && x <= box.right && y >= box.top && y <= box.bottom
    })?.button ?? null
  }
}
