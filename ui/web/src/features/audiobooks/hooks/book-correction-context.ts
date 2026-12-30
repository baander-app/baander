import { createContext, useContext } from 'react'
import type { OpenBookCorrection } from '../lib/book-corrections'

/** Opens the dialog of a correction. `control` gets the focus back. */
export type StartBookCorrection = (correction: OpenBookCorrection, control: HTMLElement | null) => void

export const BookCorrectionContext = createContext<StartBookCorrection | null>(null)

/** Null where no dialog for corrections is at hand. */
export function useStartBookCorrection(): StartBookCorrection | null {
  return useContext(BookCorrectionContext)
}
