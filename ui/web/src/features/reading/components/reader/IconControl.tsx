import type { ComponentProps, ReactNode } from 'react'
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/shared/components/ui/tooltip'
import { ControlButton } from './control-button'

interface IconControlProps extends ComponentProps<typeof ControlButton> {
  label: string
  /** Whether what the button stands for is on. */
  on?: boolean
  /** Puts the button into what opens with it, such as the trigger of a menu. */
  wrap?: (button: ReactNode) => ReactNode
  children: ReactNode
}

export function IconControl({ label, on = false, wrap = button => button, children, ...props }: IconControlProps) {
  return (
    <TooltipProvider delayDuration={500}>
      <Tooltip>
        <TooltipTrigger asChild>
          {wrap(
            <ControlButton variant="ghost" size="icon" aria-label={label} data-on={on} {...props}>
              {children}
            </ControlButton>,
          )}
        </TooltipTrigger>
        <TooltipContent>{label}</TooltipContent>
      </Tooltip>
    </TooltipProvider>
  )
}
