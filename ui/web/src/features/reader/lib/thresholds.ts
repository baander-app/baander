/** In such a window the reader covers the application: a phone, also held sideways. */
export const COVERS_APP = '(max-width: 767px), (max-height: 479px)'

/** In such a window a note comes in a sheet from below. */
export const NARROW_WINDOW = '(max-width: 767px)'

/**
 * From this width of the reader on two pages stand side by side, and the panel stands beside the pages, which keep
 * 560 px then, in px.
 */
export const WIDE_READER = 880

/** Below this width of the pages the upper bar leaves the download and full screen to the panel View, in px. */
export const TOOLBAR_ROOM = 600

/**
 * From these widths of the pages on the upper bar has words in the place of icons: first for the search, the lists and
 * View, and then for all. The name of the issue or book keeps about 200 px beside them.
 */
export const FIRST_WORDS_FROM = 560
export const ALL_WORDS_FROM = 760

/** Below this width of the pages an issue shows the way back above the lower bar, and the lower bar of a book has two rows, in px. */
export const ONE_ROW_FROM = 720

/** So many turns after a jump nobody wants to go back any more. */
export const FORGETS_JUMPS_AFTER = 5

/** The sign of a bookmark on a page, and its distance from the page's outer edge, in px. */
export const SIGN_WIDTH = 20
export const SIGN_HEIGHT = 32
export const SIGN_INSET = 12

/** The distance from the edges of the stage at which a word counts as in sight, in px. It keeps clear of the bars. */
export const SIGHT_EDGE = 64

export const HIDE_CONTROLS_AFTER_MS = 3000

/** Who looks at a place for so long reads there, also without a turn. */
export const STAYS_AFTER_MS = 20_000
