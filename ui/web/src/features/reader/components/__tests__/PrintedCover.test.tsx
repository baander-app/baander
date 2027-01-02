import { createRef } from 'react'
import { cleanup, fireEvent } from '@testing-library/react'
import { afterEach, describe, expect, it } from 'vitest'
import { render } from '../../../../../tests/test-utils'
import { PrintedPicture } from '../PrintedCover'

afterEach(cleanup)

describe('a printed cover', () => {
  it('has the sign of a missing one where the picture cannot be drawn, and tries the next one', () => {
    const ref = createRef<HTMLSpanElement>()
    const { container, rerender } = render(<PrintedPicture ref={ref} src="blob:torn" />)
    fireEvent.error(container.querySelector('img')!)
    expect(container.querySelector('img')).toBeNull()
    expect(container.querySelector('svg')).not.toBeNull()

    rerender(<PrintedPicture ref={ref} src="blob:whole" />)
    expect(container.querySelector('img')).toHaveAttribute('src', 'blob:whole')
  })
})
