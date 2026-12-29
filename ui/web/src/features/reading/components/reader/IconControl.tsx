import type { ComponentProps, ReactNode } from 'react'
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/shared/components/ui/tooltip'
import { ControlButton } from './control-button'

interface IconControlProps extends ComponentProps<typeof ControlButton> {
  label: string
  children: ReactNode
}

export function IconControl({ label, children, ...props }: IconControlProps) {
  return (
    <TooltipProvider delayDuration={500}>
      <Tooltip>
        <TooltipTrigger asChild>
          <ControlButton variant="ghost" size="icon" aria-label={label} {...props}>
            {children}
          </ControlButton>
        </TooltipTrigger>
        <TooltipContent>{label}</TooltipContent>
      </Tooltip>
    </TooltipProvider>
  )
}
