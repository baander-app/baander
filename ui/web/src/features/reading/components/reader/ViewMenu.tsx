import { Choices, ViewMenuFrame, type MenuEntry } from '@/features/reader/components/ViewMenuFrame'
import { PAPERS } from '@/features/reader/lib/paper'
import { staysOpen } from '@/features/reader/lib/stays-open'
import { DropdownMenuCheckboxItem, DropdownMenuSeparator } from '@/shared/components/ui/dropdown-menu'
import type { ReaderView, ReadingDirection } from '../../stores/reader-view-store'
import type { PageFit } from './page-geometry'
import type { PageLayout } from './page-spreads'

const LAYOUTS: { value: PageLayout; name: string }[] = [
  { value: 'fitting', name: 'Two where they fit' },
  { value: 'one', name: 'One page' },
  { value: 'two', name: 'Two pages' },
]

const FITS: { value: PageFit; name: string }[] = [
  { value: 'page', name: 'Fit page' },
  { value: 'width', name: 'Fit width' },
]

const DIRECTIONS: { value: ReadingDirection; name: string }[] = [
  { value: 'leftToRight', name: 'Left to right' },
  { value: 'rightToLeft', name: 'Right to left' },
]

interface ViewMenuProps {
  view: Pick<ReaderView, 'layout' | 'fit' | 'paper'>
  twoPages: boolean
  shifted: boolean
  /** The direction that the open title is read in, or null where it is no choice. */
  rightToLeft: boolean | null
  /** What the upper bar has no room for. */
  entries: readonly MenuEntry[]
  onChoose: (choice: Partial<ReaderView>) => void
  onShiftPairs: () => void
  onChooseDirection: (rightToLeft: boolean) => void
  /** Gives the focus to the pages after a menu that a pointer opened. */
  onDone: () => void
}

/** How the pages stand, which way they go, how large they are and on what paper. */
export function ViewMenu({
  view,
  twoPages,
  shifted,
  rightToLeft,
  entries,
  onChoose,
  onShiftPairs,
  onChooseDirection,
  onDone,
}: ViewMenuProps) {
  return (
    <ViewMenuFrame entries={entries} onDone={onDone}>
      <Choices label="Pages" value={view.layout} choices={LAYOUTS} onChoose={layout => onChoose({ layout })} />
      <DropdownMenuCheckboxItem
        checked={shifted}
        disabled={!twoPages}
        onCheckedChange={onShiftPairs}
        onSelect={staysOpen}
      >
        Shift pairs
      </DropdownMenuCheckboxItem>
      <DropdownMenuSeparator />
      {rightToLeft !== null && (
        <>
          <Choices
            label="Reading direction of this title"
            value={rightToLeft ? 'rightToLeft' : 'leftToRight'}
            choices={DIRECTIONS}
            onChoose={direction => onChooseDirection(direction === 'rightToLeft')}
          />
          <DropdownMenuSeparator />
        </>
      )}
      <Choices label="Size" value={view.fit} choices={FITS} onChoose={fit => onChoose({ fit })} />
      <DropdownMenuSeparator />
      <Choices label="Paper" value={view.paper} choices={PAPERS} onChoose={paper => onChoose({ paper })} />
    </ViewMenuFrame>
  )
}
