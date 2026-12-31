import type { ReactNode } from 'react'
import { Offer } from './way-on-styles'

/** Leads back to where a jump began. */
export function BackOffer({ children, onGoBack }: { children: ReactNode; onGoBack: () => void }) {
  return <Offer variant="ghost" onClick={onGoBack}>{children}</Offer>
}
