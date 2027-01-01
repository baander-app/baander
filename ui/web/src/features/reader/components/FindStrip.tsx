import { ChevronDown, ChevronUp, X } from 'lucide-react'
import styled from 'styled-components'
import { textRole } from '@/shared/theme'
import type { FindSteps } from '../hooks/use-find-steps'
import { IconControl } from './IconControl'

const Strip = styled.div`
  display: flex;
  min-width: 0;
  align-items: center;
  justify-content: flex-end;
`

const Count = styled.span`
  ${textRole('body-sm')}
  min-width: 4.5rem;
  font-variant-numeric: tabular-nums;
  text-align: center;
  white-space: nowrap;
`

interface FindStripProps extends Pick<FindSteps, 'hasPrevious' | 'hasNext' | 'step'> {
  /** Where the search stands, such as "3 of 48". */
  text: string
  /** Takes the finds from the pages. */
  onEnd: () => void
}

/** Leads through the finds of a search without its list. */
export function FindStrip({ text, hasPrevious, hasNext, step, onEnd }: FindStripProps) {
  return (
    <Strip role="group" aria-label="Finds">
      <IconControl label="Previous find" shortcut="Shift+F3" disabled={!hasPrevious} onClick={() => step(-1)}>
        <ChevronUp />
      </IconControl>
      <Count role="status">{text}</Count>
      <IconControl label="Next find" shortcut="F3" disabled={!hasNext} onClick={() => step(1)}>
        <ChevronDown />
      </IconControl>
      <IconControl label="End the search" onClick={onEnd}><X /></IconControl>
    </Strip>
  )
}
