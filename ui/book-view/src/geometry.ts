import type { Box } from './messages.ts'

export interface Point {
  readonly x: number
  readonly y: number
}

export interface Size {
  readonly width: number
  readonly height: number
}

export function clamp(value: number, low: number, high: number): number {
  return Math.max(low, Math.min(value, high))
}

export function boxOf({ left, top, width, height }: Box): Box {
  return { left, top, width, height }
}

export function moved({ left, top, width, height }: Box, { x, y }: Point): Box {
  return { left: left + x, top: top + y, width, height }
}

export function scaled({ left, top, width, height }: Box, scale: number): Box {
  return { left: left * scale, top: top * scale, width: width * scale, height: height * scale }
}

export function around(boxes: readonly Box[]): Box {
  const left = Math.min(...boxes.map(box => box.left))
  const top = Math.min(...boxes.map(box => box.top))
  const right = Math.max(...boxes.map(box => box.left + box.width))
  const bottom = Math.max(...boxes.map(box => box.top + box.height))

  return { left, top, width: right - left, height: bottom - top }
}

export function middleOf({ left, top, width, height }: Box): Point {
  return { x: left + width / 2, y: top + height / 2 }
}

export function overlaps(one: Box, other: Box): boolean {
  return one.left < other.left + other.width && other.left < one.left + one.width
    && one.top < other.top + other.height && other.top < one.top + one.height
}

/** How far a point is outside of a box, on the axis where it is farther. */
export function distanceTo({ left, top, width, height }: Box, { x, y }: Point): Point {
  return {
    x: Math.max(left - x, 0, x - left - width),
    y: Math.max(top - y, 0, y - top - height),
  }
}

/** The part of the smaller box that two boxes of one line share across the line, for letters of about the same size. */
const SAME_LINE = 0.6
const SAME_SIZE = 1.9

function standInLine(line: Box, next: Box, isVertical: boolean): boolean {
  const [start, size, nextStart, nextSize] = isVertical
    ? [line.left, line.width, next.left, next.width]
    : [line.top, line.height, next.top, next.height]
  const shared = Math.min(start + size, nextStart + nextSize) - Math.max(start, nextStart)
  const smaller = Math.min(size, nextSize)

  return shared >= smaller * SAME_LINE && Math.max(size, nextSize) <= smaller * SAME_SIZE
}

/**
 * Joins the boxes of words into one for each line. A large initial stands beside several lines and stays apart, and so
 * do the parts of a line that a page break divides, because `pageOf` tells them apart.
 */
export function linesOf(boxes: readonly Box[], isVertical: boolean, pageOf: (box: Box) => number): Box[] {
  const lines: Box[] = []
  for (const box of boxes) {
    const line = lines.at(-1)
    if (line && pageOf(line) === pageOf(box) && standInLine(line, box, isVertical)) {
      lines[lines.length - 1] = around([line, box])
    } else {
      lines.push(boxOf(box))
    }
  }

  return lines
}
