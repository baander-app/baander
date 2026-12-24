import { afterEach, describe, expect, it, vi } from 'vitest'
import { cleanup, fireEvent, screen } from '@testing-library/react'
import { render } from '../../../../../tests/test-utils'
import { ContextMenu, ContextMenuContent, ContextMenuItem, ContextMenuTrigger } from '../context-menu'

const RIGHT = 2

describe('ContextMenu', () => {
  afterEach(cleanup)

  function openAt(clientX: number, clientY: number) {
    const chosen = vi.fn()
    render(
      <ContextMenu>
        <ContextMenuTrigger>Album</ContextMenuTrigger>
        <ContextMenuContent>
          <ContextMenuItem onSelect={chosen}>Get Info</ContextMenuItem>
        </ContextMenuContent>
      </ContextMenu>,
    )
    fireEvent.contextMenu(screen.getByText('Album'), { button: RIGHT, clientX, clientY })

    return { chosen, item: screen.getByRole('menuitem', { name: 'Get Info' }) }
  }

  it.each([
    ['right button', { button: RIGHT }],
    ['left button of a Ctrl-click', { button: 0, ctrlKey: true }],
  ])('stays open when the %s is let go where it was pressed, with an item there', (_, press) => {
    const { chosen, item } = openAt(100, 200)

    fireEvent.pointerUp(item, { ...press, clientX: 101, clientY: 200 })

    expect(chosen).not.toHaveBeenCalled()
    expect(screen.getByRole('menu')).toBeInTheDocument()
  })

  it('chooses the item the right button was dragged to', () => {
    const { chosen, item } = openAt(100, 200)

    fireEvent.pointerUp(item, { button: RIGHT, clientX: 130, clientY: 240 })

    expect(chosen).toHaveBeenCalledOnce()
  })

  it('chooses a clicked item, also right at the opening point', () => {
    const { chosen, item } = openAt(100, 200)

    fireEvent.pointerDown(item, { button: 0, clientX: 100, clientY: 200 })
    fireEvent.pointerUp(item, { button: 0, clientX: 100, clientY: 200 })
    fireEvent.click(item)

    expect(chosen).toHaveBeenCalledOnce()
  })
})
