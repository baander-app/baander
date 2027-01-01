import type { Point } from './geometry.ts'
import { WheelTurns } from './wheel-turns.ts'

/** A press becomes a drag after this many pixels, and a mouse selects sooner, since a short word is hardly wider. */
const DRAG_FROM = 10
const SELECT_FROM = 4

/** Two clicks within this time are a double click. */
const DOUBLE_CLICK_MS = 400
const DOUBLE_TAP_MS = 300
/** Two taps of a finger stand this far apart at most. */
const DOUBLE_TAP_REACH = 24

/** A wheel with Ctrl doubles the size after so many pixels. */
const WHEEL_DOUBLES = 240

/** A finger that rests this long on a word selects it. */
const LONG_PRESS_MS = 500

/** A slow swipe turns after this share of the width, and a quick one at once, in pixels per ms over the last moments. */
const TURN_SHARE = 0.2
const FLICK_SPEED = 0.3
const FLICK_WINDOW_MS = 80

interface Moment {
  readonly at: Point
  readonly time: number
}

type Gesture =
  | { readonly kind: 'press'; readonly start: Point; readonly hand: 'mouse' | 'finger' }
  | { readonly kind: 'swipe'; readonly start: Point; readonly trail: readonly Moment[] }
  | { readonly kind: 'select' }
  /** Moves what is enlarged. */
  | { readonly kind: 'pan'; readonly last: Point }
  /** Two fingers, with their distance and their middle when the second one came down. */
  | { readonly kind: 'pinch'; readonly others: ReadonlyMap<number, Point>; readonly distance: number; readonly middle: Point }
  /** An end of the selection, with what the finger is away from the line that it changes. */
  | { readonly kind: 'handle'; readonly grip: Point }
  | { readonly kind: 'none' }

/** What the hands do, without a word about how. Points are on the engine's element. */
export interface HandTasks {
  /** Whether a finger moves the pages, and not the browser the text. */
  readonly swipes: boolean
  press(at: Point, hand: 'mouse' | 'finger'): void
  /** The second of two quick clicks or taps at one place. */
  doublePress(at: Point, hand: 'mouse' | 'finger'): void
  /** Whether a part of the pages is enlarged, which a hand moves then. */
  readonly isEnlarged: boolean
  pan(by: Point): void
  /** Whether two fingers can enlarge what is at a point. */
  beginPinch(at: Point): boolean
  /** What lay at `from` lies at `to`, larger by `factor`. */
  pinch(factor: number, from: Point, to: Point): void
  endPinch(): void
  hover(at: Point): void
  /** Selects the word at a point, if one is there. */
  beginSelection(at: Point, hand: 'mouse' | 'finger'): boolean
  extendSelection(to: Point): void
  endSelection(): void
  /** Takes the end of the selection whose handle is at a point, and answers the middle of its line. */
  takeHandle(at: Point): Point | null
  moveHandle(to: Point): void
  drag(by: number): void
  release(turns: boolean): void
  turn(step: 1 | -1): void
  /** The width that a swipe is measured by. */
  readonly width: number
  readonly rightToLeft: boolean
}

const distance = (one: Point, other: Point) => Math.hypot(one.x - other.x, one.y - other.y)

/** Hears the hands on the layer above the pages. */
export class Hands {
  private readonly element: HTMLElement
  private readonly tasks: HandTasks
  private gesture: Gesture = { kind: 'none' }
  private pointer: number | null = null
  /** Where the pointer is that began the gesture. */
  private at: Point = { x: 0, y: 0 }
  /** The last click or tap, until a second one has followed. */
  private pressedLast: Moment & { readonly hand: 'mouse' | 'finger' } | null = null
  private resting: ReturnType<typeof setTimeout> | undefined
  private hovering = 0
  /** When a press led back from what was enlarged. */
  private leftAt: number | null = null
  private readonly wheel = new WheelTurns()
  private readonly listening = new AbortController()

