import { describe, expect, it } from 'vitest'
import { PartyClock } from '../services/party-clock'

const SERVER_EPOCH = Date.parse('2026-12-12T20:00:00Z')

interface ScheduledCallback {
  at: number
  callback: () => void
}

/** A local monotonic clock and timers that only move when the test advances them. */
class FakeTime {
  private current = 0
  private nextHandle = 1
  private readonly scheduled = new Map<number, ScheduledCallback>()

  readonly now = (): number => this.current

  readonly setTimeout = (callback: () => void, delayMs: number): number => {
    const handle = this.nextHandle
    this.nextHandle += 1
    this.scheduled.set(handle, {
      at: this.current + delayMs,
      callback,
    })
    return handle
  }

  readonly clearTimeout = (handle: number): void => {
    this.scheduled.delete(handle)
  }

  async advanceTo(instant: number): Promise<void> {
    await settlePromises()
    for (;;) {
      const next = this.nextDue(instant)
      if (next === null) {
        break
      }
      this.scheduled.delete(next.handle)
      this.current = next.at
      next.callback()
      await settlePromises()
    }
    this.current = instant
    await settlePromises()
  }

  async advance(milliseconds: number): Promise<void> {
    await this.advanceTo(this.current + milliseconds)
  }

  private nextDue(limit: number): (ScheduledCallback & { handle: number }) | null {
    let next: (ScheduledCallback & { handle: number }) | null = null
    for (const [handle, entry] of this.scheduled) {
      if (entry.at <= limit && (next === null || entry.at < next.at)) {
        next = {
          handle,
          ...entry,
        }
      }
    }
    return next
  }
}

async function settlePromises(): Promise<void> {
  for (let turn = 0; turn < 5; turn += 1) {
    await Promise.resolve()
  }
}

interface Trip {
  /** Milliseconds from the send to the server reading its clock. */
  up: number
  /** Milliseconds from the server reading its clock to the answer arriving. */
  down: number
}

type TripPlan = Trip | 'lost' | 'refused'

/**
 * A server whose clock reads `offset` ms ahead of the local monotonic clock. It reads its clock
 * when a request arrives, so a sample's error is half the difference of its two legs.
 */
class FakeServer {
  offset = SERVER_EPOCH
  readonly sentAt: number[] = []
  private readonly time: FakeTime
  private readonly plans: TripPlan[] = []
  private fallback: Trip = {
    up: 10,
    down: 10,
  }

  constructor(time: FakeTime) {
    this.time = time
  }

  plan(...trips: TripPlan[]): void {
    this.plans.push(...trips)
  }

  answerEveryRequestWith(trip: Trip): void {
    this.fallback = trip
  }

  readonly requestServerTime = (): Promise<number> => {
    this.sentAt.push(this.time.now())
    const trip = this.plans.shift() ?? this.fallback
    return new Promise<number>((resolve, reject) => {
      if (trip === 'lost') {
        return
      }
      if (trip === 'refused') {
        this.time.setTimeout(() => reject(new Error('socket closed')), 5)
        return
      }
      this.time.setTimeout(() => {
        const serverInstant = this.time.now() + this.offset
        this.time.setTimeout(() => resolve(serverInstant), trip.down)
      }, trip.up)
    })
  }
}

function setUp() {
  const time = new FakeTime()
  const server = new FakeServer(time)
  const clock = new PartyClock({
    requestServerTime: server.requestServerTime,
    now: time.now,
    timers: {
      setTimeout: time.setTimeout,
      clearTimeout: time.clearTimeout,
    },
  })
  return {
    time,
    server,
    clock,
  }
}

/** The estimate's error against the server's true clock, in milliseconds. */
function estimateError(clock: PartyClock, time: FakeTime, server: FakeServer): number | null {
  const estimate = clock.serverNow()
  return estimate === null ? null : estimate - (time.now() + server.offset)
}

