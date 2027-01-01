import type { BookCommand, BookCommandOf, BookEvent, BookEventOf } from '../../../../../book-view/src/index.ts'

/**
 * Stands for the engine in tests of what the app does with its messages: it keeps the commands and says what
 * the test wants. How the pages look and turn is tried in browsers.
 */
export class FakeBookView {
  static last: FakeBookView
  readonly commands: BookCommand[] = []
  readonly element: HTMLElement
  readonly tell: (event: BookEvent) => void
  isClosed = false

  constructor(element: HTMLElement, tell: (event: BookEvent) => void) {
    this.element = element
    this.tell = tell
    element.tabIndex = 0
    FakeBookView.last = this
    tell({ type: 'ready' })
  }

  send(command: BookCommand): void {
    this.commands.push(command)
    if (command.type === 'focus') this.element.focus()
  }

  close(): void {
    this.isClosed = true
  }

  /** The commands of a type, in their order. */
  sent<Type extends BookCommand['type']>(type: Type): BookCommandOf<Type>[] {
    return this.commands.filter((command): command is BookCommandOf<Type> => command.type === type)
  }
}

interface Pages {
  section: number
  from: number
  to: number
  /** The share of the book before the pages and up to their end. */
  share: [number, number]
  chapter?: number | null
  /** The first character, unless a jump led to another one. */
  held?: number
}

/** The event for one page in sight. */
export function seen(by: BookEventOf<'place'>['by'], { section, from, to, share, chapter = 0, held = from }: Pages): BookEventOf<'place'> {
  const [start, end] = [{ section, character: from }, { section, character: to }]

  return {
    type: 'place',
    by,
    start,
    end,
    held: { section, character: held },
    share: { start: share[0], end: share[1] },
    chapter,
    pages: [{ start, end, text: '', box: { left: 100, top: 0, width: 800, height: 900 } }],
    around: { before: '', after: '' },
  }
}

export function selected(section: number, start: number, end: number, text: string): BookEventOf<'selection'> {
  return {
    type: 'selection',
    selected: {
      section,
      start,
      end,
      text,
      around: { before: '', after: '' },
      box: { left: 200, top: 300, width: 240, height: 24 },
      hand: 'mouse',
      settled: true,
      asked: false,
    },
  }
}
