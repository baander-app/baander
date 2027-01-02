import { useEffect } from 'react'
import { create } from 'zustand'
import type { ReaderHands } from '@/shared/components/keyboard-shortcuts-help'
import { withStoreDebug } from '@/shared/stores/debug'
import { withNoopGuard } from '@/shared/stores/with-noop-guard'
import { handsOf, type Read } from '../lib/gestures'

interface OpenReaderState {
  /** What is read, or null while no reader is open. */
  reads: Read | null
  /** Whether two pages stand side by side. */
  isPair: boolean
  setReads: (reads: Read | null, isPair?: boolean) => void
}

export const useOpenReaderStore = create<OpenReaderState>()(
  withStoreDebug('reader.open-reader', withNoopGuard(set => ({
    reads: null,
    isPair: false,
    setReads: (reads, isPair = false) => set({ reads, isPair }),
  }))),
)

/** Tells the help of the application what is read, as long as the reader is open. */
export function useOpenReader(reads: Read, isPair: boolean): void {
  useEffect(() => {
    const { setReads } = useOpenReaderStore.getState()
    setReads(reads, isPair)

    return () => setReads(null)
  }, [reads, isPair])
}

/** What keys and mouse do in the open reader, or null while there is none. */
export function useReaderHands(): ReaderHands | null {
  const reads = useOpenReaderStore(state => state.reads)

  return reads && handsOf(reads)
}
