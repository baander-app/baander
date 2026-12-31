import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { useLoveActions, type LoveKind } from '../hooks/use-love-actions'

const ToggleButton = styled(Button)`
  &[aria-pressed='true'],
  &[aria-pressed='true']:hover {
    background-color: var(--color-selected);
    color: var(--color-foreground);
  }
`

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
    <ToggleButton
      variant="ghost"
      size={size}
      className={className}
      aria-pressed={love.loved}
      disabled={love.disabled}
      onClick={love.toggle}
    >
      Favorite
    </ToggleButton>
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
