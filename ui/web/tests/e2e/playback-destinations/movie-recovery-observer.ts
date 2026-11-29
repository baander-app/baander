import type { Page } from '@playwright/test'

export interface RecoveryFrame {
  at: number
  localTime: number
  sourceTime: number
  height: number
  marker: 'blue' | 'red' | 'unknown'
  band: number | null
  subtitle: boolean
}

export interface RecoveryAudio {
  at: number
  sourceTime: number
  frequency: number
  rms: number
}

export interface RecoveryObservation {
  startedAt: number
  committedPosition?: number
  frames: RecoveryFrame[]
  audio: RecoveryAudio[]
  events: { at: number; name: string }[]
  observationErrors: string[]
}

interface RecoveryProbe {
  origin: number
  observation: RecoveryObservation
  begin(): number
  stop(): Promise<RecoveryObservation>
}

declare global {
  interface Window {
    movieRecoveryProbe?: RecoveryProbe
  }
}

export async function installRecoveryObserver(page: Page) {
  await page.evaluate(async () => {
    const video = document.querySelector('video')
    if (!(video instanceof HTMLVideoElement)) throw new Error('Movie video is unavailable.')
    const audioContext = new AudioContext()
    const analyser = audioContext.createAnalyser()
    analyser.fftSize = 4096
    analyser.smoothingTimeConstant = 0
    const source = audioContext.createMediaElementSource(video)
    const output = audioContext.createGain()
    output.gain.value = 0
    source.connect(analyser)
    analyser.connect(output)
    output.connect(audioContext.destination)
    await audioContext.resume()
    const canvas = document.createElement('canvas')
    canvas.width = 9
    canvas.height = 1
    const pixels = canvas.getContext('2d', { willReadFrequently: true })!
    const observation: RecoveryObservation = {
      startedAt: performance.now(), frames: [], audio: [], events: [], observationErrors: [],
    }
    const probe: RecoveryProbe = {
      origin: 0,
      observation,
      begin() {
        observation.startedAt = performance.now()
        observation.frames.length = 0
        observation.audio.length = 0
        observation.events.length = 0
        return observation.startedAt
      },
      async stop() {
        video.cancelVideoFrameCallback(callback)
        clearInterval(audioTimer)
        for (const [name, handler] of handlers) video.removeEventListener(name, handler)
        source.disconnect()
        analyser.disconnect()
        output.disconnect()
        await audioContext.close()
        delete window.movieRecoveryProbe
        return observation
      },
    }
    window.movieRecoveryProbe = probe
    const samplePixel = (x: number, y: number, column: number) =>
      pixels.drawImage(video, x * video.videoWidth / 3840, y * video.videoHeight / 2160, 1, 1, column, 0, 1, 1)
    let callback = 0
    const frame: VideoFrameRequestCallback = (at, metadata) => {
      try {
        samplePixel(32, 32, 0)
        samplePixel(420, 250, 1)
        for (let bit = 0; bit < 7; bit++) samplePixel(288 + 64 * bit, 32, bit + 2)
        const colors = pixels.getImageData(0, 0, canvas.width, 1).data
        let band: number | null = 0
        for (let column = 2; column < canvas.width; column++) {
          const brightness = colors[column * 4]!
          if (brightness >= 40 && brightness <= 210) {
            band = null
            break
          }
          band = band * 2 + Number(brightness > 210)
        }
        observation.frames.push({
          at, localTime: metadata.mediaTime, sourceTime: metadata.mediaTime + probe.origin,
          height: metadata.height,
          marker: colors[2]! > 140 && colors[0]! < 100 ? 'blue'
            : colors[0]! > 140 && colors[2]! < 100 ? 'red' : 'unknown',
          band,
          subtitle: colors[4]! > 180 && colors[5]! > 180 && colors[6]! > 180,
        })
        if (observation.frames.length > 4000) observation.frames.shift()
      } catch (error) {
        if (observation.observationErrors.length < 5) {
          observation.observationErrors.push(error instanceof Error ? error.name : 'Pixel observation failed')
        }
      }
      callback = video.requestVideoFrameCallback(frame)
    }
    callback = video.requestVideoFrameCallback(frame)
    const timeData = new Float32Array(analyser.fftSize)
    const frequencyData = new Float32Array(analyser.frequencyBinCount)
    const audioTimer = window.setInterval(() => {
      if (video.paused || video.seeking) return
      analyser.getFloatTimeDomainData(timeData)
      analyser.getFloatFrequencyData(frequencyData)
      let peak = 1
      for (let index = 2; index < frequencyData.length; index++) {
        if (frequencyData[index]! > frequencyData[peak]!) peak = index
      }
      const energy = timeData.reduce((sum, value) => sum + value * value, 0) / timeData.length
      observation.audio.push({
        at: performance.now(), sourceTime: video.currentTime + probe.origin,
        frequency: peak * audioContext.sampleRate / analyser.fftSize, rms: Math.sqrt(energy),
      })
      if (observation.audio.length > 1000) observation.audio.shift()
    }, 100)
    const handlers = new Map<string, EventListener>()
    for (const name of ['waiting', 'stalled', 'seeking', 'seeked', 'playing', 'pause', 'error', 'emptied']) {
      const handler = () => {
        observation.events.push({ at: performance.now(), name })
        if (observation.events.length > 500) observation.events.shift()
      }
      handlers.set(name, handler)
      video.addEventListener(name, handler)
    }
  })
}

