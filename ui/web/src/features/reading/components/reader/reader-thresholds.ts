/** Two pages stand side by side from this width of the reader, in px. */
export const TWO_PAGES_FROM = 900

/** Below this width of the window the panel covers the pages. */
export const COVERS_PAGES = '(max-width: 767px)'

/** Below this width of the pages the upper bar leaves the download and full screen to the menu, in px. */
export const TOOLBAR_ROOM = 600

/** The sign of a bookmark on a page, and its distance from the page's outer edge, in px. */
export const SIGN_WIDTH = 20
export const SIGN_HEIGHT = 32
export const SIGN_INSET = 12

/** The largest zoom, as a multiple of the fitted size. */
export const MAX_ZOOM = 4

/** The zoom of a double tap or double click on a page that fits. */
export const TAP_ZOOM = 2.5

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

/** The distance from the edges of the stage at which a word counts as in sight, in px. It keeps clear of the bars. */
export const SIGHT_EDGE = 64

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

export const HIDE_CONTROLS_AFTER_MS = 3000
