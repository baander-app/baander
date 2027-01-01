import { css } from 'styled-components'
import { textRole } from '@/shared/theme'

/** One line above the player bar, for news of the playback that has no place in the bar. */
export const consoleLine = css`
  display: flex;
  align-items: center;
  justify-content: center;
  gap: var(--space-xs) var(--space-md);
  padding: var(--space-xs) var(--space-lg);
  border-top: 1px solid var(--color-border);
  background-color: var(--color-card);
  color: var(--color-foreground);
  ${textRole('body-sm')}
`
