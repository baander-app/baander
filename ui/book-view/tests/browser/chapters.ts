import type { BookSection } from '../../src/messages.ts'

/** The paragraphs of twelve chapters, whose heights nobody guesses. */
const SIZES = [40, 63, 88, 120, 71, 95, 133, 58, 77, 101, 49, 86]
const FIRST = 21

const paragraphsOf = (number: number) => Array.from({ length: SIZES[number - FIRST] }, (_, index) => (
  `K${number}x${index} faldt over byen, og ingen havde købt noget af den lille pige hele dagen, så hun gik videre i kulden.`
))

export function chapter(name: string): string | null {
  const number = Number(/^(\d+)\.xhtml$/.exec(name)?.[1])
  if (!(number >= FIRST && number < FIRST + SIZES.length)) return null

  return '<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml" lang="da"><head><title>Kapitel</title></head><body>'
    + `<h1>Kapitel ${number}</h1>${paragraphsOf(number).map(text => `<p>${text}</p>`).join('')}</body></html>`
}

export const CHAPTERS: readonly BookSection[] = SIZES.map((_, index) => ({
  number: FIRST + index,
  length: `Kapitel ${FIRST + index}${paragraphsOf(FIRST + index).join('')}`.length,
  linear: true,
  fixedSize: null,
  side: null,
}))
