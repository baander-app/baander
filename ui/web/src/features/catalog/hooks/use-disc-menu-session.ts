import { useEffect, useEffectEvent, useMemo, useRef, useState } from 'react'
import type { DiscMenuKey, DiscMenuTitle } from '../api/disc-menu-api'
import {
  DiscMenuController,
  INITIAL_DISC_MENU_VIEW,
  type DiscMenuView
} from '../services/disc-menu-session'

export interface DiscMenuControls {
  key: (key: DiscMenuKey) => void
  pointTo: (x: number, y: number) => void
  activate: (x: number, y: number) => void
  skipToMenu: () => void
  ended: (sequence: number) => void
  failPlayback: () => void
  close: () => void
}

/**
 * Opens a private menu session for a disc source while mounted and releases it on unmount. A
 * remount, including StrictMode's replay, starts a new session; the replaced one is released as
 * soon as its create answers.
 */
export function useDiscMenuSession(
  videoPublicId: string,
  onTitle: (title: DiscMenuTitle) => void
): { view: DiscMenuView; controls: DiscMenuControls } {
  const [view, setView] = useState(INITIAL_DISC_MENU_VIEW)
  const controller = useRef<DiscMenuController | null>(null)
  const handOff = useEffectEvent(onTitle)

  useEffect(() => {
    const current = new DiscMenuController(videoPublicId, {
      publish: setView,
      onTitle: title => handOff(title)
    })
    controller.current = current
    current.start()

    return () => {
      current.close()

      if (controller.current === current) {
        controller.current = null
      }
    }
  }, [videoPublicId])

  const controls = useMemo<DiscMenuControls>(() => ({
    key: key => controller.current?.key(key),
    pointTo: (x, y) => controller.current?.pointTo(x, y),
    activate: (x, y) => controller.current?.activate(x, y),
    skipToMenu: () => controller.current?.skipToMenu(),
    ended: sequence => controller.current?.ended(sequence),
    failPlayback: () => controller.current?.failPlayback(),
    close: () => controller.current?.close()
  }), [])

  return { view, controls }
}
