import { expect, type Page } from '@playwright/test'

export interface SubtitlePixels {
  changed: number
  total: number
  authoredMaskOverlap: number
  bitmapMaskOverlap: number
  tints: { yellow: number; green: number; white: number; cyan: number; orange: number }
  bounds: { x: number; y: number; width: number; height: number } | null
}

/** Screenshots include native cues and sibling overlays; video.drawImage does not. */
export async function captureSubtitleFrame(
  page: Page,
  sourceTime?: number,
  sourceOrigin: () => number = () => 0,
  hideChrome = true,
): Promise<Buffer> {
  const video = page.locator('video')
  await expect.poll(async () => {
    const frame = await video.evaluateAll(elements => {
      const element = elements[0]
      if (!(element instanceof HTMLVideoElement)) return null
      const box = element.getBoundingClientRect()
      return { ready: element.readyState >= 2 && !element.seeking,
        width: element.videoWidth, height: element.videoHeight,
        visible: box.width > 0 && box.height > 0, time: element.currentTime }
    })
    return frame !== null && frame.ready && frame.visible && frame.width > 0 && frame.height > 0
      && (sourceTime === undefined || Math.abs(frame.time + sourceOrigin() - sourceTime) < 0.15)
  }, { timeout: 60_000, message: 'A decoded frame at the expected source time is required.' }).toBe(true)
  const box = await video.boundingBox()
  if (!box) throw new Error('No displayed video rectangle.')
  const size = await video.evaluate(element => {
    if (!(element instanceof HTMLVideoElement)) throw new Error('Expected video.')
    return { width: element.videoWidth, height: element.videoHeight }
  })
  const scale = Math.min(box.width / size.width, box.height / size.height)
  const width = size.width * scale, height = size.height * scale
  const clip = { x: box.x + (box.width-width)/2, y: box.y + (box.height-height)/2, width, height }
  return page.screenshot({
    clip, scale: 'css',
    ...(hideChrome ? { animations: 'disabled' as const,
      style: '[data-cinema-chrome] { visibility: hidden !important; }' } : {}),
  })
}

export async function compareSubtitleFrames(
  page: Page,
  before: Buffer,
  after: Buffer,
  normalizeToSource = false,
): Promise<SubtitlePixels> {
  return page.evaluate(async ({ beforeUrl, afterUrl, normalizeToSource }) => {
    async function pixels(url: string) {
      const image = new Image()
      image.src = url
      await image.decode()
      const canvas = document.createElement('canvas')
      canvas.width = normalizeToSource ? 640 : image.width
      canvas.height = normalizeToSource ? 360 : image.height
      const context = canvas.getContext('2d', { willReadFrequently: true })!
      context.drawImage(image, 0, 0, canvas.width, canvas.height)
      return context.getImageData(0, 0, canvas.width, canvas.height)
    }
    const a = await pixels(beforeUrl)
    const b = await pixels(afterUrl)
    if (a.width !== b.width || a.height !== b.height) {
      throw new Error('Subtitle comparison requires the same viewport.')
    }
    let changed = 0, left = a.width, top = a.height, right = -1, bottom = -1
    const tints = { yellow: 0, green: 0, white: 0, cyan: 0, orange: 0 }
    const masks = { authored: { intersection: 0, union: 0 }, bitmap: { intersection: 0, union: 0 } }
    // Ignore the frame perimeter; the screenshot hides only the playback chrome.
    for (let y = Math.ceil(a.height * 0.1); y < a.height; y++) {
      for (let x = Math.ceil(a.width * 0.05); x < a.width * 0.95; x++) {
        const offset = (y * a.width + x) * 4
        const differs = Math.max(...[0, 1, 2].map(channel =>
          Math.abs(a.data[offset + channel]! - b.data[offset + channel]!),
        )) >= 32
        const sourceX = x * 640 / a.width, sourceY = y * 360 / a.height
        for (const [name, unit] of [['authored', 18], ['bitmap', 32]] as const) {
          const band = Math.floor((sourceY-54)/16)
          const expected = band >= 0 && band < 3 && sourceX >= 64 && sourceX < 64+unit*(band+1)
          if (differs && expected) masks[name].intersection++
          if (differs || expected) masks[name].union++
        }
        if (!differs) continue
        const red = b.data[offset]!, green = b.data[offset+1]!, blue = b.data[offset+2]!
        if (red > 180 && green > 180 && blue < 100) tints.yellow++
        if (red < 100 && green > 180 && blue < 100) tints.green++
        if (red > 180 && green > 180 && blue > 180) tints.white++
        if (red < 100 && green > 180 && blue > 180) tints.cyan++
        if (red > 180 && green > 80 && green < 180 && blue < 100) tints.orange++
        changed++
        left = Math.min(left, x); right = Math.max(right, x)
        top = Math.min(top, y); bottom = Math.max(bottom, y)
      }
    }
    return {
      changed, tints, total: a.width * a.height,
      authoredMaskOverlap: masks.authored.intersection / Math.max(1, masks.authored.union),
      bitmapMaskOverlap: masks.bitmap.intersection / Math.max(1, masks.bitmap.union),
      bounds: changed ? { x: left / a.width, y: top / a.height,
        width: (right-left+1) / a.width, height: (bottom-top+1) / a.height } : null,
    }
  }, {
    beforeUrl: `data:image/png;base64,${before.toString('base64')}`,
    afterUrl: `data:image/png;base64,${after.toString('base64')}`,
    normalizeToSource,
  })
}

