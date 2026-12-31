import { Choices, ViewMenuFrame, type MenuEntry } from '@/features/reader/components/ViewMenuFrame'
import { PAPERS } from '@/features/reader/lib/paper'
import { staysOpen } from '@/features/reader/lib/stays-open'
import {
  DropdownMenuCheckboxItem,
  DropdownMenuGroup,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
} from '@/shared/components/ui/dropdown-menu'
import { DEFAULT_LOOK, nextSize, type BookLook } from '../../stores/book-look-store'

const PAGES: { value: BookLook['pages']; name: string }[] = [
  { value: 'fitting', name: 'Two where they fit' },
  { value: 'one', name: 'One page' },
  { value: 'two', name: 'Two pages' },
  { value: 'scroll', name: 'Scroll' },
]

const MARGINS: { value: BookLook['margins']; name: string }[] = [
  { value: 'narrow', name: 'Narrow' },
  { value: 'normal', name: 'Normal' },
  { value: 'wide', name: 'Wide' },
]

const LINES: { value: BookLook['lines']; name: string }[] = [
  { value: 'printed', name: 'As printed' },
  { value: 'wide', name: 'Wide' },
  { value: 'wider', name: 'Wider' },
]

interface BookViewMenuProps {
  look: BookLook
  /** Whether the publisher laid out every page, which leaves nothing to choose about the text. */
  isFixed: boolean
  /** What the upper bar has no room for. */
  entries: readonly MenuEntry[]
  onChoose: (choice: Partial<BookLook>) => void
  /** Gives the focus to the pages after a menu that a pointer opened. */
  onDone: () => void
}

/** How the pages stand, how the text looks and on what paper. */
export function BookViewMenu({ look, isFixed, entries, onChoose, onDone }: BookViewMenuProps) {
  const sizes = [
    { name: 'Larger', size: nextSize(look.size, 1) },
    { name: 'Smaller', size: nextSize(look.size, -1) },
    { name: 'Back to 100\u00a0%', size: DEFAULT_LOOK.size },
  ]

  return (
    <ViewMenuFrame entries={entries} onDone={onDone}>
      <Choices label="Pages" value={look.pages} choices={PAGES} onChoose={pages => onChoose({ pages })} />
      <DropdownMenuSeparator />
      {!isFixed && (
        <>
          <DropdownMenuGroup aria-label="Text size">
            <DropdownMenuLabel>{`Text size, ${look.size}\u00a0%`}</DropdownMenuLabel>
            {sizes.map(({ name, size }) => (
              <DropdownMenuItem
                key={name}
                disabled={size === look.size}
                onSelect={event => {
                  staysOpen(event)
                  onChoose({ size })
                }}
              >
                {name}
              </DropdownMenuItem>
            ))}
          </DropdownMenuGroup>
          <DropdownMenuSeparator />
          <Choices label="Margins" value={look.margins} choices={MARGINS} onChoose={margins => onChoose({ margins })} />
          <DropdownMenuSeparator />
          <Choices label="Lines" value={look.lines} choices={LINES} onChoose={lines => onChoose({ lines })} />
          <DropdownMenuSeparator />
          <DropdownMenuCheckboxItem
            checked={look.simple}
            onCheckedChange={simple => onChoose({ simple })}
            onSelect={staysOpen}
          >
            Simple text
          </DropdownMenuCheckboxItem>
          <DropdownMenuSeparator />
        </>
      )}
      <Choices label="Paper" value={look.paper} choices={PAPERS} onChoose={paper => onChoose({ paper })} />
    </ViewMenuFrame>
  )
}
