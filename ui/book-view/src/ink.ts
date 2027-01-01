import type { Box, BookMark, Find, Look } from './messages.ts'
import { scaled, type Point } from './geometry.ts'
import { INVERTED, inksOf, paperTint, type Inks } from './look.ts'
import type { SectionDocument } from './section-document.ts'

/** What lies on the words of a section. */
export interface Marks {
  readonly highlights: readonly BookMark[]
  /** The highlight whose bar is open. */
  readonly chosen: string | null
  readonly finds: readonly Find[]
}

export interface Selected {
  readonly range: { readonly start: number; readonly end: number } | null
  /** The word under the cursor of the keyboard. */
  readonly cursor: { readonly start: number; readonly end: number } | null
}

/** Lies on the words of the chosen find, whose line is thicker than that of the others, too. */
const CHOSEN_FIND_OPACITY = 0.28

function layer(styles: Partial<CSSStyleDeclaration> = {}): HTMLDivElement {
  const element = document.createElement('div')
  Object.assign(element.style, { position: 'absolute', left: '0', top: '0', width: '100%', height: '100%', pointerEvents: 'none' }, styles)

  return element
}

function at(
  { left, top, width, height }: Box,
  styles: Partial<CSSStyleDeclaration>,
  element: HTMLElement = document.createElement('div'),
): HTMLElement {
  Object.assign(element.style, {
    position: 'absolute',
    left: `${left}px`,
    top: `${top}px`,
    width: `${width}px`,
    height: `${height}px`,
    boxSizing: 'border-box',
  }, styles)

  return element
}

/**
 * The paper of a section and what is drawn on it, above the frame. The layers have the coordinates of the content and move
 * with it when a page turns.
 */
export class Ink {
  readonly layers: readonly HTMLElement[]
  /** The larger pictures once more, above the filter that inverts the frame: a second filter would lose strong colors. */
  private readonly pictures = layer()
  private readonly paper = layer({ mixBlendMode: 'multiply' })
  private readonly fills = layer()
  private readonly lines = layer()
  private readonly selection = layer()

  constructor() {
    this.layers = [this.pictures, this.paper, this.fills, this.lines, this.selection]
    for (const element of this.layers) element.setAttribute('aria-hidden', 'true')
  }

  move({ x, y }: Point): void {
    const transform = `translate(${-x}px, ${-y}px)`
    for (const element of [this.pictures, this.fills, this.lines, this.selection]) element.style.transform = transform
  }

  /** Puts the section on its paper. A page with a fixed layout is one picture and stays as printed on the inverted one. */
  setPaper(section: SectionDocument | null, frame: HTMLElement, look: Look, isFixed: boolean): void {
    const isInverted = look.paper === 'inverted' && !isFixed
    this.paper.style.background = paperTint(look) ?? 'none'
    frame.style.filter = isInverted ? INVERTED : ''
    this.pictures.replaceChildren(...(isInverted && section ? section.pictures(look.size) : []).map(picture => {
      const image = document.createElement('img')
      image.src = picture.address
      image.alt = ''

      return at(picture.box, { objectFit: picture.fit, borderRadius: picture.radius, background: '#fff' }, image)
    }))
  }

  draw(section: SectionDocument, marks: Marks, look: Look): void {
    const inks = this.inksFor(section, look)
    const fills: HTMLElement[] = []
    const strokes: HTMLElement[] = []

    for (const { id, color, start, end } of marks.highlights) {
      const boxes = this.boxesOf(section, start, end)
      const group = this.fill(boxes, inks.fill(color))
      group.dataset.highlight = id
      fills.push(group)
      strokes.push(...boxes.map(box => this.underline(box, inks.line(color), section.isVertical, id === marks.chosen)))
    }
    for (const { start, end, chosen = false } of marks.finds) {
      const boxes = this.boxesOf(section, start, end)
      if (chosen) fills.push(this.fill(boxes, { color: inks.find, opacity: CHOSEN_FIND_OPACITY }))
      strokes.push(...boxes.map(box => this.outline(box, inks.find, inks, chosen ? 'chosenFind' : 'find')))
    }
    this.fills.style.mixBlendMode = inks.blend
    this.fills.replaceChildren(...fills)
    this.lines.replaceChildren(...strokes)
  }

  drawSelection(section: SectionDocument, { range, cursor }: Selected, look: Look): void {
    const inks = this.inksFor(section, look)
    const drawn: HTMLElement[] = []
    if (range) {
      const group = this.fill(this.boxesOf(section, range.start, range.end), inks.selection)
      group.dataset.selection = ''
      drawn.push(group)
    }
    if (cursor) {
      const boxes = this.boxesOf(section, cursor.start, cursor.end)
      drawn.push(...boxes.map(box => this.outline(box, inks.cursor, inks, 'cursor')))
    }
    this.selection.replaceChildren(...drawn)
  }

  /** A page with a fixed layout stays as printed on inverted paper, and so do the colors on it. */
  private inksFor(section: SectionDocument, look: Look): Inks {
    return inksOf(section.layout?.kind === 'fixed' ? { ...look, paper: 'printed' } : look)
  }

  private boxesOf(section: SectionDocument, start: number, end: number): Box[] {
    return section.linesOf(start, end).map(line => scaled(line, section.scale))
  }

  /** The lines of a passage, faded together, since their boxes can overlap. */
  private fill(boxes: readonly Box[], { color: background, opacity }: { color: string; opacity: number }): HTMLElement {
    const group = layer({ opacity: String(opacity) })
    group.append(...boxes.map(box => at(box, { background, borderRadius: '2px' })))

    return group
  }

  /** Below the words, or at the right of vertical ones. */
  private underline(box: Box, color: string, isVertical: boolean, isChosen: boolean): HTMLElement {
    const line = `2px solid ${color}`

    return at(box, {
      [isVertical ? 'borderRight' : 'borderBottom']: line,
      ...(isChosen ? { outline: line } : {}),
    })
  }

  private outline(box: Box, color: string, { edge }: Inks, name: 'find' | 'chosenFind' | 'cursor'): HTMLElement {
    const width = name === 'chosenFind' ? 3 : 2
    const element = at(box, {
      outline: `${width}px solid ${color}`,
      outlineOffset: '1px',
      borderRadius: '2px',
      boxShadow: `0 0 0 1px ${edge}, 0 0 0 ${width + 2}px ${edge}`,
    })
    element.dataset[name] = ''

    return element
  }
}
