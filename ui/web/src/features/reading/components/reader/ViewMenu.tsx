import { useRef } from 'react'
import { Settings2 } from 'lucide-react'
import styled from 'styled-components'
import {
  DropdownMenu,
  DropdownMenuCheckboxItem,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuRadioGroup,
  DropdownMenuRadioItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/shared/components/ui/dropdown-menu'
import type { PagePaper, ReaderView, ReadingDirection } from '../../stores/reader-view-store'
import { IconControl } from './IconControl'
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

const PAPERS: { value: PagePaper; name: string }[] = [
  { value: 'printed', name: 'As printed' },
  { value: 'warm', name: 'Warm' },
  { value: 'dimmed', name: 'Dimmed' },
  { value: 'inverted', name: 'Inverted' },
]

const Menu = styled(DropdownMenuContent)`
  width: 14rem;
`

/** Leaves the menu open, so that the pages show the choice before the next one. */
const staysOpen = (event: Event) => event.preventDefault()

interface ChoicesProps<T extends string> {
  label: string
  value: T
  choices: readonly { value: T; name: string }[]
  onChoose: (value: T) => void
}

function Choices<T extends string>({ label, value, choices, onChoose }: ChoicesProps<T>) {
  return (
    <DropdownMenuRadioGroup aria-label={label} value={value} onValueChange={chosen => onChoose(chosen as T)}>
      <DropdownMenuLabel>{label}</DropdownMenuLabel>
      {choices.map(choice => (
        <DropdownMenuRadioItem key={choice.value} value={choice.value} onSelect={staysOpen}>
          {choice.name}
        </DropdownMenuRadioItem>
      ))}
    </DropdownMenuRadioGroup>
  )
}

export interface MenuEntry {
  label: string
  disabled?: boolean
  run: () => void
}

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
  const byPointer = useRef(false)

  return (
    <DropdownMenu>
      <IconControl
        label="View"
        wrap={button => (
          <DropdownMenuTrigger
            asChild
            onPointerDown={() => { byPointer.current = true }}
            onKeyDown={() => { byPointer.current = false }}
          >
            {button}
          </DropdownMenuTrigger>
        )}
      >
        <Settings2 />
      </IconControl>
      <Menu
        align="end"
        onCloseAutoFocus={event => {
          if (!byPointer.current) return
          event.preventDefault()
          onDone()
        }}
      >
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
        {entries.length > 0 && <DropdownMenuSeparator />}
        {entries.map(({ label, disabled, run }) => (
          <DropdownMenuItem key={label} disabled={disabled} onSelect={run}>{label}</DropdownMenuItem>
        ))}
      </Menu>
    </DropdownMenu>
  )
}
