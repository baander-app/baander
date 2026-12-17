import { ContextMenuItem } from '@/shared/components/ui/context-menu'
import { useLoveActions, type LoveKind } from '../../hooks/use-love-actions'

interface FavoriteMenuItemProps {
  kind: LoveKind
  publicId: string
}

/**
 * The Favorites entry of a song's, album's or artist's context menu. It renders inside the open
 * menu, so a list reads the love state only for the menu that opens.
 */
export function FavoriteMenuItem({ kind, publicId }: FavoriteMenuItemProps) {
  const love = useLoveActions(kind, publicId)
  return (
    <ContextMenuItem disabled={love.disabled} onSelect={love.toggle}>
      {love.label}
    </ContextMenuItem>
  )
}
