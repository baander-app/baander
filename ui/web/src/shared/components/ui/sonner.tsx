import { Toaster as Sonner } from 'sonner'
import styled from 'styled-components'
import { textRole } from '@/shared/theme'

/** Sonner sets its own font and a text colour for a white toast with three attribute selectors, which these outrank. */
const ThemedToaster = styled(Sonner)`
  &&& {
    font-family: var(--font-ui);
    /* A page with controls at its lower edge lifts the notices above them. */
    margin-bottom: var(--notice-lift, 0px);
  }

  &&& [data-title] {
    ${textRole('body-sm')}
    font-weight: 500;
  }

  &&& [data-description] {
    ${textRole('caption')}
    color: var(--color-muted-foreground);
  }
`

/** The sentence says what happened. A toast that waits keeps its spinner. */
const NO_ICONS = {
  success: null,
  info: null,
  warning: null,
  error: null,
}

export function Toaster() {
  return (
    <ThemedToaster
      position="bottom-right"
      icons={NO_ICONS}
      toastOptions={{
        style: {
          background: 'var(--color-card)',
          color: 'var(--color-card-foreground)',
          border: '1px solid var(--color-border)',
          borderRadius: 'var(--radius-xl)',
          boxShadow: '0 4px 24px rgba(0,0,0,0.4)',
        },
      }}
      style={{
        '--normal-bg': 'var(--color-card)',
        '--normal-text': 'var(--color-card-foreground)',
        '--normal-border': 'var(--color-border)',
      } as React.CSSProperties}
    />
  )
}
