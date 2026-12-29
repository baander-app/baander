import { describe, expect, it } from 'vitest'
import { parsePlaybackSnapshot, playbackRate, projectedPosition } from '../services/playback-protocol'

const snapshot = {
  schemaVersion: 1, publicId: 'playbackSession0000001', revision: 3,
  media: { kind: 'song', publicId: 'playbackSong000000001' },
  queue: ['playbackSong000000001'], currentTrackIndex: 0, position: 24,
  playbackState: 'paused', desiredState: 'playing', observedState: 'paused',
  selectedDestinationId: 'playbackTarget0000001', activeDestinationId: 'playbackSource0000001',
  activeIncarnationId: '01900000-0000-7000-8000-000000000001',
  transfer: {
    attemptId: '01900000-0000-7000-8000-000000000002', state: 'starting',
    sourceIncarnationId: '01900000-0000-7000-8000-000000000001',
    targetIncarnationId: '01900000-0000-7000-8000-000000000003',
    position: 24, desiredState: 'playing',
  },
  destinations: [],
  commands: [{
    id: '01900000-0000-7000-8000-000000000004',
    attemptId: '01900000-0000-7000-8000-000000000002', revision: 3,
    incarnationId: '01900000-0000-7000-8000-000000000003', epoch: 1,
    type: 'start', expiresAt: '2026-11-01T12:00:20Z',
    payload: {
      media: { kind: 'song', publicId: 'playbackSong000000001' },
      queue: ['playbackSong000000001'], currentTrackIndex: 0, position: 24, desiredState: 'playing',
    },
  }],
}

describe('playback wire snapshots', () => {
  it('accepts a subtitle-capable browser and its selected video track in the same snapshot', () => {
    const media = { kind: 'video', publicId: 'selectedVideo00000001', selectedSubtitleKey: 's2', selectedSubtitleRevision: 'source-revision' }
    const destination = {
      destinationId: snapshot.activeDestinationId, name: 'Cinema', kind: 'browser',
      capabilities: ['video', 'volume', 'subtitle-rendering'], incarnationId: snapshot.activeIncarnationId,
      epoch: 1, observedState: 'paused', position: 24, observedVolume: 1, available: true,
    }
    const command = { ...snapshot.commands[0], type: 'subtitle', payload: { ...snapshot.commands[0].payload, media } }
    const value = { ...snapshot, media, destinations: [destination], commands: [command] }
    expect(parsePlaybackSnapshot(value)).toEqual(value)
    expect(parsePlaybackSnapshot({ ...value, destinations: [{ ...destination, capabilities: ['unknown'] }] })).toBeNull()
    expect(parsePlaybackSnapshot({ ...value, commands: [{ ...command, type: 'unknown' }] })).toBeNull()
  })

  it('retains separate desired and observed state and complete command authority', () => {
    expect(parsePlaybackSnapshot(snapshot)).toEqual(snapshot)
  })

  it.each([
    { ...snapshot, schemaVersion: 2 },
    { ...snapshot, revision: -1 },
    { ...snapshot, observedState: undefined },
    { ...snapshot, currentTrackIndex: 4 },
    { ...snapshot, media: { kind: 'file', publicId: 'arbitrary' } },
    { ...snapshot, position: Infinity },
    { ...snapshot, commands: [{ ...snapshot.commands[0], incarnationId: null }] },
    { ...snapshot, commands: [{ ...snapshot.commands[0], payload: { position: 24 } }] },
    { ...snapshot, endpoint: { incarnationId: 'missing-destination-and-epoch' } },
  ])('ignores incomplete or unsupported wire state %#', (value) => {
    expect(parsePlaybackSnapshot(value)).toBeNull()
  })

  it('accepts an absent control result in a general snapshot', () => {
    const value = { ...snapshot, requestResult: null }
    expect(parsePlaybackSnapshot(value)).toEqual(value)
  })

  it('accepts queue-only command snapshots without changing the retained cursor', () => {
    const value = { ...snapshot, commands: [{ ...snapshot.commands[0], type: 'queue' }] }
    expect(parsePlaybackSnapshot(value)).toEqual(value)
  })

  it('accepts an idle snapshot without an endpoint credential', () => {
    const idle = {
      ...snapshot, media: null, queue: [], currentTrackIndex: 0, position: 0,
      playbackState: 'stopped', desiredState: 'stopped', observedState: 'unknown',
      selectedDestinationId: null, activeDestinationId: null, activeIncarnationId: null,
      viewing: { generation: null, previousGeneration: null, cancelled: false },
      transfer: null, commands: [],
    }
    expect(parsePlaybackSnapshot(idle)).toEqual(idle)
  })

  it('accepts TV, mobile, DLNA and Cast destinations and refuses a kind it does not know', () => {
    const tv = {
      destinationId: 'playbackTarget0000001', name: 'Living room TV', kind: 'tv',
      capabilities: ['song', 'video'], incarnationId: snapshot.commands[0].incarnationId,
      epoch: 1, observedState: 'paused', position: 24, observedVolume: null, available: true,
    }
    const value = { ...snapshot, destinations: [tv] }
    expect(parsePlaybackSnapshot(value)).toEqual(value)
    expect(parsePlaybackSnapshot({ ...value, destinations: [{ ...tv, kind: 'mobile' }] })).not.toBeNull()
    expect(parsePlaybackSnapshot({ ...value, destinations: [{ ...tv, kind: 'dlna' }] })).not.toBeNull()
    expect(parsePlaybackSnapshot({ ...value, destinations: [{ ...tv, kind: 'cast' }] })).not.toBeNull()
    expect(parsePlaybackSnapshot({ ...value, destinations: [{ ...tv, kind: 'unknown' }] })).toBeNull()
  })

  it('accepts an acknowledged volume-capable destination and volume command', () => {
    const value = {
      ...snapshot,
      destinations: [{
        destinationId: 'playbackTarget0000001', name: 'Desktop', kind: 'browser',
        capabilities: ['song', 'video', 'volume'], incarnationId: snapshot.commands[0].incarnationId,
        epoch: 1, observedState: 'paused', position: 24, observedVolume: 0.5, available: true,
      }],
      commands: [{ ...snapshot.commands[0], type: 'volume', payload: { ...snapshot.commands[0].payload, volume: 0.25 } }],
    }
    expect(parsePlaybackSnapshot(value)).toEqual(value)
    expect(parsePlaybackSnapshot({ ...value, commands: [{ ...value.commands[0], payload: { ...value.commands[0].payload, volume: 2 } }] })).toBeNull()
    expect(parsePlaybackSnapshot({ ...value, commands: [{ ...value.commands[0], payload: snapshot.commands[0].payload }] })).toBeNull()
    expect(parsePlaybackSnapshot({ ...value, destinations: [{ ...value.destinations[0], observedVolume: -1 }] })).toBeNull()
  })
})


