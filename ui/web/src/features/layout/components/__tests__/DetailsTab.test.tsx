import { cleanup, screen } from '@testing-library/react'
import { afterEach, expect, it } from 'vitest'
import { render } from '../../../../../tests/test-utils'
import { useContextPanelStore } from '../../stores/context-panel-store'
import { DetailsTab } from '../DetailsTab'

afterEach(() => {
  cleanup()
  useContextPanelStore.setState(useContextPanelStore.getInitialState(), true)
})

/** The tests of the design tokens hold this color to 4.5:1 on every surface of every mood, and not one that lets the surface through. */
it('says what to do without a selection in the color of muted text, undimmed', () => {
  render(<DetailsTab />)

  for (const text of ['Nothing selected', 'Select an item to see details']) {
    expect(getComputedStyle(screen.getByText(text)).color).toBe('var(--color-muted-foreground)')
  }
})
