import { readFileSync } from 'node:fs'
import { ARABIC, PICTURE_LEFT, PICTURE_RIGHT, VERTICAL } from '../../../../book-view/tests/browser/sample'

/** A prepared file of a book and how it is sent. */
export interface SampleFile {
  type: string
  body: string | Buffer
}

export interface SampleSection {
  length: number
  linear: boolean
  size: [number, number] | null
  side: 'left' | 'right' | 'center' | null
}

export interface SampleChapter {
  title: string
  depth: number
  place: { section: number; character: number } | null
}

export interface SampleText {
  title: string
  authors: string[]
  language: string
  rightToLeft: boolean
  sections: SampleSection[]
  chapters: SampleChapter[]
  files: Map<string, SampleFile>
}

const engineFile = (name: string) => readFileSync(`${import.meta.dirname}/../../../../book-view/tests/sample-book/${name}`)

const xhtml = (language: string, body: string): SampleFile => ({
  type: 'application/xhtml+xml',
  body: `<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops" lang="${language}"><head><title>Page</title><link rel="stylesheet" href="s/1.css"/></head><body>${body}</body></html>`,
})

/** What the server counts: a run of white space as one character, and a picture as one. */
function lengthOf(body: string): number {
  return body.replace(/<svg.*?<\/svg>|<img[^>]*>/gs, 'x').replace(/<[^>]+>/g, '').replace(/\s+/g, ' ').trim().length
}

const STYLE = `
  body { margin: 0; font-family: Georgia, serif; line-height: 1.5 }
  h1 { margin: 2em 0 1em; font-size: 1.6em; color: #7a1f1f; text-align: center }
  p { margin: 0; text-indent: 1.4em; text-align: justify }
  h1 + p { text-indent: 0 }
  aside { margin-top: 2em; font-size: .85em }
`

const COVER = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 600 900" width="600" height="900"><rect width="600" height="900" fill="#17324d"/><circle cx="300" cy="300" r="110" fill="#f2c14e"/><path d="M270 410h60l40 330H230z" fill="#f5f1e6"/><text x="300" y="830" font-size="56" fill="#f5f1e6" text-anchor="middle" font-family="serif">Fyrmesteren</text></svg>`

const SENTENCES = [
  'The road went north along the water, and nobody had cleared it since the first snow.',
  'She counted the poles beside it as she had done when she was a child, and lost count at the same bend.',
  'Behind the dunes the lighthouse stood dark, although it was long past four.',
  'A dog came out of the last farm, looked at her and went in again without a sound.',
  'In the harbour the boats lay close together, as sheep do in bad weather.',
  'The keeper had written that the lamp was in order and that he needed nothing.',
  'It was the first letter from him in eleven years, and it had no date.',
]

/** Paragraphs that differ, so that a place in the text can be told from another one. */
function paragraphs(chapter: number, count: number): string {
  return Array.from({ length: count }, (_, index) => {
    const words = Array.from({ length: 4 }, (__, step) => SENTENCES[(index * 3 + step + chapter) % SENTENCES.length])

    return `<p>${words.join(' ')}</p>`
  }).join('\n')
}

const NOTE = '<a id="r1" href="#n1" epub:type="noteref" role="doc-noteref"><sup>1</sup></a>'
const CHAPTERS = [
  {
    title: 'The Road North',
    body: `<h1>The Road North</h1>
<p>The letter came on a Tuesday.${NOTE} It told of <a href="4.xhtml#lamp">the lamp</a> and of <a data-outside="https://books.baander.app/fyr?side=2">a museum on the coast</a>.</p>
${paragraphs(0, 14)}
<aside id="n1" epub:type="footnote" role="doc-footnote"><p><a href="#r1" role="doc-backlink">1</a> The post came on <em>Tuesdays</em> only. Ove Sprogøe carried it.</p></aside>`,
  },
  { title: 'The Harbour', body: `<h1>The Harbour</h1>\n${paragraphs(1, 22)}` },
  { title: 'The Lamp', body: `<h1 id="lamp">The Lamp</h1>\n${paragraphs(2, 18)}\n<p>Nobody but the glassblower had touched it.</p>` },
]

/** A book of a cover and three chapters, the first of which has a note and two links. */
export function lighthouse(): SampleText {
  const bodies = [COVER, ...CHAPTERS.map(({ body }) => body)]

  return {
    title: 'Fyrmesteren',
    authors: ['Ghita Nørby'],
    language: 'en',
    rightToLeft: false,
    sections: bodies.map(body => ({ length: lengthOf(body), linear: true, size: null, side: null })),
    chapters: [
      { title: 'Part one', depth: 0, place: null },
      ...CHAPTERS.map(({ title }, index) => ({ title, depth: 1, place: { section: index + 2, character: 0 } })),
    ],
    files: new Map([
      ...bodies.map((body, index) => [`${index + 1}.xhtml`, xhtml('en', body)] as const),
      ['s/1.css', { type: 'text/css', body: STYLE }],
    ]),
  }
}

/** The same book, whose cover is a file of its own. */
export function withCoverFile(): SampleText {
  const text = lighthouse()
  const files = new Map(text.files)
  files.set('1.xhtml', xhtml('en', '<div><img src="r/1.svg" alt="A lighthouse at night"/></div>'))
  files.set('r/1.svg', { type: 'image/svg+xml', body: COVER })

  return { ...text, files }
}

/** The files of the engine's own sample that its sections ask for, with one of them as the first section. */
function engineSample(numbers: readonly number[]): SampleText['files'] {
  return new Map([
    ...numbers.map((number, index) => [`${index + 1}.xhtml`, { type: 'application/xhtml+xml', body: engineFile(`${number}.xhtml`) }] as const),
    ...[1, 2, 3, 4, 5, 6].map(number => [`s/${number}.css`, { type: 'text/css', body: engineFile(`s/${number}.css`) }] as const),
    ...[2, 3, 4].map(number => [`r/${number}.svg`, { type: 'image/svg+xml', body: engineFile(`r/${number}.svg`) }] as const),
  ])
}

export function arabic(): SampleText {
  return {
    title: 'بائعة الكبريت الصغيرة',
    authors: ['H. C. Andersen'],
    language: 'ar',
    rightToLeft: true,
    sections: [{ length: ARABIC.length, linear: true, size: null, side: null }],
    chapters: [{ title: 'بائعة الكبريت', depth: 0, place: { section: 1, character: 0 } }],
    files: engineSample([7]),
  }
}

export function japanese(): SampleText {
  return {
    title: 'マッチ売りの少女',
    authors: ['H. C. Andersen'],
    language: 'ja',
    rightToLeft: true,
    sections: [{ length: VERTICAL.length, linear: true, size: null, side: null }],
    chapters: [{ title: 'マッチ売りの少女', depth: 0, place: { section: 1, character: 0 } }],
    files: engineSample([6]),
  }
}

/** Two pages with a fixed layout. */
export function pictures(): SampleText {
  return {
    title: 'Sneen',
    authors: ['H. C. Andersen'],
    language: 'da',
    rightToLeft: false,
    sections: [PICTURE_LEFT, PICTURE_RIGHT].map(({ length, side }) => ({ length, linear: true, size: [600, 800], side })),
    chapters: [],
    files: engineSample([4, 5]),
  }
}