export async function inspectNativeSubtitleState(page: Page) {
  return page.locator('video').evaluateAll(elements => elements.map(element => {
    if (!(element instanceof HTMLVideoElement)) return null
    return {
      time: element.currentTime, duration: element.duration, src: element.src, currentSrc: element.currentSrc,
      paused: element.paused, seeking: element.seeking, readyState: element.readyState,
      tracks: Array.from(element.textTracks).map(track => {
        const cues = Array.from(track.cues ?? [])
        const describe = (cue: TextTrackCue) => ({
          start: cue.startTime, end: cue.endTime, text: cue instanceof VTTCue ? cue.text : '',
          belongsToTrack: cue.track === track, containedInCues: cues.includes(cue),
        })
        return { mode: track.mode, label: track.label, cues: cues.map(describe),
          activeCues: Array.from(track.activeCues ?? []).map(describe) }
      }),
      trackElements: Array.from(element.querySelectorAll('track')).map(track => ({
        key: track.dataset.subtitleKey, src: track.src, readyState: track.readyState,
      })),
    }
  }))
}

export async function observeAdvancingVideo(page: Page) {
  return page.locator('video').evaluate(element => {
    if (!(element instanceof HTMLVideoElement)) throw new Error('Expected video.')
    return new Promise<{ first: number; second: number; presentedFrames: number }>((resolve, reject) => {
      let first: number | null = null
      let callback = 0
      const timeout = window.setTimeout(() => {
        element.cancelVideoFrameCallback(callback)
        reject(new Error('Video did not present two advancing decoded frames.'))
      }, 10_000)
      const observe: VideoFrameRequestCallback = (_now, metadata) => {
        if (first !== null && metadata.mediaTime > first) {
          window.clearTimeout(timeout)
          resolve({ first, second: metadata.mediaTime, presentedFrames: metadata.presentedFrames })
        } else {
          first = metadata.mediaTime
          callback = element.requestVideoFrameCallback(observe)
        }
      }
      callback = element.requestVideoFrameCallback(observe)
    })
  })
}

export async function captureViewerFrame(page: Page, sourceTime?: number, sourceOrigin: () => number = () => 0) {
  return captureSubtitleFrame(page, sourceTime, sourceOrigin, false)
}

export async function cinemaGeometry(page: Page) {
  return page.locator('video').evaluate(video => {
    if (!(video instanceof HTMLVideoElement)) throw new Error('Expected video.')
    const rect = video.getBoundingClientRect()
    const scale = Math.min(rect.width / video.videoWidth, rect.height / video.videoHeight)
    const width = video.videoWidth * scale, height = video.videoHeight * scale
    const top = rect.y + (rect.height-height)/2, left = rect.x + (rect.width-width)/2
    const root = video.closest('[role="dialog"]')!
    const header = root.querySelector('header[data-cinema-chrome]')!
    const footer = root.querySelector('footer[data-cinema-chrome]')!
    return { content: { top, left, right: left+width, bottom: top+height, width, height },
      header: header.getBoundingClientRect().toJSON(), footer: footer.getBoundingClientRect().toJSON(),
      viewport: { width: innerWidth, height: innerHeight },
      headerOpacity: getComputedStyle(header).opacity, footerOpacity: getComputedStyle(footer).opacity }
  })
}
