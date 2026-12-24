import {
  type KeyboardEvent,
  type PointerEvent,
  type RefObject,
  useCallback,
  useEffect,
  useMemo,
  useRef,
  useState,
} from 'react'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { useCurrentTime } from '@/features/player/stores/player-time-tracker'
import { lineAt, Lrc, type Lyric, timedLines } from '@/shared/lib/lyrics'

/** How long the lines stay where the listener left them after the last movement. */
export const FOLLOW_PAUSE_MS = 4_000

const SCROLL_KEYS: ReadonlySet<string> = new Set(['ArrowUp', 'ArrowDown', 'PageUp', 'PageDown', 'Home', 'End'])

interface ScrollProps {
  ref: RefObject<HTMLDivElement | null>
  onWheel: () => void
  onTouchMove: () => void
  onPointerDown: (event: PointerEvent<HTMLDivElement>) => void
  onKeyDown: (event: KeyboardEvent<HTMLDivElement>) => void
  onScroll: () => void
}

export interface SyncedLyrics {
  lines: readonly Lyric[]
  activeIndex: number
  /** The listener has moved the lines, which holds the following. */
  paused: boolean
  /** Half the container, so that the first and the last line can be centred. */
  spacerHeight: number
  scrollProps: ScrollProps
  setLine: (index: number, element: HTMLDivElement | null) => void
  seekToLine: (line: Lyric) => void
}

/**
 * Timed lyrics that keep the current line centred. The `scroll` event does not tell who scrolled,
 * and following a line raises it too, so the pause starts from the listener's own input: the wheel,
 * a touch, a key or the scroll bar. Scrolling that follows such an input, for example its momentum,
 * only extends the pause.
 */
export function useSyncedLyrics(syncedLyrics: string): SyncedLyrics {
  const currentTime = useCurrentTime()
  const seekTo = usePlayerStore((s) => s.seekTo)
  const containerRef = useRef<HTMLDivElement>(null)
  const lineRefs = useRef<(HTMLDivElement | null)[]>([])
  const pauseTimer = useRef<number | undefined>(undefined)
  const [paused, setPaused] = useState(false)
  const [spacerHeight, setSpacerHeight] = useState(0)

  const lines = useMemo(() => timedLines(Lrc.parse(syncedLyrics)), [syncedLyrics])
  const activeIndex = lineAt(lines, currentTime)

  const resume = useCallback(() => {
    window.clearTimeout(pauseTimer.current)
    pauseTimer.current = undefined
    setPaused(false)
  }, [])

  const pause = useCallback(() => {
    window.clearTimeout(pauseTimer.current)
    pauseTimer.current = window.setTimeout(resume, FOLLOW_PAUSE_MS)
    setPaused(true)
  }, [resume])

  // A pause belongs to the lyrics it was made in.
  useEffect(() => resume, [resume, syncedLyrics])

  useEffect(() => {
    const container = containerRef.current
    if (!container) return
    const observer = new ResizeObserver(([entry]) => {
      setSpacerHeight(Math.floor(entry.contentRect.height / 2))
    })
    observer.observe(container)
    return () => observer.disconnect()
  }, [])

  useEffect(() => {
    const container = containerRef.current
    const line = lineRefs.current[Math.max(activeIndex, 0)]
    if (paused || !container || !line) return

    container.scrollTo({
      top: line.offsetTop - container.clientHeight / 2 + line.clientHeight / 2,
      behavior: 'smooth',
    })
  }, [activeIndex, paused, spacerHeight, lines.length])

  return {
    lines,
    activeIndex,
    paused,
    spacerHeight,
    scrollProps: {
      ref: containerRef,
      onWheel: pause,
      onTouchMove: pause,
      // The lines and the spacers cover the container, so only its scroll bar is a direct target.
      onPointerDown: (event) => {
        if (event.target === event.currentTarget) pause()
      },
      onKeyDown: (event) => {
        if (SCROLL_KEYS.has(event.key)) pause()
      },
      onScroll: () => {
        if (pauseTimer.current !== undefined) pause()
      },
    },
    setLine: (index, element) => {
      lineRefs.current[index] = element
    },
    seekToLine: (line) => {
      if (line.timestamp < 0) return
      seekTo(line.timestamp)
      resume()
    },
  }
}