export interface RecoveryTarget {
  position: number
  continuing?: boolean
  height?: number
  subtitle?: boolean
  cueStart: number
  cueEnd: number
}

function matchesPictureMarker(frame: RecoveryFrame, time: number) {
  const band = Math.floor(time / 8)
  const expectedBand = time >= 16 && time < 896 ? 127 : band
  return frame.band === expectedBand && frame.marker === (band % 2 === 0 ? 'blue' : 'red')
}

export function stableRecovery(observation: RecoveryObservation, target: RecoveryTarget) {
  let first: RecoveryFrame | undefined
  let previous: RecoveryFrame | undefined
  let landed = false
  let sawSubtitle = target.subtitle !== true
  const interruptions = observation.events.filter(({ name }) => name === 'waiting' || name === 'stalled')
  for (const frame of observation.frames) {
    const expectedSubtitle = target.subtitle === true
      && frame.sourceTime >= target.cueStart && frame.sourceTime < target.cueEnd
    const markerMatches = matchesPictureMarker(frame, frame.sourceTime - 0.05)
      || matchesPictureMarker(frame, frame.sourceTime + 0.05)
    const subtitleTransition = target.subtitle === true && (
      Math.abs(frame.sourceTime - target.cueStart) < 0.05 || Math.abs(frame.sourceTime - target.cueEnd) < 0.05
    )
    const badFrame = !markerMatches
      || (!subtitleTransition && frame.subtitle !== expectedSubtitle)
      || (target.height !== undefined && frame.height !== target.height)
    if (landed && previous && frame.sourceTime - previous.sourceTime > (frame.at - previous.at) / 1000 + 0.25) {
      return null
    }
    const discontinuous = previous !== undefined && (
      frame.at - previous.at > 500
      || Math.abs(frame.sourceTime - previous.sourceTime - (frame.at - previous.at) / 1000) > 0.25
    )
    const stableStartAt = first?.at ?? frame.at
    if (badFrame || discontinuous || interruptions.some(({ at }) => at > stableStartAt && at <= frame.at)) {
      first = undefined
    }
    const latestPosition = target.continuing
      ? target.position + (frame.at - observation.startedAt) / 1000 + 0.25
      : target.position + 0.25
    if (!badFrame && frame.sourceTime >= target.position - 0.25 && frame.sourceTime <= latestPosition) {
      landed = true
    }
    if (landed && expectedSubtitle && frame.subtitle) sawSubtitle = true
    if (landed && !first && !badFrame && frame.sourceTime >= target.position - 0.25) {
      // A failed initial interval can recover later; retain the original action clock.
      first = frame
    }
    previous = frame
    if (!first || frame.at - first.at < 12_000) continue
    const stableStart = first
    const samples = observation.audio.filter(sample => sample.at >= stableStart.at && sample.at <= frame.at)
    const validAudio = samples.every(sample => {
      const markerFrequency = 400 + Math.floor(sample.sourceTime / 8) * 70
      const distanceToSwitch = Math.min(sample.sourceTime % 8, 8 - sample.sourceTime % 8)
      return distanceToSwitch < 0.15 || (sample.rms > 0.001 && Math.abs(sample.frequency - markerFrequency) < 35)
    })
    const continuousAudio = samples.length >= 100
      && samples[0]!.at - stableStart.at <= 250
      && frame.at - samples[samples.length - 1]!.at <= 250
      && samples.every((sample, index) => index === 0 || sample.at - samples[index - 1]!.at <= 250)
    if (!continuousAudio || !validAudio || !sawSubtitle) continue
    return { recoveredAt: first.at, completedAt: frame.at, recoveryMs: first.at - observation.startedAt }
  }
  return null
}

export async function readRecoveryObservation(page: Page) {
  return page.evaluate(() => {
    if (!window.movieRecoveryProbe) throw new Error('Recovery observer is unavailable.')
    return window.movieRecoveryProbe.observation
  })
}