  constructor(element: HTMLElement, tasks: HandTasks) {
    this.element = element
    this.tasks = tasks
    const options = { signal: this.listening.signal }
    element.addEventListener('pointerdown', event => this.down(event), options)
    element.addEventListener('pointermove', event => this.move(event), options)
    element.addEventListener('pointerup', event => this.up(event, true), options)
    element.addEventListener('pointercancel', event => this.up(event, false), options)
    element.addEventListener('wheel', event => this.turnWheel(event), { ...options, passive: false })
    // The browser would scroll under a finger that selects, or make a flick of it whose end swallows the next tap.
    element.addEventListener('touchmove', event => { if (this.holdsPages) event.preventDefault() }, { ...options, passive: false })
    // Its own menu would come up under the finger that rests.
    element.addEventListener('contextmenu', event => { if (this.pointer !== null) event.preventDefault() }, options)
  }

  /** Whether the browser must not scroll under the finger. */
  private get holdsPages(): boolean {
    return ['select', 'handle', 'pan', 'pinch'].includes(this.gesture.kind)
  }

  private pointOf(event: MouseEvent): Point {
    const box = this.element.getBoundingClientRect()

    return { x: event.clientX - box.left, y: event.clientY - box.top }
  }

  private down(event: PointerEvent): void {
    if (event.button !== 0) return
    const at = this.pointOf(event)
    const hand = event.pointerType === 'mouse' ? 'mouse' : 'finger'
    // A second finger ends what the first one began.
    if (this.pointer !== null) return this.addFinger(event.pointerId, at)
    this.pointer = event.pointerId
    this.at = at
    const line = this.tasks.takeHandle(at)
    if (line) {
      this.element.setPointerCapture(event.pointerId)
      this.gesture = { kind: 'handle', grip: { x: at.x - line.x, y: at.y - line.y } }
      return
    }
    this.gesture = { kind: 'press', start: at, hand }
    if (hand === 'mouse' || this.tasks.swipes) this.element.setPointerCapture(event.pointerId)
    if (hand === 'finger') this.resting = setTimeout(() => this.rest(at), LONG_PRESS_MS)
  }

  private addFinger(id: number, at: Point): void {
    this.stop()
    const middle = { x: (this.at.x + at.x) / 2, y: (this.at.y + at.y) / 2 }
    if (!this.tasks.beginPinch(middle)) return
    this.element.setPointerCapture(id)
    this.gesture = { kind: 'pinch', others: new Map([[id, at]]), distance: Math.max(1, distance(this.at, at)), middle }
  }

  private pinch(gesture: Gesture & { kind: 'pinch' }): void {
    const [other] = gesture.others.values()
    const middle = { x: (this.at.x + other.x) / 2, y: (this.at.y + other.y) / 2 }
    this.tasks.pinch(distance(this.at, other) / gesture.distance, gesture.middle, middle)
  }

  private rest(at: Point): void {
    if (this.gesture.kind !== 'press' || this.tasks.isEnlarged) return
    this.gesture = { kind: this.tasks.beginSelection(at, 'finger') ? 'select' : 'none' }
  }

  private move(event: PointerEvent): void {
    const at = this.pointOf(event)
    if (this.gesture.kind === 'pinch') {
      if (event.pointerId === this.pointer) this.at = at
      else if (this.gesture.others.has(event.pointerId)) this.gesture = { ...this.gesture, others: new Map([[event.pointerId, at]]) }
      return this.pinch(this.gesture)
    }
    if (event.pointerId !== this.pointer) {
      if (event.pointerType === 'mouse' && this.pointer === null) this.hover(at)
      return
    }
    this.at = at
    if (this.gesture.kind === 'press') this.gesture = this.begin(this.gesture, at)

    const { gesture } = this
    if (gesture.kind === 'pan') {
      this.tasks.pan({ x: at.x - gesture.last.x, y: at.y - gesture.last.y })
      this.gesture = { kind: 'pan', last: at }
    } else if (gesture.kind === 'select') {
      this.tasks.extendSelection(at)
    } else if (gesture.kind === 'handle') {
      this.tasks.moveHandle({ x: at.x - gesture.grip.x, y: at.y - gesture.grip.y })
    } else if (gesture.kind === 'swipe') {
      const time = event.timeStamp
      const trail = [...gesture.trail.filter(moment => time - moment.time < FLICK_WINDOW_MS), { at, time }]
      this.gesture = { ...gesture, trail }
      this.tasks.drag(at.x - gesture.start.x)
    }
  }

