import type { SectionText } from '../../../../../book-view/src/index.ts'

/** What two lines of a narrow list hold, in characters. */
const TWO_LINES = 90

/**
 * The first words at a place of a section, which tell a bookmark there from the others.
 *
 * @param chapter the heading that the list names already
 */
export function firstWords(text: SectionText, character: number, chapter: string | null): string {
  const lines = text.passage(character, character + 2 * TWO_LINES).split('\n')
  if (lines.length > 1 && lines[0] === chapter) lines.shift()
  // A picture between two words leaves both spaces.
  const words = [...lines.join(' ').replaceAll(/ {2,}/g, ' ')]
  if (words.length <= TWO_LINES) return words.join('')
  const space = words.lastIndexOf(' ', TWO_LINES)

  // Japanese and Chinese have no spaces to end at.
  return `${words.slice(0, space > TWO_LINES / 2 ? space : TWO_LINES).join('')}…`
}
