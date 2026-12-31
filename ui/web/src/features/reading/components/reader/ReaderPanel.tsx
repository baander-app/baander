import type { Ref } from 'react'
import { X } from 'lucide-react'
import styled from 'styled-components'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/shared/components/ui/tabs'
import type { PageMark } from '../../api/types'
import type { PageMarks } from '../../hooks/use-page-marks'
import { IconControl } from './IconControl'
import { IssueSearch } from './IssueSearch'
import { MarkList } from './MarkList'
import { PageOverview } from './PageOverview'
import type { PageSizes } from './page-spreads'

export type PanelTab = 'pages' | 'bookmarks' | 'search'

const TABS: { tab: PanelTab; name: string }[] = [
  { tab: 'pages', name: 'Pages' },
  { tab: 'bookmarks', name: 'Bookmarks' },
  { tab: 'search', name: 'Search' },
]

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

  @media (pointer: coarse) {
    [role='tablist'] { height: 2.75rem; }
  }
`

const List = styled(TabsContent)`
  min-height: 0;
  overflow: hidden;
`

interface ReaderPanelProps {
  ref: Ref<HTMLElement>
  tab: PanelTab
  issueId: string
  pageCount: number
  pageSizes: PageSizes
  hasText: boolean
  marks: PageMarks
  query: string
  /** The pages that the reader shows. */
  shown: readonly number[]
  onSwitchTab: (tab: PanelTab) => void
  onSearch: (query: string) => void
  /** @param byPointer whether a pointer chose the page, which leaves the focus to the pages */
  onChoose: (page: number, byPointer: boolean) => void
  onChooseMark: (mark: PageMark, byPointer: boolean) => void
  onWriteNote: (mark: PageMark) => void
  onLoseFocus: () => void
  onClose: () => void
}

/** The lists that lead to a page. Most keys of the reader rest while the focus is here. */
export function ReaderPanel({
  ref,
  tab,
  issueId,
  pageCount,
  pageSizes,
  hasText,
  marks,
  query,
  shown,
  onSwitchTab,
  onSearch,
  onChoose,
  onChooseMark,
  onWriteNote,
  onLoseFocus,
  onClose,
}: ReaderPanelProps) {
  return (
    <Panel
      ref={ref}
      aria-label="Pages, bookmarks and search"
      onKeyDown={event => {
        // A menu of the panel is outside of it in the document, and closes itself.
        if (event.key !== 'Escape' || !event.currentTarget.contains(event.target as Node)) return
        event.stopPropagation()
        onClose()
      }}
    >
      <Lists value={tab} onValueChange={value => onSwitchTab(value as PanelTab)}>
        <Head>
          <TabsList variant="line" aria-label="Find a page">
            {TABS.map(({ tab: value, name }) => <TabsTrigger key={value} value={value}>{name}</TabsTrigger>)}
          </TabsList>
          <IconControl label="Close the panel" onClick={onClose}><X /></IconControl>
        </Head>
        <List value="pages" tabIndex={-1}>
          <PageOverview
            issueId={issueId}
            pageCount={pageCount}
            pageSizes={pageSizes}
            shown={shown}
            isBookmarked={marks.isBookmarked}
            onChoose={onChoose}
          />
        </List>
        <List value="bookmarks" tabIndex={-1}>
          <MarkList
            marks={marks}
            shown={shown}
            onChoose={onChooseMark}
            onWriteNote={onWriteNote}
            onLoseFocus={onLoseFocus}
          />
        </List>
        <List value="search" tabIndex={-1}>
          <IssueSearch
            issueId={issueId}
            hasText={hasText}
            query={query}
            shown={shown}
            onSearch={onSearch}
            onChoose={onChoose}
          />
        </List>
      </Lists>
    </Panel>
  )
}
