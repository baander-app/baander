import { useEffect } from 'react'
import { create } from 'zustand'
import type { ReaderHands } from '@/shared/components/keyboard-shortcuts-help'
import { withStoreDebug } from '@/shared/stores/debug'
import { withNoopGuard } from '@/shared/stores/with-noop-guard'
import { handsOf, type Read } from '../lib/gestures'

interface OpenReaderState {
  /** What is read, or null while no reader is open. */
  reads: Read | null
  setReads: (reads: Read | null) => void
}

export const useOpenReaderStore = create<OpenReaderState>()(
  withStoreDebug('reader.open-reader', withNoopGuard(set => ({
    reads: null,
    setReads: reads => set({ reads }),
  }))),
)

/** Tells the help of the application what is read, as long as the reader is open. */
export function useOpenReader(reads: Read): void {
  useEffect(() => {
    const { setReads } = useOpenReaderStore.getState()
    setReads(reads)

    return () => setReads(null)
  }, [reads])
}

/** What keys and mouse do in the open reader, or null while there is none. */
export function useReaderHands(): ReaderHands | null {
  const reads = useOpenReaderStore(state => state.reads)

  return reads && handsOf(reads)
}
