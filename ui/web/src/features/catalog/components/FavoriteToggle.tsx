import { Star } from 'lucide-react'
import { Button } from '@/shared/components/ui/button'
import { useLoveActions, type LoveKind } from '../hooks/use-love-actions'

interface FavoriteButtonProps {
  love: Pick<ReturnType<typeof useLoveActions>, 'loved' | 'disabled' | 'toggle'>
  size?: 'xs' | 'sm'
  className?: string
}

/**
 * A detail page header's Favorites toggle. Its name stays "Favorite" and `aria-pressed` carries the
 * state, which it sets only once the state has loaded.
 */
export function FavoriteButton({ love, size = 'xs', className }: FavoriteButtonProps) {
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

interface FavoriteToggleProps extends Omit<FavoriteButtonProps, 'love'> {
  kind: LoveKind
  publicId: string
}

/** The toggle of an item whose love state is a read of its own. */
export function FavoriteToggle({ kind, publicId, ...button }: FavoriteToggleProps) {
  return <FavoriteButton love={useLoveActions(kind, publicId)} {...button} />
}
