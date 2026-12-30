import type {
  PlaybackCommandResourceType,
  PlaybackDestinationResourceCapabilitiesItem,
  PlaybackDestinationResourceKind,
  PlaybackMediaResource,
  PlaybackMediaResourceKind,
  PlaybackSnapshotResource,
} from '@/shared/api-client/gen/endpoints'

export type PlaybackMediaKind = PlaybackMediaResourceKind

/**
 * A closed list of the server. A word that is missing here would refuse a whole snapshot, so the type
 * checker asks for exactly the words of the API description.
 */
function wordsOf<Word extends string>(words: Record<Word, true>): Word[] {
  return Object.keys(words) as Word[]
}

const states = new Set(['playing', 'paused', 'stopped'])
const observedStates = new Set([...states, 'unknown'])
const phases = new Set(['preparing', 'quiescing', 'starting', 'uncertain'])
const transferResults = new Set([...phases, 'committed', 'failed'])
const commands = new Set<string>(wordsOf<PlaybackCommandResourceType>({
  prepare: true,
  quiesce: true,
  start: true,
  stop: true,
  play: true,
  pause: true,
  seek: true,
  load: true,
  observe: true,
  volume: true,
  queue: true,
  advance: true,
  subtitle: true,
  rate: true,
}))
/** A spoken item is a book or an episode. */
export const MEDIA_KINDS: readonly PlaybackMediaKind[] = wordsOf<PlaybackMediaKind>({ song: true, video: true, spoken: true })
const mediaKinds = new Set<string>(MEDIA_KINDS)
const capabilities = new Set<string>(wordsOf<PlaybackDestinationResourceCapabilitiesItem>({
  song: true,
  video: true,
  spoken: true,
  volume: true,
  'subtitle-rendering': true,
}))
const MIN_RATE = 0.5
const MAX_RATE = 3
const destinationKinds = new Set<string>(wordsOf<PlaybackDestinationResourceKind>({
  browser: true,
  tv: true,
  mobile: true,
  dlna: true,
  cast: true,
}))

