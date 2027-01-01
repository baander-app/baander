/** The wheel turns one page after this many pixels. A touchpad goes on sending for a while, until it rests this long. */
const TURN = 40
const REST_MS = 140
/** One event of a mouse wheel is this much, and comes this long after the one before; a touchpad sends more often. */
const NOTCH = 100
const NOTCH_MS = 30
const LINE_PX = 16

/** What the count needs of a wheel event. */
export type WheelMove = Pick<WheelEvent, 'deltaX' | 'deltaY' | 'deltaMode' | 'timeStamp'>

/** Counts one turn for each notch of a mouse wheel, and for each swipe on a touchpad. */
export class WheelTurns {
  private sum = 0
  private last = 0
  private hasTurned = false

  /** The step that an event completes, or null. Sideways it follows the way that the pages go. */
  stepOf({ deltaX, deltaY, deltaMode, timeStamp }: WheelMove, rightToLeft: boolean): 1 | -1 | null {
    const isSideways = Math.abs(deltaX) > Math.abs(deltaY)
    // DOM_DELTA_LINE, which a worker and a test without a browser do not name.
    const unit = deltaMode === 1 ? LINE_PX : 1
    const delta = (isSideways ? deltaX * (rightToLeft ? -1 : 1) : deltaY) * unit
    const pause = timeStamp - this.last
    if (pause > REST_MS || Math.sign(delta) !== Math.sign(this.sum)) {
      this.sum = 0
      this.hasTurned = false
    }
    this.sum += delta
    this.last = timeStamp
    const isNotch = Math.abs(delta) >= NOTCH && pause > NOTCH_MS
    if ((this.hasTurned && !isNotch) || Math.abs(this.sum) < TURN) return null
    this.sum = Math.sign(delta)
    this.hasTurned = true

    return delta > 0 ? 1 : -1
  }
}
