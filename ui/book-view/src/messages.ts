/** What an app tells the engine and hears from it. Every message is plain data, so that a bridge can carry it as JSON. */

/** Stands before a character of a section. Sections count from 1 and characters from 0. */
export interface Place {
  readonly section: number
  readonly character: number
}

/** The characters from `start` up to, but not including, `end`. */
export interface Passage {
  readonly section: number
  readonly start: number
  readonly end: number
}

/** A word that a search found. */
export interface Find extends Passage {
  /** Whether it belongs to the find that somebody has stepped to, which is marked more strongly. */
  readonly chosen?: boolean
}

/** In CSS pixels, from the upper left corner of the engine's element. */
export interface Box {
  readonly left: number
  readonly top: number
  readonly width: number
  readonly height: number
}

export interface BookSection {
  readonly number: number
  /** The number of its characters. */
  readonly length: number
  /** False for a section that only a link leads to. */
  readonly linear: boolean
  /** In CSS pixels, for a page with a fixed layout. */
  readonly fixedSize: { readonly width: number; readonly height: number } | null
  /** Where a page with a fixed layout stands in its pair. */
  readonly side: 'left' | 'right' | 'center' | null
}

export interface BookChapter {
  readonly title: string
  /** Null for a heading that leads nowhere. */
  readonly place: Place | null
}

export type MarkColor = 'yellow' | 'green' | 'blue' | 'pink'

export interface BookMark extends Passage {
  readonly id: string
  readonly color: MarkColor
}

/** How the book looks. Every choice but the size is one of the values of the design. */
export interface Look {
  readonly flow: 'pages' | 'scroll'
  /** `fitting` shows two pages from 880 px on. */
  readonly pages: 'fitting' | 'one' | 'two'
  /** The size of ordinary text in CSS pixels. */
  readonly size: number
  readonly margins: 'narrow' | 'normal' | 'wide'
  readonly lines: 'printed' | 'wide' | 'wider'
  readonly paper: 'printed' | 'warm' | 'dimmed' | 'inverted'
  /** Leaves out the fonts and colors of the publisher. */
  readonly simple: boolean
  /** The font families of simple text, as CSS writes them. Those that the page around the engine declares are taken along. */
  readonly simpleFont?: string
  /** What simple text adds between letters and to the spaces between words, as shares of the size of the type. */
  readonly simpleSpacing?: { readonly letters: number; readonly words: number }
  /** Turns without a movement. Without a value the setting of the system counts. */
  readonly still?: boolean
  /** What the app needs at the lower edge of the pages for its controls, in CSS pixels. The words end above it. */
  readonly roomBelow?: number
}

/** What the engine itself says on the pages. */
export interface Wording {
  /** In the place of a section that takes longer than a second. */
  readonly loadingPage: string
  /** In the place of a page that is one picture, while that takes longer. */
  readonly loadingPicture: string
  readonly pictureFailed: string
  /** On the button that loads a picture again. */
  readonly retry: string
}

/** Where a jump leads. An element is named by its `id`, as in the target of a link. */
export type Target =
  | Place
  | { readonly section: number; readonly element: string | null }
  | { readonly share: number }
  | 'start'
  | 'end'

export type BookCommand =
  | {
    readonly type: 'open'
    /** The address that holds the prepared files, with a slash at its end. */
    readonly files: string
    readonly title: string
    /** A language tag, for books whose sections name none. */
    readonly language: string | null
    readonly rightToLeft: boolean
    readonly sections: readonly BookSection[]
    readonly chapters: readonly BookChapter[]
    readonly look: Look
    readonly marks: readonly BookMark[]
    readonly at: Target
    /** Lets a hand enlarge pictures, tables that were made narrower, and pages that are one picture or laid out as a whole. */
    readonly enlarges?: boolean
    /** The words of the app for what is not there. Those that are left out are English. */
    readonly wording?: Partial<Wording>
  }
  /** A small picture of the cover, which stands in the place of the large one while that is on its way. */
  | { readonly type: 'cover'; readonly address: string | null }
  /** The files have another address from now on. What is shown stays. */
  | { readonly type: 'files'; readonly files: string }
  | { readonly type: 'look'; readonly look: Look }
  | { readonly type: 'marks'; readonly marks: readonly BookMark[] }
  /** The finds of a search, which are outlined. */
  | { readonly type: 'finds'; readonly finds: readonly Find[] }
  | { readonly type: 'go'; readonly to: Target }
  /** 1 turns to the next pages in reading order and -1 back. */
  | { readonly type: 'turn'; readonly by: 1 | -1 }
  /** A key that the app received, by its name in the DOM. */
  | { readonly type: 'key'; readonly key: string; readonly shift: boolean }
  /** Selects a passage, or ends the selection and the word cursor. */
  | { readonly type: 'select'; readonly passage: Passage | null }
  /** The mark whose bar is open, which is outlined. */
  | { readonly type: 'choose'; readonly mark: string | null }
  /** Loads the sections in sight again that have failed, and the pictures that have failed in them. */
  | { readonly type: 'retry' }
  /** Gives the keys to the pages. */
  | { readonly type: 'focus' }

