/** One size of the text larger or smaller, or with 0 the ordinary one. */
const SIZE_KEYS: Partial<Record<string, 1 | -1 | 0>> = { '+': 1, '=': 1, '-': -1, '0': 0 }

/** The step that a key asks for, or null where it asks for none. */
export function sizeStepOf(key: string): 1 | -1 | 0 | null {
  return SIZE_KEYS[key] ?? null
}