describe('video viewing context in playback handoffs', () => {
  it.each(['episode', 'movie', 'extra'] as const)('preserves %s identity in snapshots and commands', titleKind => {
    const media = {
      kind: 'video',
      publicId: 'selectedVideo00000001',
      viewing: { titleKind, titleId: 'selectedTitle00000001' }
    }
    const value = {
      ...snapshot,
      media,
      commands: [{
        ...snapshot.commands[0],
        payload: { ...snapshot.commands[0].payload, media }
      }]
    }
    expect(parsePlaybackSnapshot(structuredClone(value))).toEqual(value)
  })

  it('requires the departing generation and an episode target for an advance command', () => {
    const generation = '01900000-0000-7000-8000-000000000006'
    const media = {
      kind: 'video',
      publicId: 'selectedVideo00000001',
      viewing: { titleKind: 'episode', titleId: 'selectedTitle00000001' }
    }
    const command = {
      ...snapshot.commands[0],
      type: 'advance',
      payload: { ...snapshot.commands[0].payload, media, sameFile: true, sourceGeneration: generation }
    }
    const value = {
      ...snapshot, media, commands: [command],
      viewing: { generation, previousGeneration: null, cancelled: false }
    }

    expect(parsePlaybackSnapshot(value)).toEqual(value)
    expect(parsePlaybackSnapshot({ ...value, commands: [{
      ...command,
      payload: { ...command.payload, sourceGeneration: undefined }
    }] })).toBeNull()
  })

  it.each([
    { kind: 'song', viewing: { titleKind: 'episode', titleId: 'selectedTitle00000001' } },
    { kind: 'video', viewing: { titleKind: 'series', titleId: 'selectedTitle00000001' } },
    { kind: 'video', viewing: { titleKind: 'episode', titleId: 'internal-or-invalid-id' } },
    { kind: 'video', viewing: null }
  ])('rejects malformed or nonvideo context %#', supplied => {
    expect(parsePlaybackSnapshot({
      ...snapshot,
      media: { publicId: 'selectedVideo00000001', ...supplied }
    })).toBeNull()
  })
})


describe('spoken items in the protocol', () => {
  const media = { kind: 'spoken', publicId: 'spokenItem00000000001' }
  const payload = { ...snapshot.commands[0].payload, media, rate: 1.5 }
  const phone = {
    destinationId: 'playbackTarget0000001', name: 'Phone', kind: 'mobile', capabilities: ['song', 'video', 'spoken'],
    incarnationId: snapshot.activeIncarnationId, epoch: 1, observedState: 'playing', position: 3600, observedVolume: null, available: true,
  }
  const value = { ...snapshot, media, rate: 1.5, position: 3600, destinations: [phone], commands: [{ ...snapshot.commands[0], type: 'rate', payload }] }

  it('reads a book with its rate, a device that plays books and a rate command', () => {
    expect(parsePlaybackSnapshot(value)).toEqual(value)
  })

  it.each([0, 0.45, 3.05, '1.5', Number.NaN, null])('refuses the rate %s', rate => {
    expect(parsePlaybackSnapshot({ ...value, rate })).toBeNull()
    expect(parsePlaybackSnapshot({ ...value, commands: [{ ...value.commands[0], payload: { ...payload, rate } }] })).toBeNull()
  })

  it('refuses a rate command without a rate, and a viewing context for a book', () => {
    expect(parsePlaybackSnapshot({ ...value, commands: [{ ...value.commands[0], payload: { ...payload, rate: undefined } }] })).toBeNull()
    expect(parsePlaybackSnapshot({ ...value, media: { ...media, viewing: { titleKind: 'movie', titleId: 'selectedTitle00000001' } } })).toBeNull()
  })

  it('still refuses a kind that nobody has defined', () => {
    expect(parsePlaybackSnapshot({ ...value, media: { ...media, kind: 'podcast' } })).toBeNull()
    expect(parsePlaybackSnapshot({ ...value, destinations: [{ ...phone, capabilities: ['podcast'] }] })).toBeNull()
  })

  it('reads a snapshot without a rate as rate 1', () => {
    const parsed = parsePlaybackSnapshot({ ...value, rate: undefined, commands: [] })
    expect(parsed).not.toBeNull()
    expect(playbackRate(parsed!)).toBe(1)
    expect(projectedPosition(parsed!, 10_000)).toBe(3610)
  })

  it('moves the time of another device at its rate', () => {
    expect(projectedPosition(parsePlaybackSnapshot(value)!, 10_000)).toBe(3615)
    expect(projectedPosition(parsePlaybackSnapshot({ ...value, rate: 0.5 })!, 10_000)).toBe(3605)
  })
})
