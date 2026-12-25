import type {
  PreparationStageName,
  WaitingChange,
  WaitingLineInput
} from '../components/playback-waiting-text'

/**
 * The wait the viewer sees between an input and the first frame at its target. The input begins
 * a skip (the cinema overlay's seek) or a start (a Play); the player takes the request over when
 * its command arrives, begins the waits only it can see (a quality or subtitle change, a stall)
 * and ends them all.
 */
export interface PlaybackWaiting extends WaitingLineInput {
  /** `performance.now()` at the input that began the wait. Moving the wait keeps it. */
  startedAt: number
  /**
   * The request the wait shows. Each begin and each move to another target takes a new number,
   * so a late answer or frame for an earlier request cannot change or end the wait.
   */
  request: number
  /** Whether the player holds the request. An input's request is on its way to it until then. */
  joined: boolean
  /** Whether a skip chose the target, which a start on its way to the player then leaves alone. */
  skipped: boolean
  /**
   * The oldest generation whose answers belong to the request: the one the server accepted for
   * its latest seek. Null while that seek awaits acceptance, when no answer counts.
   */
  generation: number | null
  /** Object URL of the frame captured before a quality or subtitle change, or null. */
  picture: string | null
}

/** Where the player keeps the waiting value: the video presentation store in the application. */
export type WaitingTransition = (current: PlaybackWaiting | null) => PlaybackWaiting | null

export interface PlaybackWaitingPort {
  read(): PlaybackWaiting | null
  update(transition: WaitingTransition): void
}

type TargetCause = 'skip' | 'start'

// Request numbers come from one counter for the page, so no request ever names an earlier wait.
let lastRequest = 0

// The same tolerance the player uses for standing at a cursor.
const TARGET_TOLERANCE = 0.05

/** A start from the beginning names no target; a command names zero for it. */
function sameTarget(left: number | null, right: number | null): boolean {
  return Math.abs((left ?? 0) - (right ?? 0)) <= TARGET_TOLERANCE
}

function freshWait(
  cause: PlaybackWaiting['cause'],
  target: number | null,
  startedAt: number,
  joined: boolean
): PlaybackWaiting {
  return {
    cause,
    target,
    stage: null,
    startedAt,
    request: ++lastRequest,
    joined,
    skipped: false,
    generation: joined ? 0 : null,
    picture: null
  }
}

function owns(current: PlaybackWaiting | null, request: number | null): current is PlaybackWaiting {
  return current !== null && request !== null && current.request === request
}

/** A skip retargets a start without making it a skip: the video has still not started. */
function targetCause(current: PlaybackWaiting | null, cause: TargetCause): TargetCause {
  return current?.cause === 'start' ? 'start' : cause
}

/**
 * The input's wait: a Play begins a new one, and a skip moves the wait in progress to its target
 * and keeps its start time, so a burst of skips reads as one wait.
 */
export function requestWait(
  current: PlaybackWaiting | null,
  cause: TargetCause,
  target: number | null,
  at: number
): PlaybackWaiting {
  if (cause === 'start') return freshWait(cause, target, at, false)
  return { ...freshWait(targetCause(current, cause), target, current?.startedAt ?? at, false), skipped: true }
}

/**
 * The player takes over the wait for a command that reached it. A command for another target
 * than an input the player has not yet taken over is older than that input, so the input's
 * target stands; a start takes over the Play that asked for it wherever the player resumes, unless
 * a skip has moved that Play to a target of its own.
 * Without a wait, the command begins one. A start attaches new media, so its wait accepts
 * whichever generation the session reports.
 */
export function joinWait(
  current: PlaybackWaiting | null,
  cause: TargetCause,
  target: number | null,
  at: number
): PlaybackWaiting {
  if (current === null) return freshWait(cause, target, at, true)
  const starts = cause === 'start'
  if (!current.joined) {
    const resumes = starts && current.cause === 'start' && !current.skipped && !sameTarget(current.target, target)
    if (!resumes && !sameTarget(current.target, target)) return current
    return { ...current, target: resumes ? target : current.target, joined: true, generation: 0 }
  }
  if (current.cause !== 'change' && current.cause !== 'stall' && sameTarget(current.target, target))
    return starts && current.generation !== 0 ? { ...current, generation: 0 } : current
  return freshWait(targetCause(current, cause), target, current.startedAt, true)
}

/**
 * A quality, subtitle or audio change, which keeps the position as its target. A wait in progress
 * keeps its start time. The old picture plays on until the player replaces it, so no generation
 * counts before the player accepts the replacement's. The player's position is older than a skip
 * still on its way to it, so that skip's wait stands.
 */
export function beginChangeWait(
  current: PlaybackWaiting | null,
  change: WaitingChange | undefined,
  position: number,
  at: number
): PlaybackWaiting {
  if (current !== null && !current.joined && current.skipped) return current
  return {
    ...freshWait('change', position, current?.startedAt ?? at, true),
    generation: null,
    ...(change ? { change } : {})
  }
}

/** A stall begins only outside another wait: the element waits on its own seeks and source swaps. */
export function beginStallWait(current: PlaybackWaiting | null, at: number): PlaybackWaiting {
  return current ?? freshWait('stall', null, at, true)
}

/** The player sent a seek for the request; answers count again once the server accepts it. */
export function awaitSeekAcceptance(
  current: PlaybackWaiting | null,
  request: number | null
): PlaybackWaiting | null {
  if (!owns(current, request) || current.generation === null) return current
  return { ...current, generation: null, stage: null }
}

/** The server accepted the request's latest seek into this generation. */
export function acceptWaitGeneration(
  current: PlaybackWaiting | null,
  request: number | null,
  generation: number
): PlaybackWaiting | null {
  if (!owns(current, request) || current.generation === generation) return current
  return { ...current, generation }
}

/**
 * The preparation stage of an answer the player applied, in the order it applied them. A busy
 * start answer names no generation and counts unless a seek awaits acceptance.
 */
export function acceptWaitStage(
  current: PlaybackWaiting | null,
  request: number | null,
  stage: PreparationStageName | null,
  generation: number | null
): PlaybackWaiting | null {
  if (
    !owns(current, request) ||
    current.generation === null ||
    (generation !== null && generation < current.generation) ||
    current.stage === stage
  )
    return current
  return { ...current, stage }
}

/** The frame captured for a change, once it is encoded. */
export function attachWaitPicture(
  current: PlaybackWaiting | null,
  request: number | null,
  picture: string
): PlaybackWaiting | null {
  if (!owns(current, request) || current.cause !== 'change') return current
  return { ...current, picture }
}

/** Whether the player, standing at its target on this generation, has reached the request's target. */
export function waitReached(
  current: PlaybackWaiting | null,
  request: number | null,
  generation: number
): boolean {
  return (
    owns(current, request) &&
    current.cause !== 'stall' &&
    current.generation !== null &&
    generation >= current.generation
  )
}

export function endWait(
  current: PlaybackWaiting | null,
  request: number | null
): PlaybackWaiting | null {
  return owns(current, request) ? null : current
}

/** A failed request: an input the player never took over has nothing left to wait for. */
export function abandonUnjoinedWait(current: PlaybackWaiting | null): PlaybackWaiting | null {
  return current?.joined === false ? null : current
}

/**
 * An input whose request ended before a player took its wait over: a Play the viewer left, or a
 * skip the session refused. `startedAt` names the input's wait, which a skip moves without renaming
 * it, so a wait another Play began stays.
 */
export function abandonInputWait(current: PlaybackWaiting | null, startedAt: number): PlaybackWaiting | null {
  return current?.startedAt === startedAt ? abandonUnjoinedWait(current) : current
}