describe('party clock', () => {
  it('has no estimate and is not settled before its first sample', () => {
    const { clock } = setUp()

    expect(clock.serverNow()).toBeNull()
    expect(clock.isSettled()).toBe(false)
  })

  it('estimates the server clock from the midpoint of a sample', async () => {
    const { time, server, clock } = setUp()
    server.answerEveryRequestWith({
      up: 30,
      down: 10,
    })

    clock.start()
    await time.advance(40)

    // Sent at 0, read by the server at 30, answered at 40: the clock takes the reading for the
    // midpoint, 20, so its estimate runs 10 ms ahead.
    expect(estimateError(clock, time, server)).toBe(10)
    await time.advance(5_000)
    expect(estimateError(clock, time, server)).toBe(10)
  })

  it('samples every second until it holds three samples and every 30 s after that', async () => {
    const { time, server, clock } = setUp()

    clock.start()
    await time.advanceTo(100_000)

    expect(server.sentAt).toEqual([0, 1_000, 2_000, 32_000, 62_000, 92_000])
  })

  it('counts as settled once it holds three samples', async () => {
    const { time, clock } = setUp()

    clock.start()
    await time.advanceTo(1_500)
    expect(clock.isSettled()).toBe(false)
    expect(clock.serverNow()).not.toBeNull()

    await time.advanceTo(2_020)
    expect(clock.isSettled()).toBe(true)
  })

  it('keeps sampling every second when a request is refused or never answered', async () => {
    const { time, server, clock } = setUp()
    server.plan(
      {
        up: 10,
        down: 10,
      },
      'refused',
      'lost',
    )

    clock.start()
    await time.advanceTo(3_500)
    expect(clock.isSettled()).toBe(false)

    await time.advanceTo(100_000)
    // The refused and the lost request bring no sample, so the third sample comes from the fifth request.
    expect(server.sentAt).toEqual([0, 1_000, 2_000, 3_000, 4_000, 34_000, 64_000, 94_000])
    expect(clock.isSettled()).toBe(true)
  })

  it('uses the sample with the lowest round trip among the last eight', async () => {
    const { time, server, clock } = setUp()
    server.plan(
      // Round trip 10 ms, error 0.
      {
        up: 5,
        down: 5,
      },
      // Round trip 80 ms, error +20 ms.
      {
        up: 60,
        down: 20,
      },
      // Round trip 40 ms, error +10 ms: the lowest once the first sample leaves the window.
      {
        up: 30,
        down: 10,
      },
    )
    // Round trip 100 ms, error +20 ms.
    server.answerEveryRequestWith({
      up: 70,
      down: 30,
    })

    clock.start()
    // The eighth request goes out at 152 s.
    await time.advanceTo(152_500)
    expect(server.sentAt).toHaveLength(8)
    expect(estimateError(clock, time, server)).toBe(0)

    // The ninth sample pushes the first out of the window.
    await time.advanceTo(182_500)
    expect(estimateError(clock, time, server)).toBe(10)

    await time.advanceTo(212_500)
    expect(estimateError(clock, time, server)).toBe(10)

    // The eleventh sample pushes the third out; the rest all have the 100 ms round trip.
    await time.advanceTo(242_500)
    expect(estimateError(clock, time, server)).toBe(20)
  })

  it('forgets its samples and samples every second again after a reconnect', async () => {
    const { time, server, clock } = setUp()

    clock.start()
    await time.advanceTo(10_000)
    expect(clock.isSettled()).toBe(true)

    clock.restart()
    expect(clock.isSettled()).toBe(false)
    expect(clock.serverNow()).toBeNull()

    await time.advanceTo(100_000)
    expect(server.sentAt).toEqual([0, 1_000, 2_000, 10_000, 11_000, 12_000, 42_000, 72_000])
    expect(clock.isSettled()).toBe(true)
  })

  it('after a page resume, estimates only from samples taken after it', async () => {
    const { time, server, clock } = setUp()
    server.answerEveryRequestWith({
      up: 50,
      down: 50,
    })

    clock.start()
    await time.advanceTo(31_900)
    expect(estimateError(clock, time, server)).toBe(0)

    // The request sent at 32 s would have the lowest round trip of all, 15 ms; the server reads
    // its clock at 32.005 s and the answer arrives after the resume.
    server.plan({
      up: 5,
      down: 10,
    })
    await time.advanceTo(32_010)
    // The local clock stood still for a minute of suspension while the server's went on.
    server.offset += 60_000
    // Samples after the resume take longer than the ones before it.
    server.answerEveryRequestWith({
      up: 100,
      down: 100,
    })
    clock.restart()
    await time.advanceTo(40_000)

    expect(clock.isSettled()).toBe(true)
    expect(estimateError(clock, time, server)).toBe(0)
  })

  it('stops sampling and ignores an answer that arrives after it stopped', async () => {
    const { time, server, clock } = setUp()
    server.plan({
      up: 10,
      down: 500,
    })

    clock.start()
    await time.advanceTo(100)
    clock.stop()
    await time.advanceTo(100_000)

    expect(server.sentAt).toEqual([0])
    expect(clock.serverNow()).toBeNull()
  })

  it('does not start sampling when restarted while stopped', async () => {
    const { time, server, clock } = setUp()

    clock.restart()
    await time.advanceTo(10_000)

    expect(server.sentAt).toEqual([])
  })
})
