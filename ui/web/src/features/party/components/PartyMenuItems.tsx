import type { PartyMediaReference } from '@/shared/api-client/gen/endpoints'
import { ContextMenuItem, ContextMenuSeparator } from '@/shared/components/ui/context-menu'
import { usePartyItemActions } from '../hooks/use-party-item-actions'

interface PartyMenuItemsProps {
  item: PartyMediaReference
  /** The item cannot play, so its party entries show disabled. */
  unavailable?: boolean
}

/**
 * The party entries of a song's or album's context menu, after a separator; nothing when none
 * apply. They render inside the open menu, so a list reads the hosting permission only for the
 * menu that opens.
 */
export function PartyMenuItems({ item, unavailable = false }: PartyMenuItemsProps) {
  const actions = usePartyItemActions()(item, unavailable)
  if (actions.length === 0) {
    return null
  }
  return (
    <>
      <ContextMenuSeparator />
      {actions.map(action => (
        <ContextMenuItem key={action.label} disabled={action.disabled} onSelect={action.run}>
          {action.label}
        </ContextMenuItem>
      ))}
    </>
  )
}
