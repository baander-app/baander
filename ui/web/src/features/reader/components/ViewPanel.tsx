import { useId, useRef, useState, type CSSProperties, type ReactNode } from 'react'
import { Settings2 } from 'lucide-react'
import { Portal, RadioGroup, VisuallyHidden } from 'radix-ui'
import styled, { css } from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { ClearGround } from '@/shared/components/ui/clear-ground'
import { Popover, PopoverContent, PopoverTrigger } from '@/shared/components/ui/popover'
import { Sheet, SheetContent, SheetHeader, SheetTitle, SheetTrigger } from '@/shared/components/ui/sheet'
import { Switch } from '@/shared/components/ui/switch'
import { useMediaQuery } from '@/shared/hooks/use-media-query'
import type { Read } from '../lib/gestures'
import { COVERS_APP } from '../lib/thresholds'
import { IconControl } from './IconControl'
import { PanelHeading } from './panel-heading'
import { ReaderHelp } from './ReaderHelp'

const groups = css`
  --group-gap: var(--space-md);
  --row-gap: var(--space-sm);
  gap: var(--group-gap);
  padding: var(--space-md);
`

const Panel = styled(PopoverContent)`
  position: relative;
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  width: 22.5rem;
  ${groups}
  overflow-y: auto;

  /* All choices for a book stand in the window of a low laptop without scrolling. */
  @media (max-height: 719px) {
    --group-gap: var(--space-sm);
    --row-gap: var(--space-xs);
  }
`

/** The choices, which stand in two columns where a phone held sideways has the width but not the height for them. */
const Groups = styled.div`
  display: grid;
  gap: var(--group-gap);

  @media (max-height: 479px) and (min-width: 560px) {
    display: block;
    columns: 2;
    column-gap: var(--space-lg);

    > * { break-inside: avoid; }
    > :not(:first-child) { margin-top: var(--group-gap); }
  }
`

/** Leaves the page in sight, which shows each choice. */
const LowSheet = styled(SheetContent)`
  max-height: 70dvh;
  ${groups}
  border-top: 1px solid var(--color-border);
  border-radius: var(--radius-xl) var(--radius-xl) 0 0;
  overscroll-behavior: contain;

  @media (max-height: 479px) { --group-gap: var(--space-sm); }
`

const SheetHead = styled(SheetHeader)`
  padding: 0;
`

const Group = styled.div`
  display: grid;
  gap: var(--row-gap);
`

/** Equal columns, of which one grows when its words need more. */
const columns = css`
  display: grid;
  grid-template-columns: repeat(var(--columns, 2), minmax(max-content, 1fr));
  gap: var(--space-sm);
`

/** Three choices stand in one row, and four in two. */
const columnsFor = (count: number) => ({ '--columns': count % 3 === 0 ? 3 : 2 }) as CSSProperties

const ButtonRow = styled.div`
  ${columns}
`

const OptionRow = styled(RadioGroup.Root)`
  ${columns}
`

const Choice = styled(Button)`
  position: relative;
  height: 2rem;
  gap: var(--space-sm);
  padding: 0 var(--space-sm);

  &[data-state='checked'],
  &[data-state='checked']:hover {
    background-color: var(--color-selected);
    color: var(--color-foreground);
  }

  /* The fill alone differs too little from that of the others. */
  &[data-state='checked']::after {
    content: '';
    position: absolute;
    bottom: 0.1875rem;
    left: calc(50% - 0.5rem);
    width: 1rem;
    height: 2px;
    border-radius: 1px;
    background-color: currentColor;
  }

  &:has(> span) { justify-content: flex-start; }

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
  padding-top: var(--group-gap);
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
      <PanelHeading id={headingId}>{label}</PanelHeading>
      <OptionRow
        aria-labelledby={headingId}
        value={value ?? ''}
        style={columnsFor(choices.length)}
        onValueChange={chosen => onChoose(chosen as T)}
      >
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
      <PanelHeading id={headingId}>{label}</PanelHeading>
      <ButtonRow style={columnsFor(steps.length)}>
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
  /** What is open, for the help. */
  reads?: Read
  /** Gives the focus to the pages after a panel that a pointer opened. */
  onDone: () => void
  /** The choices of the open issue or book. */
  children: ReactNode
}

/** How the pages look. It stays open after a choice, beside the page or below it. */
export function ViewPanel({ entries, reads = 'book', onDone, children }: ViewPanelProps) {
  const isSheet = useMediaQuery(COVERS_APP)
  const [isOpen, setIsOpen] = useState(false)
  const byPointer = useRef(false)
  const [isHelpOpen, setIsHelpOpen] = useState(false)
  /** Whether the help opens once the panel has gone and given the focus back, which is where the help returns it. */
  const asksForHelp = useRef(false)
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
    if (asksForHelp.current) setIsHelpOpen(true)
    asksForHelp.current = false
    if (!byPointer.current) return
    event.preventDefault()
    onDone()
  }
  const content = (
    <>
      <Groups>{children}</Groups>
      <Entries style={columnsFor(entries.length + 1)}>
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
        <Choice
          variant="secondary"
          onClick={() => {
            asksForHelp.current = true
            setIsOpen(false)
          }}
        >
          Help
        </Choice>
      </Entries>
    </>
  )
  const helpDialog = <ReaderHelp open={isHelpOpen} onOpenChange={setIsHelpOpen} reads={reads} />

  if (isSheet) {
    return (
      <Sheet open={isOpen} onOpenChange={setIsOpen}>
        {button}
        <LowSheet side="bottom" dims={false} aria-describedby={undefined} onCloseAutoFocus={onCloseAutoFocus}>
          <SheetHead><SheetTitle>View</SheetTitle></SheetHead>
          {content}
        </LowSheet>
        {helpDialog}
      </Sheet>
    )
  }

  return (
    // A press outside only closes it, and turns no page.
    <Popover modal open={isOpen} onOpenChange={setIsOpen}>
      {button}
      {isOpen && <Portal.Root><ClearGround /></Portal.Root>}
      <Panel aria-label="View" align="end" onCloseAutoFocus={onCloseAutoFocus}>
        <VisuallyHidden.Root asChild><h2>View</h2></VisuallyHidden.Root>
        {content}
      </Panel>
      {helpDialog}
    </Popover>
  )
}
