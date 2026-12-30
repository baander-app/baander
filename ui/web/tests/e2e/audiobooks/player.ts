/** No player is on this page; what it would be told stands on the document for the test to read. */
export async function playSpokenItem(itemId: string, time?: number, kind = 'book'): Promise<void> {
  document.documentElement.dataset.played = `${kind} ${itemId} from ${time ?? 'where it stopped'}`
}

export const spokenControls = { setPlaying: async () => undefined, endStart: async () => undefined }
