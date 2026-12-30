import type { ReactElement, ReactNode } from 'react'
import { Ellipsis } from 'lucide-react'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import {
  ContextMenu,
  ContextMenuContent,
  ContextMenuItem,
  ContextMenuTrigger,
} from '@/shared/components/ui/context-menu'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from '@/shared/components/ui/dropdown-menu'

const Target = styled.div`
  display: flex;
  align-items: center;
  gap: var(--space-sm);
  min-width: 0;
`

/** As wide as its entries: the button that opens it is narrower than any of them. */
const Entries = styled(DropdownMenuContent)`
  width: max-content;
`

interface VideoAction {
  label: string
  run: () => void
  disabled?: boolean
}

interface ActionOptions {
  actions: VideoAction[]
  onOpenChange?: (open: boolean) => void
}

export function VideoContextActions({ actions, children, onOpenChange }: ActionOptions & { children: ReactElement }) {
  return (
    <ContextMenu onOpenChange={onOpenChange}>
      <ContextMenuTrigger asChild>{children}</ContextMenuTrigger>
      <ContextMenuContent>
        {actions.map(action => (
          <ContextMenuItem key={action.label} disabled={action.disabled} onSelect={action.run}>
            {action.label}
          </ContextMenuItem>
        ))}
      </ContextMenuContent>
    </ContextMenu>
  )
}

export function VideoMoreActions({ label, actions, onOpenChange }: ActionOptions & { label: string }) {
  return (
    <DropdownMenu onOpenChange={onOpenChange}>
      <DropdownMenuTrigger asChild>
        <Button type="button" aria-label={label} variant="ghost" size="icon">
          <Ellipsis size={18} aria-hidden="true" />
        </Button>
      </DropdownMenuTrigger>
      <Entries align="end">
        {actions.map(action => (
          <DropdownMenuItem key={action.label} disabled={action.disabled} onSelect={action.run}>
            {action.label}
          </DropdownMenuItem>
        ))}
      </Entries>
    </DropdownMenu>
  )
}

interface VideoActionMenuProps extends ActionOptions {
  label: string
  children: ReactNode
  className?: string
}

export function VideoActionMenu({ label, actions, children, className, onOpenChange }: VideoActionMenuProps) {
  return (
    <VideoContextActions actions={actions} onOpenChange={onOpenChange}>
      <Target className={className}>
        {children}
        <VideoMoreActions label={label} actions={actions} onOpenChange={onOpenChange} />
      </Target>
    </VideoContextActions>
  )
}
