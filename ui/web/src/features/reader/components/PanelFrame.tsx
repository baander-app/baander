import type { ReactNode, Ref } from 'react'
import { X } from 'lucide-react'
import styled from 'styled-components'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/shared/components/ui/tabs'
import { IconControl } from './IconControl'

/** Covers the pages below the width of the window that `COVERS_PAGES` names. */
const Panel = styled.aside`
  display: flex;
  flex: none;
  flex-direction: column;
  width: 20rem;
  border-inline-start: 1px solid var(--color-border);
  background-color: var(--color-card);
  color: var(--color-card-foreground);

  @media (max-width: 767px) {
    position: absolute;
    inset: 0;
    width: auto;
    border: 0;
  }
`

const Lists = styled(Tabs)`
  flex: 1;
  gap: 0;
  min-height: 0;
`

const Head = styled.div`
  display: flex;
  min-height: 3rem;
  flex: none;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-sm);
  padding: var(--space-xs) var(--space-md);
  border-bottom: 1px solid var(--color-border);

  /* The words can take a second row. */
  @media (pointer: coarse) {
    && [role='tablist'] [role='tab'] { min-height: 2.75rem; }
  }
`

const List = styled(TabsContent)`
  min-height: 0;
  overflow: hidden;
`

interface PanelFrameProps<Tab extends string> {
  ref: Ref<HTMLElement>
  label: string
  /** The name of the row of tabs, which says what they lead to. */
  tabsLabel: string
  tab: Tab
  lists: readonly { tab: Tab; name: string; content: ReactNode }[]
  onSwitchTab: (tab: Tab) => void
  onClose: () => void
}

/** The lists that lead to a place. Most keys of the reader rest while the focus is here. */
export function PanelFrame<Tab extends string>({
  ref,
  label,
  tabsLabel,
  tab,
  lists,
  onSwitchTab,
  onClose,
}: PanelFrameProps<Tab>) {
  return (
    <Panel
      ref={ref}
      aria-label={label}
      onKeyDown={event => {
        // A menu of the panel is outside of it in the document, and closes itself.
        if (event.key !== 'Escape' || !event.currentTarget.contains(event.target as Node)) return
        event.stopPropagation()
        onClose()
      }}
    >
      <Lists value={tab} onValueChange={value => onSwitchTab(value as Tab)}>
        <Head>
          <TabsList variant="line" aria-label={tabsLabel}>
            {lists.map(({ tab: value, name }) => <TabsTrigger key={value} value={value}>{name}</TabsTrigger>)}
          </TabsList>
          <IconControl label="Close the panel" onClick={onClose}><X /></IconControl>
        </Head>
        {lists.map(({ tab: value, content }) => (
          <List key={value} value={value} tabIndex={-1}>{content}</List>
        ))}
      </Lists>
    </Panel>
  )
}
