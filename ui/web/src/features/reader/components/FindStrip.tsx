import { ChevronDown, ChevronUp, X } from 'lucide-react'
import styled from 'styled-components'
import { textRole } from '@/shared/theme'
import type { FindSteps } from '../hooks/use-find-steps'
import { Announcement } from './Announcement'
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

interface FindStripProps extends Pick<FindSteps, 'chosen' | 'step'> {
  /** Where the search stands, such as "3 of 48". */
  text: string
  onEnd: () => void
}

/** Leads through the finds of a search without its list. */
export function FindStrip({ text, chosen, step, onEnd }: FindStripProps) {
  return (
    <Strip role="group" aria-label="Finds">
      <IconControl label="Previous find" shortcut="Shift+F3" onClick={() => step(-1)}>
        <ChevronUp />
      </IconControl>
      <Count>{text}</Count>
      {/* The list has told the number of all finds. */}
      <Announcement text={chosen === null ? '' : text} />
      <IconControl label="Next find" shortcut="F3" onClick={() => step(1)}>
        <ChevronDown />
      </IconControl>
      <IconControl label="End the search" onClick={onEnd}><X /></IconControl>
    </Strip>
  )
}
