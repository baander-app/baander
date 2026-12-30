import type { ComponentProps, ReactNode } from 'react'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import {
  Tooltip,
  TooltipContent,
  TooltipProvider,
  TooltipTrigger,
} from '@/shared/components/ui/tooltip'

const StateButton = styled(Button)`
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

interface PlayerBarButtonProps extends ComponentProps<'button'> {
  label: string
  /** What the tooltip says; the label unless it tells more. */
  hint?: string
  /** Whether what the button stands for is on. */
  on?: boolean
  /** Puts the button into what opens with it, such as the trigger of a popover. */
  wrap?: (button: ReactNode) => ReactNode
}

/** An icon button of the player bar, with its name in a tooltip. */
export function PlayerBarButton({
  label,
  hint = label,
  on = false,
  wrap = button => button,
  children,
  ...props
}: PlayerBarButtonProps) {
  return (
    <TooltipProvider delayDuration={500}>
      <Tooltip>
        <TooltipTrigger asChild>
          {wrap(
            <StateButton variant="ghost" size="icon" data-on={on} aria-label={label} {...props}>
              {children}
            </StateButton>
          )}
        </TooltipTrigger>
        <TooltipContent>{hint}</TooltipContent>
      </Tooltip>
    </TooltipProvider>
  )
}
