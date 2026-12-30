export interface NotePart {
  text: string
  /** The address that the text names, for a part that is one. */
  address?: string
}

/** An address up to a space, without the sign that ends the sentence around it. */
const ADDRESS = /https?:\/\/[^\s<>"]*[^\s<>"'.,;:!?)\]]/gi

/** Parts the notes of an episode into texts and web addresses. What a feed sent stays text otherwise. */
export function noteParts(notes: string): NotePart[] {
  const parts: NotePart[] = []
  let end = 0
  for (const { 0: address, index } of notes.matchAll(ADDRESS)) {
    if (!URL.canParse(address)) continue
    if (index > end) parts.push({ text: notes.slice(end, index) })
    parts.push({ text: address, address })
    end = index + address.length
  }
  if (end < notes.length) parts.push({ text: notes.slice(end) })

  return parts
}
