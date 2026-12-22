import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  AV1_HLG_CODEC,
  AV1_PQ_CODEC,
  probeDownloadDeviceCapabilities,
} from '../services/capability-probe'

const originalMediaCapabilities = Object.getOwnPropertyDescriptor(navigator, 'mediaCapabilities')
const originalCanPlayType = HTMLMediaElement.prototype.canPlayType
const originalMatchMedia = Object.getOwnPropertyDescriptor(window, 'matchMedia')

afterEach(() => {
  if (originalMediaCapabilities) {
    Object.defineProperty(navigator, 'mediaCapabilities', originalMediaCapabilities)
  } else {
    Reflect.deleteProperty(navigator, 'mediaCapabilities')
  }
  HTMLMediaElement.prototype.canPlayType = originalCanPlayType
  if (originalMatchMedia) Object.defineProperty(window, 'matchMedia', originalMatchMedia)
  else Reflect.deleteProperty(window, 'matchMedia')
  vi.restoreAllMocks()
})

describe('download capability probe', () => {
  it('asks decodingInfo for AV1 PQ and HLG with the full colour codec strings', async () => {
    const calls: MediaDecodingConfiguration[] = []
    const decodingInfo = vi.fn(async (configuration: MediaDecodingConfiguration) => {
      calls.push(configuration)
      const contentType = configuration.video?.contentType ?? ''
      return {
        supported: contentType.includes('avc1')
          || contentType.includes('hvc1')
          || contentType.includes('av01')
          || contentType.includes('dvh1'),
        smooth: true,
        powerEfficient: true,
      }
    })
    Object.defineProperty(navigator, 'mediaCapabilities', {
      configurable: true,
      value: { decodingInfo },
    })
    HTMLMediaElement.prototype.canPlayType = vi.fn((type: string) =>
      type.includes('mp4a.40.2') || type.includes('ac-3') ? 'probably' : '')
    Object.defineProperty(window, 'matchMedia', {
      configurable: true,
      value: vi.fn((query: string) => ({ matches: query === '(dynamic-range: high)' })),
    })

    const device = await probeDownloadDeviceCapabilities()

    const av1Pq = calls.find(call =>
      call.video?.contentType === `video/mp4; codecs="${AV1_PQ_CODEC}"`
      && call.video.transferFunction === 'pq')
    const av1Hlg = calls.find(call =>
      call.video?.contentType === `video/mp4; codecs="${AV1_HLG_CODEC}"`
      && call.video.transferFunction === 'hlg')
    expect(AV1_PQ_CODEC).toBe('av01.0.08M.10.0.110.09.16.09.0')
    expect(AV1_HLG_CODEC).toBe('av01.0.08M.10.0.110.09.18.09.0')
    expect(av1Pq?.video).toMatchObject({ colorGamut: 'rec2020', hdrMetadataType: 'smpteSt2086' })
    expect(av1Hlg?.video).toMatchObject({ colorGamut: 'rec2020' })
    expect(device.pqVideoCodecs).toContain('av1')
    expect(device.pqVideoCodecs).toContain('hevc')
    expect(device.hlgVideoCodecs).toContain('av1')
    expect(device.tenBitVideoCodecs).toEqual(expect.arrayContaining(['av1', 'hevc']))
    expect(device.videoCodecs).toEqual(expect.arrayContaining(['h264', 'hevc', 'av1']))
    expect(device.dolbyVisionProfiles).toContain(5)
    expect(device.hdrDisplay).toBe(true)
    expect(device.containers).toContain('mp4')
    expect(device.audioCodecs).toEqual(expect.arrayContaining(['aac', 'ac3']))
    expect(device.maxAudioChannels).toBeGreaterThanOrEqual(6)
    expect(device.maxBitDepth).toBe(10)
    expect(device.screenClass).toBe('desktop')
  })
})
