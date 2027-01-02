// Only the rules. A browser asks for the file of a rule when it draws text with it.
import '@fontsource-variable/literata'
import '@fontsource-variable/literata/wght-italic.css'
import '@fontsource-variable/atkinson-hyperlegible-next'
import '@fontsource-variable/atkinson-hyperlegible-next/wght-italic.css'
import type { Look } from '../../../../../book-view/src/index.ts'
import type { BookLook } from '../stores/book-look-store'

type SimpleType = Pick<Look, 'simpleFont' | 'simpleSpacing'>

/** More than 3.5 times as much between words as between letters, so that words stay apart where their letters do. */
const WIDE = { letters: 0.05, words: 0.18 }

/**
 * The fonts and the spacing of simple text.
 *
 * @param interfaceFonts the fonts of the interface in the language of the book, for the characters that a face lacks
 */
export function simpleType(typeface: BookLook['typeface'], interfaceFonts: string): SimpleType {
  switch (typeface) {
    case 'serif': return { simpleFont: `"Literata Variable", ${interfaceFonts}` }
    case 'readable': return { simpleFont: `"Atkinson Hyperlegible Next Variable", ${interfaceFonts}`, simpleSpacing: WIDE }
    case 'sans': return { simpleFont: interfaceFonts }
  }
}
