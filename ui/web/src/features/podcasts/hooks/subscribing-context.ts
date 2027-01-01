import { createContext, useContext } from 'react'

/** Opens the dialog for subscribing. `opener` gets the focus back. */
export type StartSubscribing = (opener: HTMLButtonElement) => void

export const SubscribingContext = createContext<StartSubscribing | null>(null)

/** Null where no dialog for subscribing is at hand. */
export function useStartSubscribing(): StartSubscribing | null {
  return useContext(SubscribingContext)
}
