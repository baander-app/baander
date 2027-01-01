import { useId, useRef, useState, type ReactNode } from 'react'
import { Settings2 } from 'lucide-react'
import { RadioGroup } from 'radix-ui'
import styled, { css } from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { Popover, PopoverContent, PopoverTrigger } from '@/shared/components/ui/popover'
import { Sheet, SheetContent, SheetHeader, SheetTitle, SheetTrigger } from '@/shared/components/ui/sheet'
import { Switch } from '@/shared/components/ui/switch'
import { useMediaQuery } from '@/shared/hooks/use-media-query'
import { textRole } from '@/shared/theme'
import { COVERS_APP } from '../lib/thresholds'
import { IconControl } from './IconControl'

const groups = css`
  gap: var(--space-md);
  padding: var(--space-md);
`

const Panel = styled(PopoverContent)`
  position: relative;
  display: grid;
  width: 22.5rem;
  ${groups}
  overflow-y: auto;
`

/** Leaves the page in sight, which shows each choice. */
const LowSheet = styled(SheetContent)`
  max-height: 70dvh;
  ${groups}
  border-top: 1px solid var(--color-border);
  border-radius: var(--radius-xl) var(--radius-xl) 0 0;
  overscroll-behavior: contain;

  @media (pointer: coarse) {
    [data-slot='sheet-close'] {
      top: 0.25rem;
      right: 0.25rem;
      width: 2.75rem;
      height: 2.75rem;
    }
  }
`

const SheetHead = styled(SheetHeader)`
  padding: 0;
`

const Group = styled.div`
  display: grid;
  gap: var(--space-sm);
`

const Heading = styled.h3`
  ${textRole('body-sm')}
  margin: 0;
  color: var(--color-muted-foreground);
  font-weight: 600;
`

const row = css`
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-sm);
`

const ButtonRow = styled.div`
  ${row}
`

const OptionRow = styled(RadioGroup.Root)`
  ${row}
`

const Choice = styled(Button)`
  height: 2rem;
  gap: var(--space-sm);
  padding: 0 var(--space-md);

  &[data-state='checked'],
  &[data-state='checked']:hover {
    background-color: var(--color-selected);
    color: var(--color-foreground);
  }

  @media (pointer: coarse) { height: 2.75rem; }
`

const SwitchLine = styled.label`
  display: flex;
  min-height: 2rem;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-md);
  cursor: pointer;

  @media (pointer: coarse) { min-height: 2.75rem; }
`

const Entries = styled(ButtonRow)`
  padding-top: var(--space-md);
  border-top: 1px solid var(--color-border);
`

interface OptionsProps<T extends string> {
  label: string
  /** Null while none of the choices says how the pages look. */
  value: T | null
  choices: readonly { value: T; name: string }[]
  onChoose: (value: T) => void
  /** What shows a choice before its name. */
  sampleOf?: (value: T) => ReactNode
}

/** Choices side by side, one of which is on. They are one stop of the Tab key, and the arrows choose. */
export function Options<T extends string>({ label, value, choices, onChoose, sampleOf }: OptionsProps<T>) {
  const headingId = useId()

  return (
    <Group>
      <Heading id={headingId}>{label}</Heading>
      <OptionRow aria-labelledby={headingId} value={value ?? ''} onValueChange={chosen => onChoose(chosen as T)}>
        {choices.map(choice => (
          <RadioGroup.Item key={choice.value} value={choice.value} asChild>
            <Choice variant="secondary">
              {sampleOf?.(choice.value)}
              {choice.name}
            </Choice>
          </RadioGroup.Item>
        ))}
      </OptionRow>
    </Group>
  )
}

interface Step {
  name: string
  disabled?: boolean
  press: () => void
}

/** Buttons that change one thing by steps. */
export function Steps({ label, steps }: { label: string; steps: readonly Step[] }) {
  const headingId = useId()

  return (
    <Group role="group" aria-labelledby={headingId}>
      <Heading id={headingId}>{label}</Heading>
      <ButtonRow>
        {steps.map(({ name, disabled, press }) => (
          <Choice key={name} variant="secondary" disabled={disabled} onClick={press}>{name}</Choice>
        ))}
      </ButtonRow>
    </Group>
  )
}

interface OnOffProps {
  label: string
  on: boolean
  onSwitch: (on: boolean) => void
}

export function OnOff({ label, on, onSwitch }: OnOffProps) {
  return (
    <SwitchLine>
      {label}
      <Switch checked={on} onCheckedChange={onSwitch} />
    </SwitchLine>
  )
}

export interface PanelEntry {
  label: string
  disabled?: boolean
  run: () => void
}

interface ViewPanelProps {
  /** What the upper bar has no room for. */
  entries: readonly PanelEntry[]
  /** Gives the focus to the pages after a panel that a pointer opened. */
  onDone: () => void
  /** The choices of the open issue or book. */
  children: ReactNode
}

/** How the pages look. It stays open after a choice, beside the page or below it. */
export function ViewPanel({ entries, onDone, children }: ViewPanelProps) {
  const isSheet = useMediaQuery(COVERS_APP)
  const [isOpen, setIsOpen] = useState(false)
  const byPointer = useRef(false)
  const Trigger = isSheet ? SheetTrigger : PopoverTrigger
  const button = (
    <IconControl
      label="View"
      word="View"
      wrap={control => (
        <Trigger
          asChild
          onPointerDown={() => { byPointer.current = true }}
          onKeyDown={() => { byPointer.current = false }}
        >
          {control}
        </Trigger>
      )}
    >
      <Settings2 />
    </IconControl>
  )
  const onCloseAutoFocus = (event: Event) => {
    if (!byPointer.current) return
    event.preventDefault()
    onDone()
  }
  const content = (
    <>
      {children}
      {entries.length > 0 && (
        <Entries>
          {entries.map(({ label, disabled, run }) => (
            <Choice
              key={label}
              variant="secondary"
              disabled={disabled}
              onClick={() => {
                setIsOpen(false)
                run()
              }}
            >
              {label}
            </Choice>
          ))}
        </Entries>
      )}
    </>
  )

  if (isSheet) {
    return (
      <Sheet open={isOpen} onOpenChange={setIsOpen}>
        {button}
        <LowSheet side="bottom" dims={false} aria-describedby={undefined} onCloseAutoFocus={onCloseAutoFocus}>
          <SheetHead><SheetTitle>View</SheetTitle></SheetHead>
          {content}
        </LowSheet>
      </Sheet>
    )
  }

  return (
    // A press outside only closes it, and turns no page.
    <Popover modal open={isOpen} onOpenChange={setIsOpen}>
      {button}
      <Panel aria-label="View" align="end" onCloseAutoFocus={onCloseAutoFocus}>{content}</Panel>
    </Popover>
  )
}
