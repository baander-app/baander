import type { MemberMark } from './marks'

/** A mark with the name of its place, such as "Page 12". */
export interface PlacedMark extends Pick<MemberMark, 'kind' | 'text' | 'note'> {
  place: string
}

function asLines({ kind, place, text, note }: PlacedMark): string {
  return [
    kind === 'bookmark' ? `${place}, bookmark` : place,
    text && `“${text}”`,
    note && `Note: ${note}`,
  ].filter(Boolean).join('\n')
}

/** All marks of an issue or a book as one text, each with its place, its passage and its note. */
export function marksAsText(title: string, marks: readonly PlacedMark[]): string {
  return [title, ...marks.map(asLines)].join('\n\n')
}
