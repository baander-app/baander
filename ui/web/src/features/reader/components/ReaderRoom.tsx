import { useState, type ReactNode } from 'react'
import styled from 'styled-components'
import { useMediaQuery } from '@/shared/hooks/use-media-query'
import { useFullWindow } from '../hooks/use-full-window'
import { useRoomOfShell } from '../hooks/use-room-of-shell'
import { NoteDrafts } from '../lib/note-drafts'
import { COVERS_APP } from '../lib/thresholds'

const Room = styled.div`
  height: 100%;

  &[data-covers] {
    position: fixed;
    inset: 0;
    z-index: 40;
    height: auto;
    background-color: var(--color-background);
  }
`

export interface RoomOfReader {
  full: boolean
  /** Null where full screen would change nothing. */
  onSwitchFull: ((full: boolean) => void) | null
}

/**
 * The room of the reader. It covers the application in full screen, also while something else opens in it, and in
 * a window that has no room for both.
 */
export function ReaderRoom({ children }: { children: (room: RoomOfReader) => ReactNode }) {
  const isSmallWindow = useMediaQuery(COVERS_APP)
  const { full, hasFullScreen, setFullWindow } = useFullWindow()
  const covers = full || isSmallWindow
  const [drafts] = useState(() => new Map<string, string>())
  useRoomOfShell(covers)

  return (
    <Room data-covers={covers || undefined}>
      <NoteDrafts value={drafts}>
        {children({ full, onSwitchFull: isSmallWindow && !hasFullScreen ? null : setFullWindow })}
      </NoteDrafts>
    </Room>
  )
}
