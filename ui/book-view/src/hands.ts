import type { Point } from './geometry.ts'
import { WheelTurns } from './wheel-turns.ts'

/** A press becomes a drag after this many pixels, and a mouse selects sooner, since a short word is hardly wider. */
const DRAG_FROM = 10
const SELECT_FROM = 4

/** Two clicks within this time are a double click. */
const DOUBLE_CLICK_MS = 400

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
  /** An end of the selection, with what the finger is away from the line that it changes. */
  | { readonly kind: 'handle'; readonly grip: Point }
  | { readonly kind: 'none' }

/** What the hands do, without a word about how. Points are on the engine's element. */
export interface HandTasks {
  /** Whether a finger moves the pages, and not the browser the text. */
  readonly swipes: boolean
  press(at: Point, hand: 'mouse' | 'finger'): void
  /** The second of two quick clicks at one place. */
  doublePress(at: Point): void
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
  /** The last click of the mouse, until a second one has followed. */
  private clicked: Moment | null = null
  private resting: ReturnType<typeof setTimeout> | undefined
  private hovering = 0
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
    element.addEventListener('touchmove', event => { if (this.isSelecting) event.preventDefault() }, { ...options, passive: false })
    // Its own menu would come up under the finger that rests.
    element.addEventListener('contextmenu', event => { if (this.pointer !== null) event.preventDefault() }, options)
  }

  private get isSelecting(): boolean {
    return this.gesture.kind === 'select' || this.gesture.kind === 'handle'
  }

  private pointOf(event: MouseEvent): Point {
    const box = this.element.getBoundingClientRect()

    return { x: event.clientX - box.left, y: event.clientY - box.top }
  }

  private down(event: PointerEvent): void {
    if (event.button !== 0) return
    // A second finger ends what the first one began.
    if (this.pointer !== null) return this.stop()
    const at = this.pointOf(event)
    const hand = event.pointerType === 'mouse' ? 'mouse' : 'finger'
    this.pointer = event.pointerId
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

  private rest(at: Point): void {
    if (this.gesture.kind !== 'press') return
    this.gesture = { kind: this.tasks.beginSelection(at, 'finger') ? 'select' : 'none' }
  }

  private move(event: PointerEvent): void {
    const at = this.pointOf(event)
    if (event.pointerId !== this.pointer) {
      if (event.pointerType === 'mouse' && this.pointer === null) this.hover(at)
      return
    }
    if (this.gesture.kind === 'press') this.gesture = this.begin(this.gesture, at)

    const { gesture } = this
    if (gesture.kind === 'select') {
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
    if (event.pointerId !== this.pointer) return
    const { gesture } = this
    const at = this.pointOf(event)
    this.pointer = null
    this.gesture = { kind: 'none' }
    clearTimeout(this.resting)
    if (gesture.kind === 'press') {
      if (isDone) this.pressed(at, gesture.hand, event.timeStamp)
    } else if (gesture.kind === 'swipe') {
      this.tasks.release(isDone && this.turns(gesture, at, event.timeStamp))
    } else if (gesture.kind !== 'none') {
      this.tasks.endSelection()
    }
  }

  private pressed(at: Point, hand: 'mouse' | 'finger', time: number): void {
    const { clicked } = this
    const isSecond = hand === 'mouse' && clicked !== null && time - clicked.time < DOUBLE_CLICK_MS && distance(clicked.at, at) <= SELECT_FROM
    this.clicked = hand === 'mouse' && !isSecond ? { at, time } : null
    if (isSecond) this.tasks.doublePress(at)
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
    if (event.ctrlKey || !this.tasks.swipes) return
    event.preventDefault()
    const step = this.wheel.stepOf(event, this.tasks.rightToLeft)
    if (step !== null) this.tasks.turn(step)
  }

  dispose(): void {
    this.listening.abort()
    clearTimeout(this.resting)
    cancelAnimationFrame(this.hovering)
  }
}
