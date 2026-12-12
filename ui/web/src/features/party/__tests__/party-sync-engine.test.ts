import { describe, expect, it } from 'vitest'
import {
  decidePartySync,
  partyTargetPosition,
  type PartyMediaKind,
  type PartySyncAction,
  type PartySyncEvent,
} from '../services/party-sync-engine'

const ANCHOR_INSTANT = Date.parse('2026-12-12T20:00:00Z')

/** The sync bound from the product's success criteria: within 0.5 s, back within it in 5 s. */
const SYNC_BOUND_SECONDS = 0.5
const RECONVERGE_SECONDS = 5

interface TierCase {
  mediaKind: PartyMediaKind
  slower: number
  faster: number
  seekBoundary: number
}

const TIER_CASES: TierCase[] = [
  {
    mediaKind: 'video',
    slower: 0.95,
    faster: 1.05,
    seekBoundary: 0.75,
  },
  {
    mediaKind: 'music',
    slower: 0.97,
    faster: 1.03,
    seekBoundary: 0.65,
  },
]

describe('party target position', () => {
  it('advances from the anchor position by the server time elapsed since the anchor instant while playing', () => {
    const target = partyTargetPosition({
      anchor: {
        position: 120,
        instant: ANCHOR_INSTANT,
        playing: true,
      },
      serverNow: ANCHOR_INSTANT + 2_500,
      mediaKind: 'video',
      outputLatency: null,
    })

    expect(target).toBe(122.5)
  })

  it.each<PartyMediaKind>(['video', 'music'])('stays at the anchor position while a %s timeline is paused or holding', mediaKind => {
    const target = partyTargetPosition({
      anchor: {
        position: 120,
        instant: ANCHOR_INSTANT,
        playing: false,
      },
      serverNow: ANCHOR_INSTANT + 45_000,
      mediaKind,
      outputLatency: 0.04,
    })

    expect(target).toBe(120)
  })

  it('leads music by the reported output latency, so the sound heard matches the party position', () => {
    // A sample written at element position p is heard 0.04 s later, when the party is at p.
    const target = partyTargetPosition({
      anchor: {
        position: 120,
        instant: ANCHOR_INSTANT,
        playing: true,
      },
      serverNow: ANCHOR_INSTANT + 2_500,
      mediaKind: 'music',
      outputLatency: 0.04,
    })

    expect(target).toBeCloseTo(122.54, 9)
  })

  it('takes no output latency for music when the browser reports none', () => {
    const target = partyTargetPosition({
      anchor: {
        position: 120,
        instant: ANCHOR_INSTANT,
        playing: true,
      },
      serverNow: ANCHOR_INSTANT + 2_500,
      mediaKind: 'music',
      outputLatency: null,
    })

    expect(target).toBe(122.5)
  })

  it('takes no output latency for video', () => {
    const target = partyTargetPosition({
      anchor: {
        position: 120,
        instant: ANCHOR_INSTANT,
        playing: true,
      },
      serverNow: ANCHOR_INSTANT + 2_500,
      mediaKind: 'video',
      outputLatency: 0.04,
    })

    expect(target).toBe(122.5)
  })

  it('never targets a position before the start of the item when the server time estimate trails the anchor', () => {
    const target = partyTargetPosition({
      anchor: {
        position: 0,
        instant: ANCHOR_INSTANT,
        playing: true,
      },
      serverNow: ANCHOR_INSTANT - 20,
      mediaKind: 'video',
      outputLatency: null,
    })

    expect(target).toBe(0)
  })
})

