import { ChevronLeft, ChevronRight } from 'lucide-react'
import type { Side } from '../lib/pointer-way'
import { TurnButton } from './reader-frame'

interface TurnButtonsProps {
  /** Whether the next pages come in from the left. */
  rightToLeft: boolean
  hasPrevious: boolean
  hasNext: boolean
  /** The side that the mouse is near. */
  near: Side | null
  onTurn: (step: 1 | -1) => void
}

/** Both keep their place and their chevron, and change what they do where the pages go from right to left. */
export function TurnButtons({ rightToLeft, hasPrevious, hasNext, near, onTurn }: TurnButtonsProps) {
  const buttons = [
    { step: -1, label: 'Previous page', isThere: hasPrevious },
    { step: 1, label: 'Next page', isThere: hasNext },
  ] as const

  return buttons.map(({ step, label, isThere }) => {
    const side = step === (rightToLeft ? -1 : 1) ? 'right' : 'left'

    return (
      <TurnButton
        key={label}
        variant="ghost"
        size="icon-lg"
        aria-label={label}
        data-near={near === side || undefined}
        style={{ [side]: 'var(--turn-inset)' }}
        disabled={!isThere}
        onClick={() => onTurn(step)}
      >
        {side === 'left' ? <ChevronLeft /> : <ChevronRight />}
      </TurnButton>
    )
  })
}
