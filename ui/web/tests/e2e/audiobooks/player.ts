// Relative, because the alias of this module leads here.
import { playSpokenItem as start } from '../../../src/features/player/services/spoken-controls'

export { spokenControls } from '../../../src/features/player/services/spoken-controls'

/**
 * No player is on this page; what it would be told stands on the document for the test to read. An
 * episode goes through the real start, which waits for its file, up to what it asks the session for.
 */
export async function playSpokenItem(itemId: string, time?: number, kind: 'book' | 'episode' = 'book'): Promise<void> {
  document.documentElement.dataset.played = `${kind} ${itemId} from ${time ?? 'where it stopped'}`
  if (kind === 'episode') await start(itemId, time, kind)
}
