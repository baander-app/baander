import type { HighlightRequestColor } from '@/shared/api-client/gen/endpoints'

export type HighlightColor = HighlightRequestColor

/** What a bookmark or highlight says, wherever it stands. */
export interface MemberMark {
  publicId: string
  kind: 'bookmark' | 'highlight'
  note: string | null
  /** The words of a highlight, and null for a bookmark. */
  text: string | null
  color: HighlightColor | null
}

/** The most characters that the server takes for a note. */
export const MAX_NOTE_LENGTH = 2000

export const HIGHLIGHT_COLORS: readonly HighlightColor[] = ['yellow', 'green', 'blue', 'pink']

const HIGHLIGHT_NAMES: Record<HighlightColor, string> = {
  yellow: 'Yellow highlight',
  green: 'Green highlight',
  blue: 'Blue highlight',
  pink: 'Pink highlight',
}

export function highlightName(color: HighlightColor): string {
  return HIGHLIGHT_NAMES[color]
}
