import type { ReactNode } from 'react'
import { pageHeading, useCorrections } from '@/shared/hooks/use-corrections'
import { PodcastCorrectionContext } from '../../hooks/podcast-correction-context'
import type { OpenPodcastCorrection } from '../../lib/podcast-corrections'
import { PodcastCorrectionDialog } from './PodcastCorrectionDialog'

/** Shows the dialogs of the corrections that menus and details of shows and episodes open. */
export function PodcastCorrectionProvider({ children }: { children: ReactNode }) {
  const corrections = useCorrections<OpenPodcastCorrection>(pageHeading)

  return (
    <PodcastCorrectionContext value={corrections.start}>
      {children}
      <PodcastCorrectionDialog corrections={corrections} />
    </PodcastCorrectionContext>
  )
}
