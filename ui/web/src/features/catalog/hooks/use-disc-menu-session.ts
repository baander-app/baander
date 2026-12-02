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
  /** Calls the root menu from the playing title at the viewer's position; answers whether it went out. */
  returnToMenu: (seconds: number) => boolean
  /** Reports that playback of the started title reached its end. */
  titleEnded: () => void
  /** Opens the Blu-ray pop-up menu over the playing title at the viewer's position, or closes it. */
  togglePopup: (seconds: number) => boolean
  close: () => void
}

export interface DiscMenuHandlers {
  /** A title the disc started, once for each new start. */
  onTitle: (title: DiscMenuTitle) => void
  /** The disc shows a menu again after a title. */
  onMenu: () => void
}

/**
 * Opens a private menu session for a disc source while a source is given and releases it when the
 * source or its opening changes, or the component unmounts. The session outlives the menu
 * overlay: it stays open, and keeps being read, while a title it started plays and for as long as
 * the page keeps it after that title's player closes. A new opening of the same source, a remount
 * and StrictMode's replay each start a new session; the replaced one is released as soon as its
 * create answers.
 */
export function useDiscMenuSession(
  videoPublicId: string | null,
  handlers: DiscMenuHandlers,
  opening = 0
): { view: DiscMenuView; controls: DiscMenuControls } {
  const [view, setView] = useState(INITIAL_DISC_MENU_VIEW)
  const controller = useRef<DiscMenuController | null>(null)
  const handOff = useEffectEvent((title: DiscMenuTitle) => handlers.onTitle(title))
  const showMenu = useEffectEvent(() => handlers.onMenu())

  useEffect(() => {
    if (videoPublicId === null) {
      return
    }

    const current = new DiscMenuController(videoPublicId, {
      publish: setView,
      onTitle: title => handOff(title),
      onMenu: () => showMenu()
    })
    controller.current = current
    current.start()

    return () => {
      current.close()
      setView(INITIAL_DISC_MENU_VIEW)

      if (controller.current === current) {
        controller.current = null
      }
    }
  }, [videoPublicId, opening])

  const controls = useMemo<DiscMenuControls>(() => ({
    key: key => controller.current?.key(key),
    pointTo: (x, y) => controller.current?.pointTo(x, y),
    activate: (x, y) => controller.current?.activate(x, y),
    skipToMenu: () => controller.current?.skipToMenu(),
    ended: sequence => controller.current?.ended(sequence),
    failPlayback: () => controller.current?.failPlayback(),
    returnToMenu: seconds => controller.current?.returnToMenu(seconds) ?? false,
    titleEnded: () => controller.current?.titleEnded(),
    togglePopup: seconds => controller.current?.togglePopup(seconds) ?? false,
    close: () => controller.current?.close()
  }), [])

  return { view, controls }
}
