import React, { useEffect } from 'react'
import { createRoot } from 'react-dom/client'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { useAudioPlayback } from '@/features/player/hooks/use-audio-playback'
import { audioService } from '@/features/player/services/audio-service'
import type { ListeningPlace, ListeningPositions } from '@/features/player/services/listening-positions'
import { playSpokenItem, provideListeningPositions, spokenControls } from '@/features/player/services/spoken-controls'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { useSpokenStore } from '@/features/player/stores/spoken-store'
import { getPlaybackAdapter } from '@/features/session/services/playback-execution'
import { startPlaybackSession } from './playback-session'

export interface HeardSound {
  sampleRate: number
  /** Samples of one channel behind the two elements, before the volume. */
  samples: number[]
}

export interface BookState {
  observedState: string
  position: number
  rate: number | undefined
  status: string
  elements: { file: string | null; paused: boolean; rate: number; keepsPitch: boolean }[]
}

const elements: HTMLAudioElement[] = []
const OriginalAudio = window.Audio
window.Audio = function (...args: ConstructorParameters<typeof Audio>) {
  const element = new OriginalAudio(...args)
  elements.push(element)
  return element
} as unknown as typeof Audio

/** The places that the server was told. */
const reports: ListeningPlace[] = []
const positions: ListeningPositions = {
  state: async () => ({ position: null, finishedAt: null, speed: null, updatedAt: null }),
  defaultSpeed: async () => 1,
  report: async (_, { file, offsetMs }) => { reports.push({ file, offsetMs }) },
  reportPath: () => '/position',
  saveSpeed: async () => undefined,
}

export function Fixture() {
  useAudioPlayback()
  useEffect(() => { document.documentElement.dataset.ready = 'true' }, [])
  return null
}

usePlayerStore.setState({ queue: [], currentTrack: null, currentIndex: -1, crossfadeEnabled: true, crossfadeDuration: 2, volume: 60, muted: false })
provideListeningPositions(positions)
startPlaybackSession()
createRoot(document.getElementById('root')!).render(
  <QueryClientProvider client={new QueryClient()}><Fixture /></QueryClientProvider>,
)

let blocks: Float32Array[] = []
let recorder: ScriptProcessorNode | null = null

const fixture = {
  /** Opens the book as the session's snapshot would show it, which this page has not, and plays it. */
  play: async (itemId: string, time?: number) => {
    const response = await fetch(`/api/spoken-items/${itemId}`)
    useSpokenStore.getState().show((await response.json()).data)
    await playSpokenItem(itemId, time)
  },
  controls: spokenControls,
  reports,
  state: (): BookState => {
    const { observedState, position, rate } = getPlaybackAdapter('spoken')!.observe()
    return {
      observedState,
      position,
      rate,
      status: useSpokenStore.getState().status,
      elements: elements.map(element => ({
        file: element.src ? new URL(element.src).searchParams.get('id') : null,
        paused: element.paused,
        rate: element.playbackRate,
        keepsPitch: element.preservesPitch,
      })),
    }
  },
  /** Records what the two elements give to the audio graph. A script processor also runs where the page has no worklets. */
  record: () => {
    const processor = audioService.getProcessor() as unknown as { audioContext: AudioContext; analyzerNode: AudioNode }
    const { audioContext, analyzerNode } = processor
    blocks = []
    recorder = audioContext.createScriptProcessor(4096, 1, 1)
    recorder.onaudioprocess = event => blocks.push(event.inputBuffer.getChannelData(0).slice())
    analyzerNode.connect(recorder)
    recorder.connect(audioContext.destination)
  },
  heard: (): HeardSound => {
    const sampleRate = recorder!.context.sampleRate
    recorder!.disconnect()
    return { sampleRate, samples: blocks.flatMap(block => Array.from(block, sample => Math.round(sample * 1e4) / 1e4)) }
  },
}
Object.assign(window, { book: fixture })
export type BookFixture = typeof fixture
