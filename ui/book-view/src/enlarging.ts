import { clamp, middleOf, type Point, type Size } from './geometry.ts'
import type { Box, EnlargedPart } from './messages.ts'

/** Nothing is shown larger than this, as a multiple of its size on the page. */
export const LARGEST = 4

/** A hand that makes the page smaller than this lets go of it. */
const LEAVES_BELOW = 1.05

const MOVE_MS = 120

interface View {
  readonly zoom: number
  readonly x: number
  readonly y: number
}

const WHOLE: View = { zoom: 1, x: 0, y: 0 }

interface EnlargingHost {
  readonly stage: HTMLElement
  readonly size: Size
  /** Whether the look or the system asks for no movement. */
  readonly isStill: boolean
}

/** Shows a part of the pages larger. The pages stay as they are laid out, so their marks and places do, too. */
export class Enlarging {
  /** What is enlarged, or null while the pages have their own size. */
  part: EnlargedPart | null = null
  private view = WHOLE
  /** The view that two fingers began with. */
  private begun: View = WHOLE
  private readonly host: EnlargingHost
  private readonly onChange: (part: EnlargedPart | null) => void

  constructor(host: EnlargingHost, onChange: (part: EnlargedPart | null) => void) {
    this.host = host
    this.onChange = onChange
    host.stage.style.transformOrigin = '0 0'
  }

  /** Brings a box of the pages into the middle, so many times as large. */
  show(part: EnlargedPart, box: Box, zoom: number): void {
    const { width, height } = this.host.size
    const middle = middleOf(box)
    this.set({ zoom, x: width / 2 - middle.x * zoom, y: height / 2 - middle.y * zoom }, true)
    this.change(part)
  }

  move({ x, y }: Point): void {
    this.set({ ...this.view, x: this.view.x + x, y: this.view.y + y })
  }

  beginPinch(): void {
    this.begun = this.view
  }

  /** What lay under `from` when the fingers came down lies under `to`, larger by `factor`. */
  pinch(part: EnlargedPart, factor: number, from: Point, to: Point): void {
    const { zoom: former, x, y } = this.begun
    const zoom = clamp(former * factor, 1, LARGEST)
    this.set({ zoom, x: to.x - (from.x - x) * zoom / former, y: to.y - (from.y - y) * zoom / former })
    if (zoom > 1) this.change(this.part ?? part)
  }

  endPinch(): void {
    if (this.part && this.view.zoom < LEAVES_BELOW) this.end()
  }

  /** @param isQuick for a turn, which has a movement of its own */
  end(isQuick = false): void {
    if (this.view === WHOLE && !this.part) return
    this.set(WHOLE, !isQuick)
    this.change(null)
  }

  private change(part: EnlargedPart | null): void {
    if (this.part === part) return
    this.part = part
    this.onChange(part)
  }

  /** The pages always fill the view. */
  private set({ zoom, x, y }: View, moves = false): void {
    const { stage, size: { width, height }, isStill } = this.host
    this.view = zoom === 1 ? WHOLE : { zoom, x: clamp(x, width * (1 - zoom), 0), y: clamp(y, height * (1 - zoom), 0) }
    stage.style.transition = moves && !isStill ? `transform ${MOVE_MS}ms ease-out` : 'none'
    stage.style.transform = this.view === WHOLE ? '' : `translate(${this.view.x}px, ${this.view.y}px) scale(${zoom})`
  }
}
