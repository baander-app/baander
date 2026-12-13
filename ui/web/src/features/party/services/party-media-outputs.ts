/** What the party controller reads from the media it plays. */
export interface PartyMediaObservation {
  /** The media position in the item, in seconds; during a seek, the position it lands on. */
  position: number
  paused: boolean
  /** The media reached the end of the item. */
  ended: boolean
  /** The media waits for data while it should play. */
  buffering: boolean
  /** A load or a seek has not landed yet. */
  settling: boolean
}

/**
 * The music players as the party drives them. The personal player registers it; it plays the
 * party's songs through the same audio elements and audio graph, so the member's volume and
 * equalizer apply, but it writes nothing into the persisted personal queue.
 */
export interface PartyMusicOutput {
  /**
   * Takes the players from personal playback: it stops what they play and keeps the personal
   * player's own listeners off them until `release`.
   */
  claim(): void
  /** The element the party's songs play in; its codec support decides their delivery. */
  element(): HTMLAudioElement
  /** Loads the source at the position, paused. Resolves once it can play there. */
  load(trackId: string, url: string, position: number, signal: AbortSignal): Promise<void>
  /** Resolves once the element plays; rejects as the element's `play()` does, such as for want of a gesture. */
  play(): Promise<void>
  pause(): void
  /** Resolves once the element stands at the position. */
  seek(position: number, signal: AbortSignal): Promise<void>
  setRate(rate: number): void
  observe(): PartyMediaObservation
  /** The browser's reported audio output latency in seconds; null when it reports none. */
  outputLatency(): number | null
  /** Gives the players back to personal playback, paused and empty. */
  release(): void
}

/**
 * The video player as the party drives it. The video runtime registers it over its one player,
 * whose deliveries and signatures then name the party, and whose seeks go through the player's
 * restore path.
 */
export interface PartyVideoOutput {
  /** Mounts the video for the party and brings it to the position, paused. */
  load(videoId: string, partyId: string, position: number, signal: AbortSignal): Promise<void>
  play(signal: AbortSignal): Promise<void>
  pause(signal: AbortSignal): Promise<void>
  seek(position: number, signal: AbortSignal): Promise<void>
  setRate(rate: number): void
  setVolume(volume: number): void
  observe(): PartyMediaObservation
  /** Stops the party's video and closes it. */
  stop(signal: AbortSignal): Promise<void>
}

let music: PartyMusicOutput | null = null
let video: PartyVideoOutput | null = null

export function registerPartyMusicOutput(output: PartyMusicOutput): () => void {
  music = output
  return () => {
    if (music === output) {
      music = null
    }
  }
}

export function registerPartyVideoOutput(output: PartyVideoOutput): () => void {
  video = output
  return () => {
    if (video === output) {
      video = null
    }
  }
}

export function partyMusicOutput(): PartyMusicOutput | null {
  return music
}

export function partyVideoOutput(): PartyVideoOutput | null {
  return video
}
