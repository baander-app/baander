import { describe, expect, it } from 'vitest'
import { EpisodeCountdown } from '../episode-countdown'

const next = {
  sourceEpisodeId: 'e1',
  sourceVideoId: 'video',
  targetEpisodeId: 'e2',
  targetVideoId: 'next',
  title: 'Episode 2'
}
const playing = {
  generation: 'viewing-1',
  available: true,
  active: true,
  cancelled: false,
  playing: true,
  ended: false,
  seeking: false,
  eligible: true,
  offer: next
}

describe('episode countdown', () => {
  it('counts ten seconds from credits, while a manual pause freezes the deadline', () => {
    const countdown = new EpisodeCountdown()
    expect(countdown.update(playing, 0)).toBe(10)
    expect(countdown.update({ ...playing, playing: false }, 2_000)).toBe(8)
    expect(countdown.update({ ...playing, playing: false }, 20_000)).toBe(8)
    expect(countdown.update(playing, 20_000)).toBe(8)
    expect(countdown.update({ ...playing, playing: false, ended: true }, 28_000)).toBe(0)
    countdown.commit()
    expect(countdown.update(playing, 29_000)).toBeNull()
  })

  it('begins with ten at any reading of the clock', () => {
    // 25780.315 + 10000 - 25780.315 is a little more than 10000.
    expect(new EpisodeCountdown().update(playing, 25_780.315)).toBe(10)
  })

  it('offers the full count at physical end when no credit marker qualifies', () => {
    const countdown = new EpisodeCountdown()
    expect(countdown.update({ ...playing, eligible: false }, 0)).toBeNull()
    const ended = { ...playing, playing: false, ended: true }
    expect(countdown.update(ended, 14_000)).toBe(10)
    expect(countdown.update(ended, 23_000)).toBe(1)
    expect(countdown.update(ended, 24_000)).toBe(0)
  })

  it('discards the offer on seek back and does not offer after cancel for the same viewing', () => {
    const countdown = new EpisodeCountdown()
    expect(countdown.update(playing, 0)).toBe(10)
    expect(countdown.update({ ...playing, seeking: true, eligible: false }, 3_000)).toBeNull()
    expect(countdown.update(playing, 8_000)).toBe(10)
    countdown.commit()
    expect(countdown.update({ ...playing, active: false }, 9_000)).toBeNull()
    expect(countdown.update(playing, 10_000)).toBeNull()
    expect(countdown.update({ ...playing, generation: 'viewing-2' }, 10_001)).toBe(10)
  })

  it('offers a fresh count if the physical end changes the logical successor', () => {
    const countdown = new EpisodeCountdown()
    expect(countdown.update(playing, 0)).toBe(10)
    expect(countdown.update({
      ...playing,
      playing: false,
      ended: true,
      offer: { ...next, targetEpisodeId: 'e3', title: 'Episode 3' }
    }, 6_000)).toBe(10)
  })

  it('holds hidden across ownership loss and starts fresh after the transfer', () => {
    const countdown = new EpisodeCountdown()
    expect(countdown.update(playing, 0)).toBe(10)
    expect(countdown.update({ ...playing, active: false }, 9_000)).toBeNull()
    expect(countdown.update(playing, 11_000)).toBe(10)
  })
})
