import { create } from 'zustand'
import { captureOwnership, subscribeOwnership } from '@/shared/live/ownership'
import { withStoreDebug } from '@/shared/stores/debug'
import { withNoopGuard } from '@/shared/stores/with-noop-guard'

/** An ended party whose recap the party view shows. */
export interface PartyRecapView {
  sessionId: string
  /** Whether a super admin ended it; members are told so without being told who. */
  endedByAdministrator: boolean
}

interface PartyViewData {
  /** Whether the party sheet is open; it shows only below the context panel's width. */
  sheetOpen: boolean
  recap: PartyRecapView | null
}

export interface PartyViewState extends PartyViewData {
  openSheet: () => void
  closeSheet: () => void
  showRecap: (recap: PartyRecapView) => void
  dismissRecap: () => void
  reset: () => void
}

const EMPTY: PartyViewData = {
  sheetOpen: false,
  recap: null,
}

/**
 * Where this tab shows the party: the sheet below the context panel's width, and the recap of
 * a party that ended. Never persisted, and cleared when the signed-in principal changes.
 */
export const usePartyViewStore = create<PartyViewState>()(
  withStoreDebug('party.view', withNoopGuard(set => ({
    ...EMPTY,

    openSheet: () => set({ sheetOpen: true }),

    closeSheet: () => set({ sheetOpen: false }),

    showRecap: recap => set(state => state.recap?.sessionId === recap.sessionId
      && state.recap.endedByAdministrator === recap.endedByAdministrator
      ? state
      : { recap }),

    dismissRecap: () => set({ recap: null }),

    reset: () => set(EMPTY),
  }))),
)

let principal = captureOwnership().principal

subscribeOwnership(() => {
  const current = captureOwnership().principal
  if (current === principal) {
    return
  }
  principal = current
  usePartyViewStore.getState().reset()
})
