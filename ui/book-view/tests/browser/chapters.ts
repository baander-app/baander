import type { BookSection } from '../../src/messages.ts'

/** The paragraphs of twelve chapters, whose heights nobody guesses. */
const SIZES = [40, 63, 88, 120, 71, 95, 133, 58, 77, 101, 49, 86]
const FIRST = 21

const paragraphsOf = (number: number) => Array.from({ length: SIZES[number - FIRST] }, (_, index) => (
  `K${number}x${index} faldt over byen, og ingen havde købt noget af den lille pige hele dagen, så hun gik videre i kulden.`
))

/** Headings at any height of a page, some one below the other, before text, a picture or a box that stays whole. */
const HEADINGS = Array.from({ length: 36 }, (_, index) => {
  const [level, words] = [1 + index % 3, 12 + index * 37 % 90]
  const say = (count: number) => 'Ove Sprogøe læste fortællingen højt for alle i huset '.repeat(12).split(' ').slice(0, count).join(' ')
  const first = index % 5 === 4
    ? `<figure style="break-inside: avoid"><svg xmlns="http://www.w3.org/2000/svg" width="200" height="${40 + index * 2}"><rect width="200" height="300"/></svg></figure>`
    : index % 7 === 3 ? `<div style="break-inside: avoid; border: 1px solid #456"><p>${say(30)}</p></div>` : ''

  return `<h${level}>Overskrift ${index}</h${level}>${index % 6 === 5 ? `<h4>Under ${index}</h4>` : ''}${first}<p>${say(words)}</p>`
}).join('')

export function chapter(name: string): string | null {
  const number = Number(/^(\d+)\.xhtml$/.exec(name)?.[1])
  if (number === 15) {
    return '<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml" lang="da"><head><title>Overskrifter</title></head>'
      + `<body>${HEADINGS}</body></html>`
  }
  if (!(number >= FIRST && number < FIRST + SIZES.length)) return null

  return '<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml" lang="da"><head><title>Kapitel</title></head><body>'
    + `<h1>Kapitel ${number}</h1>${paragraphsOf(number).map(text => `<p>${text}</p>`).join('')}</body></html>`
}

export const WITH_HEADINGS: BookSection = {
  number: 15,
  length: HEADINGS.replace(/<svg.*?<\/svg>/g, 'x').replace(/<[^>]+>/g, '').length,
  linear: true,
  fixedSize: null,
  side: null,
}

export const CHAPTERS: readonly BookSection[] = SIZES.map((_, index) => ({
  number: FIRST + index,
  length: `Kapitel ${FIRST + index}${paragraphsOf(FIRST + index).join('')}`.length,
  linear: true,
  fixedSize: null,
  side: null,
}))
