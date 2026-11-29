import { useEffect, type ReactNode } from 'react'
import { act, render, screen } from '@testing-library/react'
import { useTheme } from 'styled-components'
import { afterEach, describe, expect, it } from 'vitest'
import { useThemeMood } from '@/features/settings/hooks/use-theme-mood'
import { useAccentColor } from '@/features/settings/hooks/use-accent-color'
import { ThemeProvider } from '../ThemeProvider'

function SavedAppearance({ children }: { children: ReactNode }) {
  const { applyOnMount: applyMood } = useThemeMood()
  const { applyOnMount: applyAccent } = useAccentColor()
  useEffect(() => {
    applyMood()
    applyAccent()
  }, [applyMood, applyAccent])
  return children
}

function ThemeProbe() {
  const theme = useTheme()
  return <output aria-label="Resolved appearance">{theme._meta.mood}:{theme._meta.accent}</output>
}

afterEach(() => {
  localStorage.removeItem('baander-theme-mood')
  localStorage.removeItem('baander-accent-color')
  document.documentElement.removeAttribute('data-theme')
  document.documentElement.removeAttribute('data-accent')
})

describe('ThemeProvider', () => {
  it('resolves saved appearance applied by a child during the first mount', () => {
    document.documentElement.setAttribute('data-theme', 'dark')
    document.documentElement.setAttribute('data-accent', 'violet')
    localStorage.setItem('baander-theme-mood', 'warm')
    localStorage.setItem('baander-accent-color', 'blue')

    render(
      <ThemeProvider>
        <SavedAppearance>
          <ThemeProbe />
        </SavedAppearance>
      </ThemeProvider>,
    )

    expect(document.documentElement).toHaveAttribute('data-theme', 'warm')
    expect(document.documentElement).toHaveAttribute('data-accent', 'blue')
    expect(screen.getByLabelText('Resolved appearance')).toHaveTextContent('warm:blue')
  })

  it('updates the resolved appearance after later document changes', async () => {
    render(<ThemeProvider><ThemeProbe /></ThemeProvider>)

    await act(async () => {
      document.documentElement.setAttribute('data-theme', 'cool')
      document.documentElement.setAttribute('data-accent', 'amber')
    })

    expect(screen.getByLabelText('Resolved appearance')).toHaveTextContent('cool:amber')
  })
})