  /** What a press becomes once the hand has moved. */
  private begin(press: Gesture & { kind: 'press' }, at: Point): Gesture {
    const way = distance(press.start, at)
    if (this.tasks.isEnlarged) {
      clearTimeout(this.resting)

      return way <= SELECT_FROM ? press : { kind: 'pan', last: press.start }
    }
    if (press.hand === 'mouse') {
      if (way <= SELECT_FROM) return press

      return { kind: this.tasks.beginSelection(press.start, 'mouse') ? 'select' : 'none' }
    }
    if (way <= DRAG_FROM) return press
    clearTimeout(this.resting)
    const isSideways = Math.abs(at.x - press.start.x) > Math.abs(at.y - press.start.y)

    return isSideways && this.tasks.swipes ? { kind: 'swipe', start: press.start, trail: [] } : { kind: 'none' }
  }

  private hover(at: Point): void {
    cancelAnimationFrame(this.hovering)
    this.hovering = requestAnimationFrame(() => this.tasks.hover(at))
  }

  private up(event: PointerEvent, isDone: boolean): void {
    if (this.gesture.kind === 'pinch' && this.gesture.others.has(event.pointerId)) {
      // The finger that stays does nothing more.
      this.gesture = { kind: 'none' }
      return this.tasks.endPinch()
    }
    if (event.pointerId !== this.pointer) return
    const { gesture } = this
    const at = this.pointOf(event)
    this.pointer = null
    this.gesture = { kind: 'none' }
    clearTimeout(this.resting)
    if (gesture.kind === 'press') {
      if (isDone) this.pressed(at, gesture.hand, event.timeStamp)
    } else if (gesture.kind === 'pinch') {
      this.tasks.endPinch()
    } else if (gesture.kind === 'swipe') {
      this.tasks.release(isDone && this.turns(gesture, at, event.timeStamp))
    } else if (gesture.kind === 'select' || gesture.kind === 'handle') {
      this.tasks.endSelection()
    }
  }

  private pressed(at: Point, hand: 'mouse' | 'finger', time: number): void {
    // The second of two taps that lead back to the page has nothing to do any more.
    if (this.leftAt !== null && time - this.leftAt < DOUBLE_TAP_MS) return
    if (this.tasks.isEnlarged) {
      this.leftAt = time
      this.pressedLast = null
      return this.tasks.press(at, hand)
    }
    this.leftAt = null
    const last = this.pressedLast
    const [within, reach] = hand === 'mouse' ? [DOUBLE_CLICK_MS, SELECT_FROM] : [DOUBLE_TAP_MS, DOUBLE_TAP_REACH]
    const isSecond = last?.hand === hand && time - last.time < within && distance(last.at, at) <= reach
    this.pressedLast = isSecond ? null : { at, time, hand }
    if (isSecond) this.tasks.doublePress(at, hand)
    else this.tasks.press(at, hand)
  }

  /** Whether a swipe is far or quick enough, and still goes the way that it went. */
  private turns({ start, trail }: Gesture & { kind: 'swipe' }, at: Point, time: number): boolean {
    const way = at.x - start.x
    const [first] = trail
    const speed = first && time > first.time ? (at.x - first.at.x) / (time - first.time) : 0
    if (Math.abs(speed) > FLICK_SPEED) return Math.sign(speed) === Math.sign(way)

    return Math.abs(way) > this.tasks.width * TURN_SHARE
  }

  private stop(): void {
    const { gesture } = this
    this.gesture = { kind: 'none' }
    clearTimeout(this.resting)
    if (gesture.kind === 'swipe') this.tasks.release(false)
    else if (gesture.kind === 'select' || gesture.kind === 'handle') this.tasks.endSelection()
  }

  private turnWheel(event: WheelEvent): void {
    if (event.ctrlKey) return this.zoomWheel(event)
    if (this.tasks.isEnlarged) {
      event.preventDefault()
      return this.tasks.pan({ x: -event.deltaX, y: -event.deltaY })
    }
    if (!this.tasks.swipes) return
    event.preventDefault()
    const step = this.wheel.stepOf(event, this.tasks.rightToLeft)
    if (step !== null) this.tasks.turn(step)
  }

  private zoomWheel(event: WheelEvent): void {
    const at = this.pointOf(event)
    if (!this.tasks.beginPinch(at)) return
    event.preventDefault()
    this.tasks.pinch(2 ** (-event.deltaY / WHEEL_DOUBLES), at, at)
    this.tasks.endPinch()
  }

  dispose(): void {
    this.listening.abort()
    clearTimeout(this.resting)
    cancelAnimationFrame(this.hovering)
  }
}
