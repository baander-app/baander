import type { ReactNode } from 'react'
import styled from 'styled-components'
import { useFullWindow } from '../hooks/use-full-window'
import { useRoomOfShell } from '../hooks/use-room-of-shell'

const Room = styled.div`
  height: 100%;

  &[data-full] {
    position: fixed;
    inset: 0;
    z-index: 40;
    height: auto;
    background-color: var(--color-background);
  }
`

interface ReaderRoomProps {
  children: (window: { full: boolean; onSwitchFull: (full: boolean) => void }) => ReactNode
}

/** The room of the reader. It covers the application in full screen, also while something else opens in it. */
export function ReaderRoom({ children }: ReaderRoomProps) {
  const { full, setFullWindow } = useFullWindow()
  useRoomOfShell()

  return <Room data-full={full || undefined}>{children({ full, onSwitchFull: setFullWindow })}</Room>
}
