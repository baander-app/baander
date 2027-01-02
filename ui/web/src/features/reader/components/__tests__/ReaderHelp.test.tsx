import { screen } from '@testing-library/react'
import { afterEach, expect, it, vi } from 'vitest'
import { render } from '../../../../../tests/test-utils'
import type { Read } from '../../lib/gestures'
import { useOpenReader, useOpenReaderStore } from '../../stores/open-reader-store'
import { ReaderHelp } from '../ReaderHelp'

const CORNER = 'Tap the upper corner of a page'

function Reading({ reads, isPair }: { reads: Read; isPair: boolean }) {
  useOpenReader(reads, isPair)

  return <ReaderHelp open onOpenChange={() => undefined} />
}

afterEach(() => {
  vi.unstubAllGlobals()
  useOpenReaderStore.setState(useOpenReaderStore.getInitialState())
})

it.each(['magazine', 'comic', 'book', 'pictureBook'] as const)('names the corners of a %s for a finger only where two pages stand side by side', async (reads) => {
  vi.stubGlobal('matchMedia', (query: string) => ({
    matches: query === '(pointer: coarse)',
    addEventListener: vi.fn(),
    removeEventListener: vi.fn(),
  }))
  const { rerender } = render(<Reading reads={reads} isPair />)
  expect(await screen.findByRole('dialog', { name: 'Reading by touch' })).toBeVisible()
  const gestures = screen.getAllByRole('term').map(({ textContent }) => textContent)
  expect(gestures.at(-1)).toBe(CORNER)
  expect(screen.getByText('Bookmark it')).toBeVisible()
  rerender(<Reading reads={reads} isPair={false} />)
  expect(screen.getByText('Tap in the middle')).toBeVisible()
  expect(screen.queryByText(CORNER)).toBeNull()
})
