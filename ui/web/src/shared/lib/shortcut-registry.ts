export const ShortcutCategory = {
  Transport: 'Transport',
  Volume: 'Volume',
  Navigation: 'Navigation',
  Search: 'Search',
  MediaType: 'Media type',
  ViewMode: 'View mode',
  Queue: 'Queue & panel',
  Reading: 'Open issue or book',
  General: 'General',
  ListNav: 'List navigation',
} as const

export type ShortcutCategory = (typeof ShortcutCategory)[keyof typeof ShortcutCategory]

/** Key display strings per platform: key names joined with "+", such as "Cmd+K", and with " or " between alternatives. */
export interface PlatformKeys {
  mac: string
  default: string
}

export interface ShortcutEntry {
  id: string
  category: ShortcutCategory
  keys: PlatformKeys
  description: string
  /** Key matcher: returns true if this KeyboardEvent matches the shortcut */
  matches: (e: KeyboardEvent) => boolean
  /** Action to dispatch when the shortcut fires */
  action?: (e: KeyboardEvent) => void
  /** Predicate to enable/disable at runtime (e.g. only when track playing) */
  enabled?: () => boolean
  /** If true, hide from the cheat-sheet overlay (e.g. duplicates) */
  hidden?: boolean
  /** Whether an open issue or book has another use for the key, or the shortcut none there. */
  restsInReader?: boolean
  /** Whether it does nothing in an open issue or book that has no words, such as a comic. */
  needsWords?: boolean
}

// ── Internal store ──

const registry = new Map<string, ShortcutEntry>()

// ── Platform detection ──

let _isMac: boolean | undefined

export function isPlatformMac(): boolean {
  if (_isMac !== undefined) return _isMac
  if (typeof navigator === 'undefined') return false
  _isMac = /Mac|iPod|iPhone|iPad/.test(navigator.platform ?? navigator.userAgent)
  return _isMac
}

/** Reset platform cache (useful for testing). */
export function resetPlatformCache(): void {
  _isMac = undefined
}

// ── Registry API ──

export function registerShortcut(entry: ShortcutEntry): void {
  registry.set(entry.id, entry)
}

export function unregisterShortcut(id: string): void {
  registry.delete(id)
}

export function clearRegistry(): void {
  registry.clear()
}

/**
 * The shortcuts that the help lists, in the order of their categories.
 *
 * @param reader puts the keys of the open issue or book first, and leaves out those that rest there
 */
export function getShortcutsByCategory(reader: { hasWords: boolean } | null = null): Map<ShortcutCategory, ShortcutEntry[]> {
  const map = new Map<ShortcutCategory, ShortcutEntry[]>()
  if (reader) map.set(ShortcutCategory.Reading, [])

  for (const cat of Object.values(ShortcutCategory)) {
    if (!map.has(cat)) map.set(cat, [])
  }

  for (const entry of registry.values()) {
    if (entry.hidden || (reader && (entry.restsInReader || (entry.needsWords && !reader.hasWords)))) continue
    const list = map.get(entry.category)
    if (list) {
      list.push(entry)
    }
  }

  return map
}

export function getShortcutDisplay(id: string): PlatformKeys | null {
  const entry = registry.get(id)
  return entry?.keys ?? null
}

export function getAllShortcuts(): ShortcutEntry[] {
  return Array.from(registry.values())
}

export function getShortcut(id: string): ShortcutEntry | undefined {
  return registry.get(id)
}

// ── Key display parsing ──

/**
 * Split a key display string into its keys, one per <kbd> element. Keys are named in
 * words and joined with "+", such as "Cmd+ArrowRight" or "Shift+Enter"; the
 * cheat-sheet decides which names it draws as icons.
 */
export function parseKeyDisplay(display: string): string[] {
  if (!display) return []

  return display.split('+').map((key) => key.trim())
}

/** The keys of each alternative in a key display string, such as "Home or End". */
export function parseKeyAlternatives(display: string): string[][] {
  return display.split(' or ').map(parseKeyDisplay)
}
