import type {
  DownloadDeviceCapabilities,
  DownloadDeviceCapabilitiesScreenClass,
} from '@/shared/api-client/gen/endpoints'

export const AV1_PQ_CODEC = 'av01.0.08M.10.0.110.09.16.09.0'
export const AV1_HLG_CODEC = 'av01.0.08M.10.0.110.09.18.09.0'
export const AV1_PQ = AV1_PQ_CODEC
export const AV1_HLG = AV1_HLG_CODEC
export const AV1_SDR_CODEC = 'av01.0.08M.10'
export const HEVC_MAIN10_CODEC = 'hvc1.2.4.L120.B0'
export const HEVC_MAIN_CODEC = 'hvc1.1.6.L93.B0'
export const H264_CODEC = 'avc1.640028'
export const DOLBY_VISION_PROFILE5_CODEC = 'dvh1.05.06'

const VIDEO_BITRATE = 8_000_000
const VIDEO_FRAMERATE = 24
const PROBE_WIDTH = 1920
const PROBE_HEIGHT = 1080

interface VideoProbeOptions {
  width?: number
  height?: number
  transferFunction?: 'pq' | 'hlg'
  colorGamut?: 'rec2020'
  hdrMetadataType?: 'smpteSt2086'
}

function videoConfiguration(codec: string, options: VideoProbeOptions = {}): MediaDecodingConfiguration {
  return {
    type: 'file',
    video: {
      contentType: `video/mp4; codecs="${codec}"`,
      width: options.width ?? PROBE_WIDTH,
      height: options.height ?? PROBE_HEIGHT,
      bitrate: VIDEO_BITRATE,
      framerate: VIDEO_FRAMERATE,
      ...(options.transferFunction === undefined ? {} : { transferFunction: options.transferFunction }),
      ...(options.colorGamut === undefined ? {} : { colorGamut: options.colorGamut }),
      ...(options.hdrMetadataType === undefined ? {} : { hdrMetadataType: options.hdrMetadataType }),
    },
  }
}

async function decodes(configuration: MediaDecodingConfiguration): Promise<boolean> {
  const capabilities = typeof navigator === 'undefined' ? undefined : navigator.mediaCapabilities
  if (!capabilities || typeof capabilities.decodingInfo !== 'function') return false
  try {
    const answer = await capabilities.decodingInfo(configuration)
    return answer.supported
  } catch {
    return false
  }
}

const AUDIO_MIME_TYPES = {
  aac: ['audio/mp4; codecs="mp4a.40.2"', 'audio/aac'],
  ac3: ['audio/mp4; codecs="ac-3"', 'audio/ac3'],
  eac3: ['audio/mp4; codecs="ec-3"', 'audio/eac3'],
  flac: ['audio/mp4; codecs="fLaC"', 'audio/flac'],
  opus: ['audio/mp4; codecs="Opus"', 'audio/ogg; codecs=opus'],
  mp3: ['audio/mp4; codecs="mp3"', 'audio/mpeg'],
  alac: ['audio/mp4; codecs="alac"'],
} as const

function audioCodecs(): string[] {
  if (typeof document === 'undefined') return []
  const element = document.createElement('audio')
  if (typeof element.canPlayType !== 'function') return []
  const supported: string[] = []
  for (const [codec, types] of Object.entries(AUDIO_MIME_TYPES)) {
    if (types.some(type => element.canPlayType(type) !== '')) supported.push(codec)
  }
  return supported
}

function containers(): string[] {
  const result = ['mp4']
  if (typeof document === 'undefined') return result
  const element = document.createElement('video')
  if (typeof element.canPlayType === 'function') {
    if (element.canPlayType('video/webm') !== '') result.push('webm')
    if (element.canPlayType('video/quicktime') !== '') result.push('mov')
  }
  return result
}

function displaySize(): { width: number; height: number; longest: number } {
  const screenWidth = typeof window !== 'undefined' && window.screen?.width ? window.screen.width : 1920
  const screenHeight = typeof window !== 'undefined' && window.screen?.height ? window.screen.height : 1080
  const pixelRatio = typeof window !== 'undefined' && window.devicePixelRatio ? window.devicePixelRatio : 1
  const width = Math.round(screenWidth * pixelRatio)
  const height = Math.round(screenHeight * pixelRatio)
  const longest = Math.max(width, height, 1920)
  return { width: longest, height: longest, longest }
}

