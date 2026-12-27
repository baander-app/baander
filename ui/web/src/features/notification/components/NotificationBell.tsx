import { useState } from 'react'
import styled from 'styled-components'
import { Bell } from 'lucide-react'
import { Button } from '@/shared/components/ui/button'
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/shared/components/ui/tooltip'
import { textRole } from '@/shared/theme'

/** The bell keeps its distance to the right edge, so a count that arrives beside it does not move it. */
const BellButton = styled(Button).attrs({ variant: 'ghost' })`
  min-width: 2rem;
  justify-content: flex-end;
  gap: 0.25rem;
  padding: 0 0.5rem 0 0.25rem;
  color: var(--color-muted-foreground);
`

const BellIcon = styled.span`
  position: relative;
  display: inline-flex;
`

const UnreadCount = styled.span`
  display: inline-flex;
  min-width: 1rem;
  align-items: center;
  justify-content: center;
  border-radius: 9999px;
  background-color: var(--color-destructive);
  padding: 0 0.25rem;
  ${textRole('caption', { dense: true })}
  font-weight: 500;
  color: var(--color-destructive-foreground);
`

const UnreadDot = styled.span`
  position: absolute;
  top: -0.125rem;
  right: -0.125rem;
  width: 0.5rem;
  height: 0.5rem;
  border-radius: 50%;
  background-color: var(--color-destructive);
`

function bellName(unread: number): string {
  if (unread === 0) return 'Notifications'
  return unread === 1 ? '1 unread notification' : `${unread} unread notifications`
}

interface NotificationBellProps extends React.ComponentProps<typeof Button> {
  unread: number
  /** Whether there is room for the icon alone: a dot then stands for the count. */
  iconOnly?: boolean
  tooltipSide?: React.ComponentProps<typeof TooltipContent>['side']
}

export function NotificationBell({ unread, iconOnly = false, tooltipSide = 'top', ...props }: NotificationBellProps) {
  const [named, setNamed] = useState(false)
  const name = bellName(unread)
  // The open pane lies where the tooltip would.
  const paneOpen = Boolean(props['aria-expanded'])

  return (
    <TooltipProvider delayDuration={300}>
      <Tooltip open={named && !paneOpen} onOpenChange={(next) => setNamed(next && !paneOpen)}>
        <TooltipTrigger asChild>
          <BellButton type="button" {...props} aria-label={name}>
            {unread > 0 && !iconOnly && <UnreadCount>{unread > 99 ? '99+' : unread}</UnreadCount>}
            <BellIcon>
              <Bell size={16} />
              {unread > 0 && iconOnly && <UnreadDot data-testid="unread-dot" />}
            </BellIcon>
          </BellButton>
        </TooltipTrigger>
        <TooltipContent side={tooltipSide}>{name}</TooltipContent>
      </Tooltip>
    </TooltipProvider>
  )
}