describe.each(TIER_CASES)('$mediaKind drift tiers', ({ mediaKind, slower, faster, seekBoundary }) => {
  it('makes no correction for a drift up to 0.1 s', () => {
    const cases = [
      {
        position: 0,
        target: 0,
      },
      {
        position: 0.1,
        target: 0,
      },
      {
        position: 0,
        target: 0.1,
      },
    ]

    for (const { position, target } of cases) {
      const decision = decidePartySync({
        mediaKind,
        position,
        target,
      })

      expect(decision).toMatchObject({
        action: 'none',
        playbackRate: 1,
      })
    }
  })

  it('slows down at the cap, with pitch preserved, when ahead by more than 0.1 s', () => {
    const decision = decidePartySync({
      mediaKind,
      position: 0.125,
      target: 0,
    })

    expect(decision.action).toBe('nudge')
    expect(decision.playbackRate).toBeCloseTo(slower, 9)
    expect(decision).toMatchObject({
      preservesPitch: true,
    })
  })

  it('speeds up at the cap, with pitch preserved, when behind by more than 0.1 s', () => {
    const decision = decidePartySync({
      mediaKind,
      position: 0,
      target: 0.125,
    })

    expect(decision.action).toBe('nudge')
    expect(decision.playbackRate).toBeCloseTo(faster, 9)
    expect(decision).toMatchObject({
      preservesPitch: true,
    })
  })

  it('still nudges a drift of exactly the seek boundary', () => {
    const ahead = decidePartySync({
      mediaKind,
      position: seekBoundary,
      target: 0,
    })
    const behind = decidePartySync({
      mediaKind,
      position: 0,
      target: seekBoundary,
    })

    expect(ahead.action).toBe('nudge')
    expect(ahead.playbackRate).toBeCloseTo(slower, 9)
    expect(behind.action).toBe('nudge')
    expect(behind.playbackRate).toBeCloseTo(faster, 9)
  })

  it('seeks to the target at normal rate when the drift is beyond the seek boundary', () => {
    const ahead = decidePartySync({
      mediaKind,
      position: 300 + seekBoundary + 0.01,
      target: 300,
    })
    const behind = decidePartySync({
      mediaKind,
      position: 300,
      target: 300 + seekBoundary + 0.01,
    })

    expect(ahead).toMatchObject({
      action: 'seek',
      position: 300,
      playbackRate: 1,
    })
    expect(behind).toMatchObject({
      action: 'seek',
      position: 300 + seekBoundary + 0.01,
      playbackRate: 1,
    })
  })

  it.each<PartySyncEvent>(['join', 'seek', 'item-start'])('seeks on a %s whatever the drift', event => {
    for (const position of [300, 300.3]) {
      const decision = decidePartySync({
        mediaKind,
        position,
        target: 300,
        event,
      })

      expect(decision).toMatchObject({
        action: 'seek',
        position: 300,
      })
    }
  })

  it('reports the drift as the element position minus the target', () => {
    const decision = decidePartySync({
      mediaKind,
      position: 299.75,
      target: 300,
    })

    expect(decision.drift).toBeCloseTo(-0.25, 9)
  })
})

interface FollowOptions {
  mediaKind: PartyMediaKind
  /** The member's element position when the run starts, in seconds. */
  element: number
  /** The party position when the run starts, in seconds; it advances at normal rate. */
  party: number
  /** How long a seek takes to land; the element stands still meanwhile. */
  seekSeconds: number
  seconds: number
  event?: PartySyncEvent
}

interface FollowStep {
  /** Seconds from the start of the run, after this step. */
  time: number
  /** Element position minus party position after this step. */
  drift: number
  /** The decision taken at the start of this step, or `seeking` while a seek lands. */
  action: PartySyncAction | 'seeking'
  playbackRate: number
}

interface FollowRun {
  seeks: number
  steps: FollowStep[]
}

const STEP_SECONDS = 0.05

/**
 * Plays a member's element against a playing party: a decision every 50 ms, the element
 * advancing at the decided rate, and a seek landing on the position it asked for after
 * `seekSeconds`, while the party has moved on.
 */
function follow(options: FollowOptions): FollowRun {
  const steps: FollowStep[] = []
  const seekSteps = Math.round(options.seekSeconds / STEP_SECONDS)
  const stepCount = Math.round(options.seconds / STEP_SECONDS)
  let element = options.element
  let playbackRate = 1
  let seeks = 0
  let landing: { step: number; position: number } | null = null

  for (let step = 0; step < stepCount; step += 1) {
    const party = options.party + step * STEP_SECONDS
    let action: FollowStep['action'] = 'seeking'

    if (landing === null) {
      const decision = decidePartySync({
        mediaKind: options.mediaKind,
        position: element,
        target: party,
        event: step === 0 ? options.event : undefined,
      })
      action = decision.action
      playbackRate = decision.playbackRate
      if (decision.action === 'seek') {
        seeks += 1
        landing = {
          step: step + seekSteps,
          position: decision.position,
        }
      }
    }

    if (landing === null) {
      element += playbackRate * STEP_SECONDS
    } else if (step + 1 >= landing.step) {
      element = landing.position
      landing = null
    }

    steps.push({
      time: (step + 1) * STEP_SECONDS,
      drift: element - (options.party + (step + 1) * STEP_SECONDS),
      action,
      playbackRate,
    })
  }

  return {
    seeks,
    steps,
  }
}

