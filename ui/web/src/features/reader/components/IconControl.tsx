import { useContext, type ComponentProps, type ReactNode } from 'react'
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/shared/components/ui/tooltip'
import { BarHasWords } from '../lib/bar-has-words'
import { ControlButton } from './control-button'

interface IconControlProps extends ComponentProps<typeof ControlButton> {
  /** The whole name, which the tooltip shows with the key. */
  label: string
  /** A part of the name that stands in the place of the icon where the bar has room. */
  word?: string
  /** The key that does the same, as it is written on a keyboard. */
  shortcut?: string
  /** Whether what the button stands for is on. */
  on?: boolean
  /** Puts the button into what opens with it, such as the trigger of a menu. */
  wrap?: (button: ReactNode) => ReactNode
  children: ReactNode
}

export function IconControl({
  label,
  word,
  shortcut,
  on = false,
  wrap = button => button,
  children,
  ...props
}: IconControlProps) {
  const shownWord = useContext(BarHasWords) ? word : undefined
  const button = wrap(
    <ControlButton
      variant="ghost"
      size={shownWord ? 'sm' : 'icon'}
      aria-label={label}
      aria-keyshortcuts={shortcut?.replace('Esc', 'Escape').replace('Ctrl', 'Control')}
      data-on={on}
      {...props}
    >
      {shownWord ?? children}
    </ControlButton>,
  )
  // It would only repeat the word.
  if (shownWord === label && !shortcut) return button

  return (
    <TooltipProvider delayDuration={500}>
      <Tooltip>
        <TooltipTrigger asChild>{button}</TooltipTrigger>
        <TooltipContent>{shortcut ? `${label} (${shortcut})` : label}</TooltipContent>
      </Tooltip>
    </TooltipProvider>
  )
}
