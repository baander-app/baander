import { create } from 'zustand'
import { withStoreDebug } from '@/shared/stores/debug'
import { withNoopGuard } from '@/shared/stores/with-noop-guard'

interface DownloadsRuntimeState {
  /** Why an offline viewing report never reached the server. */
  replayNotice: string | null
  /** The downloads whose transfer the desktop app refused to start. */
  refusedStarts: readonly string[]

  noteDroppedReport: (notice: string) => void
  noteRefusedStart: (downloadId: string) => void
  clearRefusedStart: (downloadId: string) => void
  reset: () => void
}

const EMPTY = { replayNotice: null, refusedStarts: [] }

/** What the desktop shell's download work has to tell the downloads page, for the signed-in member. */
export const useDownloadsRuntimeStore = create<DownloadsRuntimeState>()(
  withStoreDebug('downloads.runtime', withNoopGuard(set => ({
    ...EMPTY,

    noteDroppedReport: replayNotice => set({ replayNotice }),

    noteRefusedStart: downloadId => set(state => state.refusedStarts.includes(downloadId)
      ? state
      : { refusedStarts: [...state.refusedStarts, downloadId] }),

    clearRefusedStart: downloadId => set(state => state.refusedStarts.includes(downloadId)
      ? { refusedStarts: state.refusedStarts.filter(id => id !== downloadId) }
      : state),

    reset: () => set(EMPTY),
  }))),
)
