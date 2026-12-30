import { createContext, useContext } from 'react'
import type { OpenPodcastCorrection } from '../lib/podcast-corrections'

/** Opens the dialog of a correction. `control` gets the focus back. */
export type StartPodcastCorrection = (correction: OpenPodcastCorrection, control: HTMLElement | null) => void

export const PodcastCorrectionContext = createContext<StartPodcastCorrection | null>(null)

/** Null where no dialog for corrections is at hand. */
export function useStartPodcastCorrection(): StartPodcastCorrection | null {
  return useContext(PodcastCorrectionContext)
}
