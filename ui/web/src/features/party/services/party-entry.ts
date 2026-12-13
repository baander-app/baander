import {
  postPartyQueueAdd,
  postPartySessionCreate,
  postPartySessionJoin,
  type CreatePartySessionRequestPlayback,
  type PartyMediaReference,
  type PartySessionResourceKind,
} from '@/shared/api-client/gen/endpoints'
import { audioService } from '@/features/player/services/audio-service'
import { createLogger } from '@/shared/lib/logger'
import { partyPlaybackActions } from '../hooks/use-party-playback'
import { usePartyEntryStore } from '../stores/party-entry-store'
import { usePartyStore } from '../stores/party-store'
import { leaveParty } from './party-actions'
import { activePartySocket } from './party-socket'

const logger = createLogger('PartyEntry')

export type PartyKind = PartySessionResourceKind

/** The current item, its position and what follows it, of the playback a party starts from. */
export type PartyPlayback = NonNullable<CreatePartySessionRequestPlayback>

/** Joining a party, starting one from an item, or turning the user's playback into one. */
export type PartyEntry =
  | { action: 'join'; partyId: string }
  | { action: 'start'; kind: PartyKind; item: PartyMediaReference }
  | { action: 'invite'; kind: PartyKind; playback: PartyPlayback }

export interface PartyEntryRequest {
  entry: PartyEntry
  /** Where the user lands once in the party, by its public ID. */
  onEntered: (partyId: string) => void
  onFailed: (error: unknown) => void
}

/** The party's page in this web app, which its link opens. */
export function partyRoute(partyId: string): string {
  return `/party/${encodeURIComponent(partyId)}`
}

/** The kind of party that plays the media: songs and albums play in a jam, videos and episodes in a watch party. */
export function partyKindFor(type: PartyMediaReference['type']): PartyKind {
  return type === 'song' || type === 'album' ? 'jam' : 'watch_party'
}

/**
 * Resumes the audio output. Browsers start audio only from a tap, and a request's answer arrives
 * after the tap ended, so this runs in the tap itself.
 */
function resumeAudioInTap(): void {
  audioService.resumeContextIfNeeded().catch((error: unknown) => {
    logger.warn('The audio output did not resume.', error)
  })
}

/** Follows the party the account has just entered, and makes this tab the device that plays it. */
function playHere(partyId: string): void {
  activePartySocket()?.follow(partyId)
  partyPlaybackActions.playHere()
}

async function enter(entry: PartyEntry): Promise<string> {
  if (entry.action === 'join') {
    await postPartySessionJoin(entry.partyId, {})
    playHere(entry.partyId)
    return entry.partyId
  }
  const created = (await postPartySessionCreate(entry.action === 'start'
    ? {
        kind: entry.kind,
        item: entry.item,
      }
    : {
        kind: entry.kind,
        playback: entry.playback,
      })).data
  if (created === undefined) {
    throw new Error('The party server answered the start without the party.')
  }
  playHere(created.publicId)
  usePartyStore.getState().applyState(created)
  return created.publicId
}

/** The party the user takes part in and must leave first; null when the entry keeps them in it. */
function partyToLeave(entry: PartyEntry): string | null {
  const current = usePartyStore.getState().sessionId
  return entry.action === 'join' && entry.partyId === current ? null : current
}

/** Hands the outcome to the request; the returned promise always fulfils. */
function settle(request: PartyEntryRequest, entered: Promise<string>): Promise<void> {
  return entered
    .then(request.onEntered, request.onFailed)
    .catch((error: unknown) => {
      logger.error('Landing in the party failed.', error)
    })
}

/**
 * Joins or starts a party from the tap that asked for it, which also starts the audio output.
 * While the user takes part in another party it asks first, and nothing changes until they agree.
 */
export function requestPartyEntry(request: PartyEntryRequest): Promise<void> {
  if (partyToLeave(request.entry) !== null) {
    usePartyEntryStore.getState().askToSwitch(request)
    return Promise.resolve()
  }
  resumeAudioInTap()
  return settle(request, enter(request.entry))
}

/** Leaves the party the user is in and enters the one they asked for, from the tap that agreed. */
export function confirmPartySwitch(): Promise<void> {
  const store = usePartyEntryStore.getState()
  const request = store.pendingSwitch
  store.dismissSwitch()
  if (request === null) {
    return Promise.resolve()
  }
  resumeAudioInTap()
  const leaving = partyToLeave(request.entry)
  const left = leaving === null ? Promise.resolve() : leaveParty(leaving)
  return settle(request, left.then(() => enter(request.entry)))
}

/** Adds the item to the end of the party's queue. */
export async function addToParty(partyId: string, item: PartyMediaReference): Promise<void> {
  await postPartyQueueAdd(partyId, {
    requestId: crypto.randomUUID(),
    item,
  })
}
