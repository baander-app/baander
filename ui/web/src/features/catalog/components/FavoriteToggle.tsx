import { Star } from 'lucide-react'
import { Button } from '@/shared/components/ui/button'
import { useLoveActions, type LoveKind } from '../hooks/use-love-actions'

interface FavoriteToggleProps {
  kind: LoveKind
  publicId: string
  size?: 'xs' | 'sm'
  className?: string
}

/**
 * A detail page header's Favorites toggle. Its name stays "Favorite" and `aria-pressed` carries the
 * state, which it sets only once the state has loaded.
 */
export function FavoriteToggle({ kind, publicId, size = 'xs', className }: FavoriteToggleProps) {
  const love = useLoveActions(kind, publicId)
  return (
    <Button
      variant="ghost"
      size={size}
      className={className}
      aria-pressed={love.loved}
      disabled={love.disabled}
      onClick={love.toggle}
    >
      <Star size={14} fill={love.loved ? 'currentColor' : 'none'} aria-hidden />
      Favorite
    </Button>
  )
}