function screenClass(longestCssPixels: number): DownloadDeviceCapabilitiesScreenClass {
  const userAgent = typeof navigator === 'undefined' ? '' : navigator.userAgent
  if (longestCssPixels >= 3000) return 'tv_2160p'
  if (/smart-?tv|bravia|web0s|tizen|hbbtv|netcast/i.test(userAgent)) return 'tv_1080p'
  if (longestCssPixels <= 1000 && /iphone|android.*mobile|mobile/i.test(userAgent)) return 'phone'
  if (longestCssPixels <= 2400 && /ipad|tablet|android/i.test(userAgent)) return 'tablet'
  if (longestCssPixels <= 900) return 'phone'
  if (longestCssPixels <= 1400 && /touch|tablet|mobile/i.test(userAgent)) return 'tablet'
  return 'desktop'
}

function showsHdr(): boolean {
  if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') return false
  try {
    return window.matchMedia('(dynamic-range: high)').matches
  } catch {
    return false
  }
}

/**
 * Asks the renderer which download outputs the device decodes. HDR AV1 queries use the full
 * colour fields of the codec string so Chromium matches the requested transfer function.
 */
export async function probeDownloadDeviceCapabilities(): Promise<DownloadDeviceCapabilities> {
  const [
    h264,
    hevcMain,
    hevcMain10,
    av1Sdr8,
    av1Sdr10,
    hevcPq,
    hevcHlg,
    av1Pq,
    av1Hlg,
    dolbyVision5,
  ] = await Promise.all([
    decodes(videoConfiguration(H264_CODEC)),
    decodes(videoConfiguration(HEVC_MAIN_CODEC)),
    decodes(videoConfiguration(HEVC_MAIN10_CODEC)),
    decodes(videoConfiguration('av01.0.08M.08')),
    decodes(videoConfiguration(AV1_SDR_CODEC)),
    decodes(videoConfiguration(HEVC_MAIN10_CODEC, {
      transferFunction: 'pq',
      colorGamut: 'rec2020',
      hdrMetadataType: 'smpteSt2086',
    })),
    decodes(videoConfiguration(HEVC_MAIN10_CODEC, {
      transferFunction: 'hlg',
      colorGamut: 'rec2020',
    })),
    decodes(videoConfiguration(AV1_PQ_CODEC, {
      transferFunction: 'pq',
      colorGamut: 'rec2020',
      hdrMetadataType: 'smpteSt2086',
    })),
    decodes(videoConfiguration(AV1_HLG_CODEC, {
      transferFunction: 'hlg',
      colorGamut: 'rec2020',
    })),
    decodes(videoConfiguration(DOLBY_VISION_PROFILE5_CODEC, {
      transferFunction: 'pq',
      colorGamut: 'rec2020',
    })),
  ])

  const videoCodecs: string[] = []
  if (h264) videoCodecs.push('h264')
  if (hevcMain || hevcMain10 || hevcPq || hevcHlg) videoCodecs.push('hevc')
  if (av1Sdr8 || av1Sdr10 || av1Pq || av1Hlg) videoCodecs.push('av1')

  const tenBitVideoCodecs: string[] = []
  if (hevcMain10 || hevcPq || hevcHlg) tenBitVideoCodecs.push('hevc')
  if (av1Sdr10 || av1Pq || av1Hlg) tenBitVideoCodecs.push('av1')

  const pqVideoCodecs: string[] = []
  if (hevcPq) pqVideoCodecs.push('hevc')
  if (av1Pq) pqVideoCodecs.push('av1')

  const hlgVideoCodecs: string[] = []
  if (hevcHlg) hlgVideoCodecs.push('hevc')
  if (av1Hlg) hlgVideoCodecs.push('av1')

  const audio = audioCodecs()
  const tenBit = tenBitVideoCodecs.length > 0
  const pixelFormats = tenBit
    ? ['yuv420p', 'yuvj420p', 'nv12', 'yuv420p10le', 'p010le']
    : ['yuv420p', 'yuvj420p', 'nv12']
  const { width, height } = displaySize()
  const cssLongest = typeof window !== 'undefined' && window.screen
    ? Math.max(window.screen.width || 1920, window.screen.height || 1080)
    : 1920

  return {
    containers: containers(),
    videoCodecs,
    audioCodecs: audio,
    maxWidth: width,
    maxHeight: height,
    maxAudioChannels: audio.some(codec => ['ac3', 'eac3', 'flac', 'opus'].includes(codec)) ? 6 : 2,
    maxBitDepth: tenBit ? 10 : 8,
    pixelFormats,
    tenBitVideoCodecs,
    pqVideoCodecs,
    hlgVideoCodecs,
    dolbyVisionProfiles: dolbyVision5 ? [5] : [],
    hdrDisplay: showsHdr(),
    screenClass: screenClass(cssLongest),
  }
}

export const probeDeviceCapabilities = probeDownloadDeviceCapabilities
export const probeDownloadCapabilities = probeDownloadDeviceCapabilities
export const probeCapabilities = probeDownloadDeviceCapabilities
export default probeDownloadDeviceCapabilities
