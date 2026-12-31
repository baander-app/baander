import { ChevronLeft, ChevronRight } from 'lucide-react'
import { TurnButton } from './reader-frame'

interface TurnButtonsProps {
  /** Whether the next pages come in from the left. */
  rightToLeft: boolean
  hasPrevious: boolean
  hasNext: boolean
  onTurn: (step: 1 | -1) => void
}

/** Both keep their place and their chevron, and change what they do where the pages go from right to left. */
export function TurnButtons({ rightToLeft, hasPrevious, hasNext, onTurn }: TurnButtonsProps) {
  const buttons = [
    { step: -1, label: 'Previous page', isThere: hasPrevious },
    { step: 1, label: 'Next page', isThere: hasNext },
  ] as const

  return buttons.map(({ step, label, isThere }) => {
    const isAtLeft = step !== (rightToLeft ? -1 : 1)

    return (
      <TurnButton
        key={label}
        variant="ghost"
        size="icon-lg"
        aria-label={label}
        style={{ [isAtLeft ? 'left' : 'right']: 'var(--turn-inset)' }}
        disabled={!isThere}
        onClick={() => onTurn(step)}
      >
        {isAtLeft ? <ChevronLeft /> : <ChevronRight />}
      </TurnButton>
    )
  })
}
