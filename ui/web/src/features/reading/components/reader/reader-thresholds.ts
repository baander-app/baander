/** The largest zoom, as a multiple of the fitted size. */
export const MAX_ZOOM = 4

/** The zoom of a double tap or double click on a page that fits. */
export const TAP_ZOOM = 2.5

/** The share of the stage's width that a fitted column has, which leaves 4 % at each side. */
export const COLUMN_SHARE = 0.92

/** A column that is hardly larger when it is fitted is no use, and the double tap zooms as on a picture. */
export const WORTH_FITTING = 1.15

/** The lines of a find that are lower than this cannot be read, in px. */
export const LEAST_LINE = 9

/** One press of `+` or `-`. */
export const KEY_ZOOM = 1.25

/** The exponent of the zoom per wheel pixel. */
export const WHEEL_ZOOM = 0.01

/** The most px one wheel event counts for, so that a notch of a mouse wheel zooms by 28 %. */
export const WHEEL_NOTCH = 25

/** A press becomes a drag after this many px. */
export const DRAG_FROM = 10

/** A mouse selects words after this many px, since a short word is hardly wider than a drag needs. */
export const SELECT_FROM = 4

/** A finger that rests this long on a word selects it, in ms. */
export const LONG_PRESS_MS = 500

/** How far beside a word a finger finds it, in px. */
export const FINGER_REACH = 16

/** Two taps within this time, in ms, and this distance, in px, are a double tap. */
export const DOUBLE_TAP_MS = 300
export const DOUBLE_TAP_REACH = 32

/** A slow swipe turns after this share of the width. */
export const TURN_SHARE = 0.2

/** A faster swipe turns at once, in px per ms, measured over the last `FLICK_WINDOW_MS`. */
export const FLICK_SPEED = 0.3
export const FLICK_WINDOW_MS = 80

/** How far a key moves a page that is larger than the window, as a share of the window. */
export const ARROW_STEP = 0.25
export const PAGE_STEP = 0.85

/** The gap between two sheets while a page turns, in px. */
export const SHEET_GAP = 16
