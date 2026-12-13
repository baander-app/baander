import { create } from 'zustand'
import { captureOwnership, subscribeOwnership } from '@/shared/live/ownership'
import { withStoreDebug } from '@/shared/stores/debug'
import { withNoopGuard } from '@/shared/stores/with-noop-guard'
import type { PartyMediaReference } from '@/shared/api-client/gen/endpoints'
import type { PartyEntryRequest, PartyKind } from '../services/party-entry'

/** A party start from an item that waits for the user to choose one of their rooms to run it in. */
export interface PartyRoomChoice extends Omit<PartyEntryRequest, 'entry'> {
  kind: PartyKind
  item: PartyMediaReference
}

interface PartyEntryData {
  /** An entry into a party that waits until the user agrees to leave the party they are in. */
  pendingSwitch: PartyEntryRequest | null
  roomChoice: PartyRoomChoice | null
}

export interface PartyEntryState extends PartyEntryData {
  askToSwitch: (request: PartyEntryRequest) => void
  dismissSwitch: () => void
  chooseRoom: (choice: PartyRoomChoice) => void
  dismissRoomChoice: () => void
  reset: () => void
}

const EMPTY: PartyEntryData = {
  pendingSwitch: null,
  roomChoice: null,
}

/** The party entries this tab asks about. Never persisted, and cleared when the principal changes. */
export const usePartyEntryStore = create<PartyEntryState>()(
  withStoreDebug('party.entry', withNoopGuard(set => ({
    ...EMPTY,
    askToSwitch: request => set({ pendingSwitch: request }),
    dismissSwitch: () => set({ pendingSwitch: null }),
    chooseRoom: choice => set({ roomChoice: choice }),
    dismissRoomChoice: () => set({ roomChoice: null }),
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