/** What brought the place about. Only a turn and a scroll tell where somebody reads. */
export type PlaceCause = 'open' | 'jump' | 'turn' | 'scroll' | 'layout'

export type Hand = 'mouse' | 'finger' | 'keys'

export interface ShownPage {
  /** The first character of the page, and the end of its last one. */
  readonly start: Place
  readonly end: Place
  /** What it says, with a line for each paragraph and the names of its pictures, for a screen reader outside of the view. */
  readonly text: string
  readonly box: Box
}

/** The characters beside a place or passage, by which it is found again in another edition of the text. */
export interface Surroundings {
  readonly before: string
  readonly after: string
}

export interface NoteRun {
  readonly text: string
  readonly bold: boolean
  readonly italic: boolean
  readonly raised: boolean
}

/** A paragraph of a note. */
export type NoteParagraph = readonly NoteRun[]

/** What a hand can enlarge. A `page` is laid out as a whole. */
export type EnlargedPart = 'picture' | 'table' | 'page'

export type BookEvent =
  /** The engine takes commands. */
  | { readonly type: 'ready' }
  /** A part of the pages is shown larger from now on, or none any more. It leads to no other place. */
  | { readonly type: 'enlarged'; readonly part: EnlargedPart | null }
  | {
    readonly type: 'place'
    readonly by: PlaceCause
    /** The first character in sight. */
    readonly start: Place
    /** Behind the last character in sight. At the end of a section it is the section's length, not the start of the next one. */
    readonly end: Place
    /** A character in sight that stays there when the size or the look of the pages changes. */
    readonly held: Place
    /** The share of the book before `start`, and up to `end`, from 0 to 1. */
    readonly share: { readonly start: number; readonly end: number }
    /** The index of the chapter that `held` lies in, or null before the first one: after a jump that of its target. */
    readonly chapter: number | null
    /** In reading order. One that fills the window while the text scrolls. */
    readonly pages: readonly ShownPage[]
    readonly around: Surroundings
  }
  /** Somebody turned past the first or the last page. */
  | { readonly type: 'edge'; readonly side: 'start' | 'end' }
  /** A press on nothing in particular. */
  | { readonly type: 'tap'; readonly zone: 'left' | 'middle' | 'right'; readonly hand: Hand }
  | {
    readonly type: 'selection'
    /** Null when nothing is selected any more. */
    readonly selected: (Passage & {
      readonly text: string
      readonly around: Surroundings
      readonly box: Box
      readonly hand: Hand
      /** False while the hand still changes it. */
      readonly settled: boolean
      /** The Enter key asks for the bar. */
      readonly asked: boolean
    }) | null
  }
  /** The keys lead the word cursor to a word, or select up to it. */
  | { readonly type: 'cursor'; readonly word: string; readonly selected: number }
  | { readonly type: 'mark'; readonly mark: string; readonly box: Box; readonly hand: Hand }
  | {
    readonly type: 'note'
    readonly from: Place
    readonly to: Place
    /** The label of the pressed link, such as a number. */
    readonly label: string
    readonly content: readonly NoteParagraph[]
    readonly box: Box
    readonly hand: Hand
  }
  | {
    readonly type: 'link'
    readonly from: Place
    /** Leads to another place of the book, or out of it. */
    readonly to: { readonly section: number; readonly element: string | null } | { readonly address: string }
    readonly label: string
    readonly box: Box
    readonly hand: Hand
  }
  /** What became of the sections in sight. */
  | { readonly type: 'section'; readonly section: number; readonly state: 'loading' | 'shown' | 'failed' }
  /** How many pictures in sight are named as on their way or have failed, whenever that changes and when another try has failed. */
  | { readonly type: 'pictures'; readonly loading: number; readonly failed: number }
  /** A key that the pages have no use for, while they have the focus. */
  | {
    readonly type: 'key'
    readonly key: string
    readonly shift: boolean
    readonly control: boolean
    readonly alt: boolean
    readonly meta: boolean
  }

export type BookEventOf<Type extends BookEvent['type']> = Extract<BookEvent, { readonly type: Type }>
export type BookCommandOf<Type extends BookCommand['type']> = Extract<BookCommand, { readonly type: Type }>
