import { describe, expect, it } from 'vitest'
import { waitingLine } from '../../components/playback-waiting-text'
import {
  abandonUnjoinedWait,
  acceptWaitGeneration,
  acceptWaitStage,
  attachWaitPicture,
  awaitSeekAcceptance,
  beginChangeWait,
  beginStallWait,
  endWait,
  joinWait,
  requestWait,
  waitReached,
  type PlaybackWaiting
} from '../playback-waiting'

const skipBy = (current: PlaybackWaiting | null, step: number, at: number, from = 600) =>
  requestWait(current, 'skip', (current?.target ?? from) + step, at)

describe('playback waiting', () => {
  it('begins a skip wait at the input, before the player has seen it', () => {
    const wait = requestWait(null, 'skip', 610, 1000)

    expect(wait).toMatchObject({
      cause: 'skip',
      target: 610,
      startedAt: 1000,
      stage: null,
      joined: false,
      picture: null
    })
  })

  it('moves a wait in progress from its previous target and keeps its start time', () => {
    let wait = skipBy(null, 10, 1000)
    wait = skipBy(wait, 10, 1100)
    wait = skipBy(wait, 10, 1200)

    expect(wait.target).toBe(630)
    expect(wait.startedAt).toBe(1000)
    expect(wait.cause).toBe('skip')
  })

  it('keeps a start a start when the viewer skips before the picture arrives', () => {
    const start = requestWait(null, 'start', 600, 1000)
    const skipped = requestWait(start, 'skip', 610, 1100)

    expect(skipped).toMatchObject({ cause: 'start', target: 610, startedAt: 1000 })
  })

  it('begins a new wait for every Play, with its own start time', () => {
    const earlier = requestWait(null, 'start', 600, 1000)
    const next = requestWait(earlier, 'start', null, 5000)

    expect(next).toMatchObject({ cause: 'start', target: null, startedAt: 5000 })
    expect(next.request).not.toBe(earlier.request)
  })

  it('lets the player take over the input wait whose command reaches it', () => {
    const input = requestWait(null, 'skip', 610, 1000)
    const joined = joinWait(input, 'skip', 610, 1180)

    expect(joined).toMatchObject({ joined: true, target: 610, startedAt: 1000, request: input.request })
  })

  it('leaves the newer input in place when a command for an earlier target reaches the player', () => {
    let wait = requestWait(null, 'skip', 5025, 1000)
    wait = joinWait(wait, 'skip', 5025, 1100)
    wait = skipBy(wait, 10, 1200)
    wait = skipBy(wait, 10, 1300)
    wait = skipBy(wait, 10, 1400)

    expect(joinWait(wait, 'skip', 5035, 1500)).toBe(wait)
    expect(wait).toMatchObject({ target: 5055, joined: false, startedAt: 1000 })
  })

  it('begins a wait for a command no input announced, such as a seek from another device', () => {
    const wait = joinWait(null, 'skip', 2400, 3000)

    expect(wait).toMatchObject({ cause: 'skip', target: 2400, startedAt: 3000, joined: true })
  })

  it('moves a wait the player holds to the target of a later command and keeps its start time', () => {
    const held = joinWait(null, 'skip', 2400, 3000)
    const moved = joinWait(held, 'skip', 1200, 3400)

    expect(moved).toMatchObject({ target: 1200, startedAt: 3000, joined: true })
    expect(moved.request).not.toBe(held.request)
  })

  it('names a start from the beginning and a command at zero as one target', () => {
    const play = requestWait(null, 'start', null, 1000)

    expect(joinWait(play, 'start', 0, 1050)).toMatchObject({ joined: true, target: null })
  })

  it('lets a start take over the Play that asked for it where the player resumes', () => {
    const play = requestWait(null, 'start', null, 1000)
    const resumed = joinWait(play, 'start', 1234, 1050)

    expect(resumed).toMatchObject({ joined: true, target: 1234, startedAt: 1000, request: play.request })
  })

  it('keeps the target of a skip made during a start when the start reaches the player', () => {
    const skipped = requestWait(requestWait(null, 'start', 1234, 1000), 'skip', 1244, 1040)
    const starting = joinWait(skipped, 'start', 1234, 1050)

    expect(starting).toMatchObject({ target: 1244, joined: false })
    expect(requestWait(starting, 'skip', starting.target! + 10, 1060)).toMatchObject({ cause: 'start', target: 1254 })
    expect(joinWait(starting, 'skip', 1244, 1100)).toMatchObject({ target: 1244, joined: true, startedAt: 1000 })
  })

  it('lets a start accept any generation for the wait it already holds', () => {
    const held = joinWait(null, 'skip', 610, 1000)
    const seeking = awaitSeekAcceptance(held, held.request)

    expect(joinWait(seeking, 'start', 610, 1100)).toMatchObject({ generation: 0, request: held.request })
    expect(waitReached(joinWait(seeking, 'start', 610, 1100), held.request, 1)).toBe(true)
  })

  it('accepts a stage only once the latest seek has a generation, and only from that generation on', () => {
    let wait = joinWait(requestWait(null, 'skip', 5025, 1000), 'skip', 5025, 1100)
    wait = awaitSeekAcceptance(wait, wait.request)!

    expect(acceptWaitStage(wait, wait.request, 'producing', 6)).toBe(wait)
    wait = acceptWaitGeneration(wait, wait.request, 7)!
    expect(acceptWaitStage(wait, wait.request, 'producing', 6)).toBe(wait)
    expect(acceptWaitStage(wait, wait.request, 'starting', 7)?.stage).toBe('starting')
  })

  it('never shows the stage of a superseded skip for the newer target', () => {
    let wait = joinWait(requestWait(null, 'skip', 5025, 1000), 'skip', 5025, 1100)
    const first = wait.request
    wait = acceptWaitGeneration(awaitSeekAcceptance(wait, first), first, 7)!
    wait = acceptWaitStage(wait, first, 'producing', 7)!
    expect(waitingLine(wait, 4000)).toEqual({ key: 'player.waiting.producingFrom', time: '1:23:45' })

    wait = requestWait(wait, 'skip', 2400, 4100)
    // The answer for 1:23:45 arrives after the viewer moved on to 0:40:00.
    wait = acceptWaitStage(wait, first, 'starting', 7)!
    wait = acceptWaitGeneration(wait, first, 7)!

    expect(wait.stage).toBeNull()
    expect(waitingLine(wait, 4200)).toEqual({ key: 'player.waiting.producingFrom', time: '40:00' })
  })

  it('takes the stage of a busy start answer, which names no generation, and clears it for an answer without one', () => {
    let wait = joinWait(requestWait(null, 'start', null, 1000), 'start', 0, 1020)
    wait = acceptWaitStage(wait, wait.request, 'awaiting_video_slot', null)!

    expect(wait).toMatchObject({ stage: 'awaiting_video_slot', startedAt: 1000 })
    expect(acceptWaitStage(wait, wait.request, null, null)?.stage).toBeNull()
  })

  it('reaches its target only on the generation the server accepted for the latest seek', () => {
    let wait = joinWait(null, 'skip', 610, 1000)
    wait = awaitSeekAcceptance(wait, wait.request)!

    expect(waitReached(wait, wait.request, 1)).toBe(false)
    wait = acceptWaitGeneration(wait, wait.request, 2)!
    expect(waitReached(wait, wait.request, 1)).toBe(false)
    expect(waitReached(wait, wait.request, 2)).toBe(true)
    expect(waitReached(wait, null, 2)).toBe(false)
  })

  it('ends only the request it was asked to end', () => {
    const held = joinWait(null, 'skip', 610, 1000)
    const newer = requestWait(held, 'skip', 620, 1100)

    expect(endWait(newer, held.request)).toBe(newer)
    expect(endWait(newer, newer.request)).toBeNull()
  })

  it('drops an input whose request never reached the player, and keeps one the player holds', () => {
    const input = requestWait(null, 'skip', 610, 1000)

    expect(abandonUnjoinedWait(input)).toBeNull()
    const held = joinWait(input, 'skip', 610, 1100)
    expect(abandonUnjoinedWait(held)).toBe(held)
  })

  it('begins a change at its position, reached only once the player accepts the replacement, and keeps the start time of a wait in progress', () => {
    const change = beginChangeWait(null, 'quality', 455, 1000)

    expect(change).toMatchObject({ cause: 'change', change: 'quality', target: 455, startedAt: 1000, joined: true, generation: null })
    expect(waitReached(change, change.request, 1)).toBe(false)
    expect(waitReached(acceptWaitGeneration(change, change.request, 0), change.request, 1)).toBe(true)
    const skip = joinWait(null, 'skip', 610, 2000)
    expect(beginChangeWait(skip, 'subtitles', 455, 2100)).toMatchObject({ cause: 'change', startedAt: 2000 })
  })

  it('keeps the target of a skip on its way to the player when a change begins', () => {
    const skip = requestWait(null, 'skip', 0, 1000)
    const changing = beginChangeWait(skip, 'subtitles', 2, 1010)

    expect(changing).toMatchObject({ target: 0, joined: false, startedAt: 1000 })
    expect(requestWait(changing, 'skip', changing.target! + 1, 1020).target).toBe(1)
    expect(joinWait(changing, 'skip', 0, 1100)).toMatchObject({ cause: 'skip', target: 0, joined: true })
  })

  it('holds the captured frame only for the change it was captured for', () => {
    const change = beginChangeWait(null, 'quality', 455, 1000)
    const skipped = requestWait(change, 'skip', 610, 1050)

    expect(attachWaitPicture(change, change.request, 'blob:frame')?.picture).toBe('blob:frame')
    expect(attachWaitPicture(skipped, change.request, 'blob:frame')).toBe(skipped)
    expect(skipped).toMatchObject({ cause: 'skip', picture: null, startedAt: 1000 })
  })

  it('begins a stall only outside another wait, and a stall never counts as reaching a target', () => {
    const skip = joinWait(null, 'skip', 610, 1000)

    expect(beginStallWait(skip, 2000)).toBe(skip)
    const stall = beginStallWait(null, 2000)
    expect(stall).toMatchObject({ cause: 'stall', target: null, startedAt: 2000, joined: true })
    expect(waitReached(stall, stall.request, 5)).toBe(false)
  })
})
