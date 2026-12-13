import { toast } from 'sonner'
import { useShallow } from 'zustand/react/shallow'
import type { PartyMediaReference } from '@/shared/api-client/gen/endpoints'
import { useTranslation } from '@/shared/i18n'
import { partyFailureMessage } from '../refusal-messages'
import {
  addToParty,
  partyKindFor,
  requestPartyEntry,
  type PartyKind,
} from '../services/party-entry'
import { usePartyEntryStore } from '../stores/party-entry-store'
import { usePartyStore } from '../stores/party-store'
import { useMayHostParties } from './use-may-host'
import { usePartyLanding } from './use-party-landing'
import { usePartyRooms } from './use-party-rooms'

/** One party entry of an item's menu, in the shape the menus take their actions in. */
export interface PartyItemAction {
  label: string
  run: () => void
  disabled?: boolean
}

/**
 * The party entries of item menus. A user who may host starts a party of the item's kind: a jam
 * from a song or album, a watch party from a movie or episode; one who owns party rooms can also
 * choose a room to start it in. While the user follows a party of that kind, the item can join
 * its queue. The answer builds the entries for one item at a time, so a list calls the hook once
 * for all its rows.
 */
export function usePartyItemActions(): (item: PartyMediaReference, unavailable?: boolean) => PartyItemAction[] {
  const { t } = useTranslation()
  const land = usePartyLanding()
  const mayHost = useMayHostParties()
  const ownsRooms = (usePartyRooms(mayHost).data?.length ?? 0) > 0
  const followed = usePartyStore(useShallow(state => ({
    partyId: state.party?.publicId ?? null,
    kind: state.party?.kind ?? null,
  })))

  const fail = (error: unknown) => {
    toast.error(partyFailureMessage(error, t))
  }

  const start = (item: PartyMediaReference, kind: PartyKind) => {
    requestPartyEntry({
      entry: {
        action: 'start',
        kind,
        item,
      },
      onEntered: partyId => land(kind, partyId),
      onFailed: fail,
    })
  }

  const startInRoom = (item: PartyMediaReference, kind: PartyKind) => {
    usePartyEntryStore.getState().chooseRoom({
      kind,
      item,
      onEntered: partyId => land(kind, partyId),
      onFailed: fail,
    })
  }

  const add = (partyId: string, item: PartyMediaReference) => {
    addToParty(partyId, item).then(
      () => {
        toast.success(t('party.entry.added'))
      },
      fail,
    )
  }

  return (item, unavailable = false) => {
    const kind = partyKindFor(item.type)
    const actions: PartyItemAction[] = []
    if (mayHost) {
      actions.push({
        label: t(kind === 'jam' ? 'party.entry.startJam' : 'party.entry.startWatchParty'),
        disabled: unavailable,
        run: () => start(item, kind),
      })
    }
    if (mayHost && ownsRooms) {
      actions.push({
        label: t(kind === 'jam' ? 'party.rooms.start.jam' : 'party.rooms.start.watchParty'),
        disabled: unavailable,
        run: () => startInRoom(item, kind),
      })
    }
    const { partyId } = followed
    if (partyId !== null && followed.kind === kind) {
      actions.push({
        label: t('party.entry.addToParty'),
        disabled: unavailable,
        run: () => add(partyId, item),
      })
    }
    return actions
  }
}
