import { css } from 'styled-components'
import { focusVisibleRing, textRole } from '@/shared/theme'

/** A link of the sidebar, whose word stands below the start of its heading. The current page's is filled. */
export const sidebarLinkStyles = css`
  display: flex;
  align-items: center;
  border-radius: var(--radius-md);
  padding: 0.375rem 0.5rem;
  ${textRole('body')}
  color: var(--color-muted-foreground);
  text-decoration: none;
  transition: background-color 60ms ease-out, color 60ms ease-out;
  ${focusVisibleRing}

  &:hover {
    background-color: color-mix(in srgb, var(--color-highlight) 50%, transparent);
    color: var(--color-highlight-foreground);
  }

  &[aria-current='page'] {
    background-color: var(--color-highlight);
    color: var(--color-highlight-foreground);
  }
`