/** The earliest time from which the drift stays within the bound for the rest of the run. */
function settledWithin(run: FollowRun, bound: number): number {
  let settledAt = 0
  for (const step of run.steps) {
    if (Math.abs(step.drift) > bound + 1e-9) {
      settledAt = step.time + STEP_SECONDS
    }
  }
  return settledAt
}

describe('following a playing party', () => {
  it.each(TIER_CASES)('nudges a 0.3 s $mediaKind drift by a rate within the cap', ({ mediaKind, slower, faster }) => {
    const behind = decidePartySync({
      mediaKind,
      position: 299.7,
      target: 300,
    })
    const ahead = decidePartySync({
      mediaKind,
      position: 300.3,
      target: 300,
    })

    expect(behind.action).toBe('nudge')
    expect(behind.playbackRate).toBeGreaterThan(1)
    expect(behind.playbackRate).toBeLessThanOrEqual(faster + 1e-9)
    expect(ahead.action).toBe('nudge')
    expect(ahead.playbackRate).toBeLessThan(1)
    expect(ahead.playbackRate).toBeGreaterThanOrEqual(slower - 1e-9)
  })

  it.each([
    {
      mediaKind: 'video' as const,
      faster: 1.05,
      // Landing 0.4 s behind, 0.3 s to close at 5 %: 6 s of nudging.
      withinToleranceAt: 6.4,
    },
    {
      mediaKind: 'music' as const,
      faster: 1.03,
      // Landing 0.4 s behind, 0.3 s to close at 3 %: 10 s of nudging.
      withinToleranceAt: 10.4,
    },
  ])('seeks once on a 2 s $mediaKind drift and then nudges', ({ mediaKind, faster, withinToleranceAt }) => {
    const run = follow({
      mediaKind,
      element: 598,
      party: 600,
      seekSeconds: 0.4,
      seconds: 20,
    })

    expect(run.seeks).toBe(1)
    expect(run.steps[0].action).toBe('seek')

    const afterLanding = run.steps.find(step => step.action !== 'seek' && step.action !== 'seeking')
    expect(afterLanding?.action).toBe('nudge')
    expect(afterLanding?.playbackRate).toBeCloseTo(faster, 9)

    expect(settledWithin(run, 0.1)).toBeCloseTo(withinToleranceAt, 6)
  })

  it('brings a 0.9 s video drift after a stall back within 0.5 s in 5 s', () => {
    // 0.9 s is beyond the seek boundary. A seek outside the buffer that takes 0.7 s lands 0.7 s
    // behind; nudging at 5 % closes the 0.2 s above the bound in 4 s, so the member is back
    // within the bound at 4.7 s.
    const run = follow({
      mediaKind: 'video',
      element: 599.1,
      party: 600,
      seekSeconds: 0.7,
      seconds: 10,
    })

    expect(run.seeks).toBe(1)
    expect(settledWithin(run, SYNC_BOUND_SECONDS)).toBeLessThanOrEqual(RECONVERGE_SECONDS)
    expect(settledWithin(run, SYNC_BOUND_SECONDS)).toBeCloseTo(4.7, 6)
  })

  it.each(TIER_CASES)(
    'nudges a $mediaKind drift at the seek boundary back within 0.5 s in 5 s, and seeks one beyond it',
    ({ mediaKind, seekBoundary }) => {
      const atBoundary = follow({
        mediaKind,
        element: 0,
        party: seekBoundary,
        seekSeconds: 0,
        seconds: RECONVERGE_SECONDS,
      })
      const beyondBoundary = decidePartySync({
        mediaKind,
        position: 0,
        target: seekBoundary + 0.01,
      })

      expect(atBoundary.seeks).toBe(0)
      expect(Math.abs(atBoundary.steps[atBoundary.steps.length - 1].drift)).toBeLessThanOrEqual(SYNC_BOUND_SECONDS + 1e-9)
      expect(beyondBoundary.action).toBe('seek')
    },
  )

  it.each<PartySyncEvent>(['join', 'seek', 'item-start'])('seeks once on a %s inside the nudge range and then nudges', event => {
    const run = follow({
      mediaKind: 'video',
      element: 599.7,
      party: 600,
      seekSeconds: 0.2,
      seconds: 10,
      event,
    })

    expect(run.seeks).toBe(1)
    expect(run.steps[0].action).toBe('seek')
    const afterLanding = run.steps.find(step => step.action !== 'seek' && step.action !== 'seeking')
    expect(afterLanding?.action).toBe('nudge')
  })
})