function record(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function identity(value: unknown): value is string {
  return typeof value === 'string' && value.length > 0
}

function nullableIdentity(value: unknown): boolean {
  return value === null || identity(value)
}

function position(value: unknown): value is number {
  return typeof value === 'number' && Number.isFinite(value) && value >= 0
}

function integer(value: unknown, minimum = 0): value is number {
  return typeof value === 'number' && Number.isSafeInteger(value) && value >= minimum
}

function volume(value: unknown): value is number {
  return position(value) && value <= 1
}

function rate(value: unknown): value is number {
  return typeof value === 'number' && value >= MIN_RATE && value <= MAX_RATE
}

function member(value: unknown, values: ReadonlySet<string>): boolean {
  return typeof value === 'string' && values.has(value)
}

function viewing(value: unknown): boolean {
  return record(value) && (value.titleKind === 'episode' || value.titleKind === 'movie' || value.titleKind === 'extra')
    && typeof value.titleId === 'string' && /^[0-9a-zA-Z_-]{21}$/.test(value.titleId)
}

function logicalViewing(value: unknown): boolean {
  return record(value) && nullableIdentity(value.generation)
    && nullableIdentity(value.previousGeneration) && typeof value.cancelled === 'boolean'
}

function media(value: unknown): boolean {
  return value === null || (record(value) && member(value.kind, mediaKinds) && identity(value.publicId)
    && (value.viewing === undefined || (value.kind === 'video' && viewing(value.viewing))))
}

function playback(value: Record<string, unknown>): boolean {
  return media(value.media) && Array.isArray(value.queue) && value.queue.every(identity)
    && integer(value.currentTrackIndex) && value.currentTrackIndex < Math.max(1, value.queue.length)
    && position(value.position) && member(value.desiredState, states)
    && (value.rate === undefined || rate(value.rate))
}

function destination(value: unknown): boolean {
  return record(value) && identity(value.destinationId) && identity(value.name) && member(value.kind, destinationKinds)
    && Array.isArray(value.capabilities) && value.capabilities.every(kind => member(kind, capabilities))
    && nullableIdentity(value.incarnationId) && (value.epoch === null || integer(value.epoch, 1))
    && (value.observedState === null || member(value.observedState, observedStates))
    && (value.position === null || position(value.position))
    && (value.observedVolume === null || volume(value.observedVolume)) && typeof value.available === 'boolean'
}

function transfer(value: unknown): boolean {
  return value === null || (record(value) && identity(value.attemptId) && member(value.state, phases)
    && nullableIdentity(value.sourceIncarnationId) && identity(value.targetIncarnationId)
    && position(value.position) && member(value.desiredState, states))
}

function command(value: unknown): boolean {
  return record(value) && identity(value.id) && identity(value.attemptId) && integer(value.revision)
    && identity(value.incarnationId) && integer(value.epoch, 1) && member(value.type, commands)
    && record(value.payload) && playback(value.payload)
    && (value.payload.volume == null || volume(value.payload.volume))
    && (value.type !== 'volume' || volume(value.payload.volume))
    && (value.type !== 'rate' || rate(value.payload.rate))
    && (value.type !== 'advance' || (record(value.payload.media) && value.payload.media.kind === 'video'
      && record(value.payload.media.viewing) && value.payload.media.viewing.titleKind === 'episode'
      && identity(value.payload.sourceGeneration) && typeof value.payload.sameFile === 'boolean'))
    && typeof value.expiresAt === 'string' && Number.isFinite(Date.parse(value.expiresAt))
}

function endpoint(value: unknown): boolean {
  return value == null || (record(value) && identity(value.destinationId) && identity(value.incarnationId)
    && integer(value.epoch, 1) && (value.capability == null || identity(value.capability))
    && (value.recoveryCredential == null || (identity(value.recoveryCredential) && identity(value.recoveryTabId)
      && typeof value.recoveryExpiresAt === 'string' && Number.isFinite(Date.parse(value.recoveryExpiresAt)))))
}

export function parsePlaybackSnapshot(value: unknown): PlaybackSnapshotResource | null {
  if (!record(value) || value.schemaVersion !== 1 || !identity(value.publicId) || !integer(value.revision)
    || !playback(value) || !member(value.playbackState, states) || !member(value.observedState, observedStates)
    || !nullableIdentity(value.selectedDestinationId) || !nullableIdentity(value.activeDestinationId)
    || !nullableIdentity(value.activeIncarnationId) || !transfer(value.transfer)
    || !Array.isArray(value.destinations) || !value.destinations.every(destination)
    || (value.requestResult != null && (!record(value.requestResult) || !identity(value.requestResult.requestId) || !identity(value.requestResult.commandId) || !(value.requestResult.outcome === null || typeof value.requestResult.outcome === 'string')
      || (value.requestResult.rejectionReason != null && !identity(value.requestResult.rejectionReason))))
    || (value.transferResult != null && (!record(value.transferResult) || !identity(value.transferResult.requestId)
      || !identity(value.transferResult.attemptId) || !member(value.transferResult.state, transferResults)
      || (value.transferResult.rejectionReason != null && !identity(value.transferResult.rejectionReason))))
    || (value.viewing != null && !logicalViewing(value.viewing))
    || !Array.isArray(value.commands) || !value.commands.every(command) || !endpoint(value.endpoint)) return null

  return value as unknown as PlaybackSnapshotResource
}

/** Music and videos have no rate, and a snapshot may leave it out. */
export function playbackRate(snapshot: Pick<PlaybackSnapshotResource, 'rate'>): number {
  return snapshot.rate ?? 1
}

/** Where another device is that has played on for `elapsed` milliseconds since the snapshot came. */
export function projectedPosition(snapshot: Pick<PlaybackSnapshotResource, 'position' | 'rate'>, elapsed: number): number {
  return snapshot.position + elapsed / 1000 * playbackRate(snapshot)
}

/** A video, a book or an episode stands beside the music queue, which stays as it is meanwhile. */
export function isBesideQueue(media: PlaybackMediaResource | null | undefined): boolean {
  return media != null && media.kind !== 'song'
}
