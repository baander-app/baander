import { useRef, type ReactNode } from 'react'
import { Settings2 } from 'lucide-react'
import styled from 'styled-components'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuRadioGroup,
  DropdownMenuRadioItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/shared/components/ui/dropdown-menu'
import { staysOpen } from '../lib/stays-open'
import { IconControl } from './IconControl'

const Menu = styled(DropdownMenuContent)`
  width: 14rem;
`

interface ChoicesProps<T extends string> {
  label: string
  value: T
  choices: readonly { value: T; name: string }[]
  onChoose: (value: T) => void
}

export function Choices<T extends string>({ label, value, choices, onChoose }: ChoicesProps<T>) {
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

interface ViewMenuFrameProps {
  /** What the upper bar has no room for. */
  entries: readonly MenuEntry[]
  /** Gives the focus to the pages after a menu that a pointer opened. */
  onDone: () => void
  /** The choices of the open issue or book. */
  children: ReactNode
}

/** The menu of how the pages look. It stays open after a choice. */
export function ViewMenuFrame({ entries, onDone, children }: ViewMenuFrameProps) {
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
        {children}
        {entries.length > 0 && <DropdownMenuSeparator />}
        {entries.map(({ label, disabled, run }) => (
          <DropdownMenuItem key={label} disabled={disabled} onSelect={run}>{label}</DropdownMenuItem>
        ))}
      </Menu>
    </DropdownMenu>
  )
}
