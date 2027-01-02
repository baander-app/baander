import type { Point } from '@/features/reader/lib/geometry'
import { around, wordAt, type Box, type PageText } from './word-selection'

/** How far apart the sides of two paragraphs of one column are, in ten-thousandths of the page: an indent, or ragged lines. */
const SAME_SIDE = 200

/** A finger beside a line means that one, in ten-thousandths of the page. */
const REACH = { x: 150, y: 150 }

export interface Column {
  /** The sides, in ten-thousandths of the page's width. */
  readonly left: number
  readonly right: number
  /** The middle and the height of the line under the point, in ten-thousandths of the page's height. */
  readonly line: number
  readonly lineHeight: number
}

function paragraphs({ words }: PageText): Box[] {
  const blocks = new Map<number, Box[]>()
  for (const { block, box } of words) blocks.set(block, [...blocks.get(block) ?? [], box])

  return [...blocks.values()].map(around)
}

/** Whether a paragraph stands in a column: both sides agree, or one does and it is the shorter one. */
export function isWithin([left, , right]: Box, column: Pick<Column, 'left' | 'right'>): boolean {
  const isInside = left >= column.left - SAME_SIDE && right <= column.right + SAME_SIDE

  return isInside && (Math.abs(left - column.left) <= SAME_SIDE || Math.abs(right - column.right) <= SAME_SIDE)
}

/**
 * The column of text under a point. It is as wide as the paragraph there, together with those above and below it that
 * have the same sides. A paragraph of one short line is narrower than its column, which the next wider one tells then.
 *
 * @param point in ten-thousandths of the page
 * @returns null where no words stand
 */
export function columnUnder(text: PageText, point: Point): Column | null {
  const word = wordAt(text, point, REACH)
  if (word === null) return null
  const { block } = text.words[word]
  const own = around(text.words.filter(other => other.block === block).map(({ box }) => box))
  const [, top, , bottom] = text.lines.find(({ first, last }) => word >= first && word <= last)!.box
  const all = paragraphs(text)

  let column = { left: own[0], right: own[2] }
  const isOneLine = new Set(text.words.filter(other => other.block === block).map(({ line }) => line)).size === 1
  const [wider] = all
    .filter(([left, , right]) => isOneLine && Math.abs(left - own[0]) <= SAME_SIDE && right > own[2] + SAME_SIDE)
    .sort((one, other) => one[2] - other[2])
  if (wider) column = { left: wider[0], right: wider[2] }
  for (const box of all) {
    if (isWithin(box, column)) column = { left: Math.min(column.left, box[0]), right: Math.max(column.right, box[2]) }
  }

  return { ...column, line: (top + bottom) / 2, lineHeight: bottom - top }
}
