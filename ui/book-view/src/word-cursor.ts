import type { Box } from './messages.ts'
import { linesOf, middleOf } from './geometry.ts'
import type { SectionDocument } from './section-document.ts'
import type { Word } from './words.ts'

type Move = 'next' | 'previous' | 'lineAfter' | 'lineBefore' | 'lineStart' | 'lineEnd'

const HORIZONTAL: Readonly<Record<string, Move>> = {
  ArrowRight: 'next',
  ArrowLeft: 'previous',
  ArrowDown: 'lineAfter',
  ArrowUp: 'lineBefore',
  Home: 'lineStart',
  End: 'lineEnd',
}
const RIGHT_TO_LEFT: Readonly<Record<string, Move>> = { ...HORIZONTAL, ArrowRight: 'previous', ArrowLeft: 'next' }
/** The lines of vertical text follow one another from right to left. */
const VERTICAL: Readonly<Record<string, Move>> = {
  ...HORIZONTAL,
  ArrowDown: 'next',
  ArrowUp: 'previous',
  ArrowLeft: 'lineAfter',
  ArrowRight: 'lineBefore',
}

/** What a key does to the word cursor, or null when it does nothing: the arrows lead the way that they point. */
export function moveOf(key: string, section: SectionDocument): Move | null {
  const keys = section.isVertical ? VERTICAL : section.readsLeft ? RIGHT_TO_LEFT : HORIZONTAL

  return Object.hasOwn(keys, key) ? keys[key] : null
}

export const goesOn = (move: Move) => move === 'next' || move === 'lineAfter'

/** The word that a move leads to, or null at the end of the section. */
export function wordAfter(move: Move, from: Word, section: SectionDocument): Word | null {
  const { words, isVertical } = section
  if (move === 'next') return words.next(from)
  if (move === 'previous') return words.previous(from)

  const lineOf = (word: Word): Box | undefined => section.linesOf(word.start, word.end)[0]
  const isSame = (one: Box, other: Box) => linesOf([one, other], isVertical, box => section.pageOf(box)).length === 1
  const step = (word: Word) => goesOn(move) || move === 'lineEnd' ? words.next(word) : words.previous(word)
  const own = lineOf(from)
  if (!own) return step(from)

  /** The last word that `goes` holds for, one after the other. */
  let last = from
  let next = step(from)
  while (next) {
    const line = lineOf(next)
    if (line && !isSame(own, line)) break
    if (line) last = next
    next = step(next)
  }
  if (move === 'lineStart' || move === 'lineEnd') return last
  const line = next && lineOf(next)
  if (!next || !line) return null

  const along = (box: Box) => isVertical ? middleOf(box).y : middleOf(box).x
  let nearest = next
  let distance = Math.abs(along(line) - along(own))
  for (let word = step(next); word; word = step(word)) {
    const box = lineOf(word)
    if (!box) continue
    if (!isSame(line, box)) break
    const away = Math.abs(along(box) - along(own))
    if (away < distance) [nearest, distance] = [word, away]
  }

  return nearest
}
