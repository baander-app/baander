import { create } from 'zustand'
import { captureOwnership, subscribeOwnership } from '@/shared/live/ownership'
import { withStoreDebug } from '@/shared/stores/debug'
import { withNoopGuard } from '@/shared/stores/with-noop-guard'
import type { PartyEntryRequest } from '../services/party-entry'

interface PartyEntryData {
  /** An entry into a party that waits until the user agrees to leave the party they are in. */
  pendingSwitch: PartyEntryRequest | null
}

export interface PartyEntryState extends PartyEntryData {
  askToSwitch: (request: PartyEntryRequest) => void
  dismissSwitch: () => void
  reset: () => void
}

const EMPTY: PartyEntryData = {
  pendingSwitch: null,
}

/** The party entry this tab asks about. Never persisted, and cleared when the principal changes. */
export const usePartyEntryStore = create<PartyEntryState>()(
  withStoreDebug('party.entry', withNoopGuard(set => ({
    ...EMPTY,
    askToSwitch: request => set({ pendingSwitch: request }),
    dismissSwitch: () => set({ pendingSwitch: null }),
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
  usePartyEntryStore.getState().reset()
})
