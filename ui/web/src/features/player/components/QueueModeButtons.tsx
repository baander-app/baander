import type { LucideIcon } from 'lucide-react'
import { Repeat, Repeat1, Shuffle } from 'lucide-react'
import styled from 'styled-components'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { Button } from '@/shared/components/ui/button'
import {
  Tooltip,
  TooltipContent,
  TooltipProvider,
  TooltipTrigger,
} from '@/shared/components/ui/tooltip'
import { useTranslation } from '@/shared/i18n'

const ModeToggle = styled(Button)`
  position: relative;

  &[data-on='true'],
  &[data-on='true']:hover {
    background-color: var(--color-selected);
    color: var(--color-state-accent-text);
  }

  /* The white accent has no hue, so the fill and the icon alone would not show the state. */
  &[data-on='true']::after {
    content: '';
    position: absolute;
    bottom: 0.1875rem;
    left: calc(50% - 1.5px);
    width: 3px;
    height: 3px;
    border-radius: 9999px;
    background-color: currentColor;
  }
`

interface ModeButtonProps {
  icon: LucideIcon
  on: boolean
  hint: string
  label: string
  /** Left out where the label itself names the state. */
  pressed?: boolean
  onClick: () => void
}

function ModeButton({ icon: Icon, on, hint, label, pressed, onClick }: ModeButtonProps) {
  return (
    <TooltipProvider delayDuration={500}>
      <Tooltip>
        <TooltipTrigger asChild>
          <ModeToggle
            variant="ghost"
            size="icon"
            data-on={on}
            aria-label={label}
            aria-pressed={pressed}
            onClick={onClick}
          >
            <Icon size={16} />
          </ModeToggle>
        </TooltipTrigger>
        <TooltipContent>{hint}</TooltipContent>
      </Tooltip>
    </TooltipProvider>
  )
}

export function ShuffleButton() {
  const { t } = useTranslation()
  const shuffle = usePlayerStore(state => state.shuffle)
  const toggleShuffle = usePlayerStore(state => state.toggleShuffle)

  return (
    <ModeButton
      icon={Shuffle}
      on={shuffle}
      hint={t(shuffle ? 'player.shuffleOn' : 'player.shuffleOff')}
      label={t('player.shuffle')}
      pressed={shuffle}
      onClick={toggleShuffle}
    />
  )
}

const REPEAT_LABELS = {
  off: 'player.repeatOff',
  all: 'player.repeatAll',
  one: 'player.repeatOne',
} as const

/** Steps from off to the whole queue to this song, so its label names the state. */
export function RepeatButton() {
  const { t } = useTranslation()
  const repeat = usePlayerStore(state => state.repeat)
  const toggleRepeat = usePlayerStore(state => state.toggleRepeat)
  const label = t(REPEAT_LABELS[repeat])

  return (
    <ModeButton
      icon={repeat === 'one' ? Repeat1 : Repeat}
      on={repeat !== 'off'}
      hint={label}
      label={label}
      onClick={toggleRepeat}
    />
  )
}
