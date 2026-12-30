import { beforeEach, describe, expect, it, vi } from 'vitest'
import { MediaCompatibilityError } from '../media-delivery'
import { resolveSpokenSource } from '../spoken-delivery'

const { deliver } = vi.hoisted(() => ({ deliver: vi.fn() }))

vi.mock('@/shared/api-client/gen/endpoints', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/shared/api-client/gen/endpoints')>()),
  postStreamDelivery: deliver,
}))

const file = 'spokenFile00000000001'
const url = `/api/stream/original/spoken?id=${file}&owner=listener`
const signal = new AbortController().signal

function audio(): HTMLAudioElement {
  const element = document.createElement('audio')
  vi.spyOn(element, 'canPlayType').mockImplementation(type => type === 'audio/mpeg' ? 'probably' : '')
  return element
}

beforeEach(() => { deliver.mockReset() })

describe('the source of a file of a book', () => {
  it('is asked for as a file of a spoken item, for a browser that misses places in some MP3 files', async () => {
    deliver.mockResolvedValue({ kind: 'original', url })

    await expect(resolveSpokenSource(audio(), file, signal)).resolves.toEqual({ url, kind: 'original' })
    const [request] = deliver.mock.calls[0]
    expect(request).toMatchObject({ kind: 'spoken', id: file, containers: ['mp3'], audioCodecs: ['mp3'] })
    expect(request).not.toHaveProperty('findsPlacesInMp3')
  })

  it.each(['copy', 'cached', 'encoded'] as const)('is the address of the server for %s', async (kind) => {
    const selection = { container: 'mp4', transport: 'file', videoStreamIndex: null, audioStreamIndex: 0 }
    deliver.mockResolvedValue({ kind, url, selection, reason: kind === 'encoded' ? 'audio_codec_unsupported' : null })

    await expect(resolveSpokenSource(audio(), file, signal)).resolves.toEqual({ url, kind })
  })

  it('has no address yet while the member\'s other conversions run', async () => {
    deliver.mockResolvedValue({ kind: 'encoded', url: null })

    await expect(resolveSpokenSource(audio(), file, signal)).resolves.toEqual({ kind: 'encoded', url: null })
  })

  it('is refused without an address for a file that plays', async () => {
    deliver.mockResolvedValue({ kind: 'original', url: null })

    await expect(resolveSpokenSource(audio(), file, signal)).rejects.toThrow('Invalid media delivery response')
  })

  it('names why a file cannot play here', async () => {
    deliver.mockResolvedValue({ kind: 'incompatible', url: null, reason: 'audio_too_long_to_convert' })

    const refusal = resolveSpokenSource(audio(), file, signal)
    await expect(refusal).rejects.toBeInstanceOf(MediaCompatibilityError)
    await expect(refusal).rejects.toMatchObject({ reason: 'audio_too_long_to_convert' })
  })

  it('tells the server which source failed, and gives up when it offers the same one again', async () => {
    deliver.mockResolvedValue({ kind: 'original', url: `${url}&expires=2` })

    await expect(resolveSpokenSource(audio(), file, signal, `${url}&expires=1`))
      .rejects.toMatchObject({ reason: 'browser_rejected_source' })
    expect(deliver.mock.calls[0][0]).toMatchObject({ sourcePlaybackFailed: true })
  })
})
