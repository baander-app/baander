import { useEffect, useEffectEvent, useReducer, useRef, useState, type FocusEvent, type PointerEvent } from 'react'
import { flushSync } from 'react-dom'
import { ChevronLeft, ChevronRight } from 'lucide-react'
import { VisuallyHidden } from 'radix-ui'
import { toast } from 'sonner'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { useMediaQuery } from '@/shared/hooks/use-media-query'
import type { IssueDetail } from '../../api/types'
import { BOOKMARKED_NOTICE, useBookmarks } from '../../hooks/use-bookmarks'
import { issueFullName } from '../../lib/issue-label'
import { bookmarkOf } from '../../lib/page-marks'
import { PAGE_WIDTHS } from '../../services/reader-api'
import { usePagePictures } from '../../services/use-page-pictures'
import { usePositionReports } from '../../services/use-position-reports'
import { useReaderView, type ReaderView } from '../../stores/reader-view-store'
import { NoteDialog } from './NoteDialog'
import { PageChooser } from './PageChooser'
import { spreadName } from './page-spreads'
import { PageStage } from './PageStage'
import { ReaderPanel, type PanelTab } from './ReaderPanel'
import {
  chooseFit,
  chooseLayout,
  goBack,
  goToPage,
  openReader,
  placeSpread,
  readPage,
  returnPage,
  shiftPairs,
  showsTwoPages,
  spreadsAround,
  turnPage,
  type ReaderChange,
  type ReaderState,
} from './reader-state'
import { COVERS_PAGES, TOOLBAR_ROOM } from './reader-thresholds'
import { ReaderToolbar } from './ReaderToolbar'
import { useNoticeRoom } from './use-notice-room'
import { useReaderKeys } from './use-reader-keys'
import { useRestingControls } from './use-resting-controls'
import { WayOn } from './WayOn'

const Reader = styled.section`
  position: relative;
  display: flex;
  height: 100%;
  overflow: hidden;
  outline: none;
  background-color: var(--color-background);
  --upper-bar: calc(3rem + 1px);
  --lower-bar: calc(3rem + 1px);

  @media (pointer: coarse) {
    --upper-bar: calc(3.25rem + 1px);
    --lower-bar: calc(3.25rem + 1px);
  }
`

/** The pages with their controls, which make room for the panel beside them. */
const Pages = styled.div`
  position: relative;
  flex: 1;
  min-width: 0;
  overflow: hidden;
`

/** Rested controls keep their place in the tab order, and come back with the focus. */
const Controls = styled.div`
  [data-rested] & > * {
    opacity: 0;
    pointer-events: none;
  }
`

const Bar = styled.div`
  position: absolute;
  right: 0;
  left: 0;
  display: flex;
  align-items: center;
  gap: var(--space-sm);
  padding: 0 var(--space-md);
  background-color: var(--color-card);
  color: var(--color-card-foreground);
  transition: opacity 120ms ease-out;

  @media (max-width: 767px) { padding: 0 var(--space-sm); }
`

const TopBar = styled(Bar)`
  top: 0;
  height: var(--upper-bar);
  border-bottom: 1px solid var(--color-border);

  @media (max-width: 767px) { gap: 0; }
`

const BottomBar = styled(Bar)`
  bottom: 0;
  height: var(--lower-bar);
  gap: var(--space-md);
  border-top: 1px solid var(--color-border);
`

/** Fingers swipe, so on touch alone the buttons serve screen readers and keyboards. */
const TurnButton = styled(Button)`
  position: absolute;
  top: calc(50% - 1.125rem);
  border-color: var(--color-border);
  background-color: var(--color-card);
  transition: opacity 120ms ease-out;

  &:hover { background-color: var(--color-hover); }
  &:active:not(:has([aria-haspopup])) { transform: none; background-color: var(--color-pressed); }

  @media not all and (any-hover: hover) and (any-pointer: fine) {
    &:not(:focus-visible) {
      opacity: 0;
      pointer-events: none;
    }
  }
`

function applyChange(state: ReaderState, change: ReaderChange): ReaderState {
  return change(state)
}

/** Whether the shown pages have more device pixels to fill than the usual picture holds. */
function needsLargePictures(state: ReaderState, shown: readonly number[]): boolean {
  const { width } = placeSpread(state, shown, 0)

  return width / shown.length * window.devicePixelRatio > PAGE_WIDTHS.usual
}

interface IssueReaderProps {
  issue: IssueDetail
  pageCount: number
  /** The page that a link asked for, or null to open where the member stopped. */
  askedPage: number | null
  full: boolean
  onSwitchFull: (full: boolean) => void
  /** The member turned to another page than the one the issue opened at. */
  onTurn: () => void
  onLeave: () => void
  /** Opens another issue in the place of this one. */
  onOpenIssue: (issueId: string) => void
}

export function IssueReader({
  issue,
  pageCount,
  askedPage,
  full,
  onSwitchFull,
  onTurn,
  onLeave,
  onOpenIssue,
}: IssueReaderProps) {
  const reader = useRef<HTMLElement>(null)
  const panelElement = useRef<HTMLElement>(null)
  const { view, chooseView } = useReaderView()
  const [state, change] = useReducer(applyChange, null, () => openReader({
    pageCount,
    pageSizes: issue.pageSizes,
    page: askedPage ?? issue.reading.page,
    layout: view.layout,
    fit: view.fit,
  }))
  const { hidden, wake, hide, onControlFocus } = useRestingControls()
  const [panel, setPanel] = useState<PanelTab | null>(null)
  const [searched, setSearched] = useState('')
  const [noted, setNoted] = useState<number | null>(null)
  const coversPages = useMediaQuery(COVERS_PAGES)
  const focusPages = () => reader.current?.focus({ preventScroll: true })
  const bookmarks = useBookmarks(issue.publicId, page => {
    // The notices give their focus back when they lose it, which would take it out of the dialog again.
    focusPages()
    setNoted(page)
  })

  const { before, shown, after } = spreadsAround(state)
  const name = spreadName(shown, pageCount, bookmarks.isBookmarked)
  const pictures = usePagePictures(issue.publicId, {
    pages: shown,
    pageCount,
    forward: state.forward,
    large: needsLargePictures(state, shown),
  })
  const stoodAt = readPage(state)
  // A look at the last page is no reason to call the issue read. One that opens there has nowhere to turn.
  const opensAtEnd = askedPage === null && state.jumps.length === 0 && stoodAt === pageCount
  usePositionReports(issue.publicId, state.turned || opensAtEnd ? stoodAt : null)
  const turned = useEffectEvent(onTurn)
  useEffect(() => { if (state.turned) turned() }, [state.turned])

  const showsEnd = shown.includes(pageCount)
  useEffect(() => { if (showsEnd) wake() }, [showsEnd, wake])
  useNoticeRoom()
  // The notice offers a note, which only the open reader can take.
  useEffect(() => () => { toast.dismiss(BOOKMARKED_NOTICE) }, [])

  const focusPanel = () => {
    const list = panelElement.current
    const target = list?.querySelector<HTMLElement>('[data-opens-here]')
      ?? list?.querySelector<HTMLElement>('[role="tab"][data-state="active"]')
    target?.focus()
  }
  const switchTab = (tab: PanelTab) => {
    setPanel(tab)
    if (tab !== 'search') chooseView({ list: tab })
  }
  const openPanel = (tab: PanelTab, takesFocus: boolean) => {
    flushSync(() => switchTab(tab))
    if (takesFocus || coversPages) focusPanel()
  }
  const closePanel = () => {
    setPanel(null)
    focusPages()
  }
  const switchLists = (byKey: boolean) => {
    if (panel === null || panel === 'search') openPanel(view.list, byKey)
    else closePanel()
  }
  const chooseInPanel = (page: number, byPointer: boolean) => {
    change(goToPage(page))
    if (coversPages) closePanel()
    else if (byPointer) focusPages()
  }
  const choose = (choice: Partial<ReaderView>) => {
    chooseView(choice)
    if (choice.fit) change(chooseFit(choice.fit))
    if (choice.layout) change(chooseLayout(choice.layout))
  }

  useReaderKeys({
    change,
    onFullScreen: () => onSwitchFull(!full),
    onEscape: () => {
      if (panel) closePanel()
      else if (full) onSwitchFull(false)
      else onLeave()
    },
    onBookmark: () => bookmarks.toggle(state.page),
    onSwitchLists: () => switchLists(true),
    onGoBack: () => change(goBack()),
  })

  useEffect(() => reader.current?.focus({ preventScroll: true }), [])
  // A button that goes with its page takes the focus along without a word.
  useEffect(() => {
    if (document.activeElement !== document.body) return
    onControlFocus(false)
    reader.current?.focus({ preventScroll: true })
  }, [state.page, onControlFocus])

  /** A pointer that used a control leaves the focus to the pages, so that Space reads on. */
  const releaseControl = ({ currentTarget, target }: PointerEvent) => {
    // The menu is outside of the controls in the document, and its button keeps the focus for it.
    if (!(target instanceof Element) || !currentTarget.contains(target)) return
    if (!target.closest('input, [aria-haspopup]')) focusPages()
  }
  const loseControlFocus = (event: FocusEvent) => {
    if (!event.currentTarget.contains(event.relatedTarget)) onControlFocus(false)
  }

  return (
    <Reader
      ref={reader}
      tabIndex={-1}
      aria-label={issueFullName(issue)}
      data-rested={hidden || undefined}
      data-paper={view.paper}
      onPointerMove={event => { if (event.pointerType === 'mouse') wake() }}
    >
      <Pages inert={panel !== null && coversPages}>
        <PageStage
          issueId={issue.publicId}
          coverUrl={issue.coverUrl}
          state={state}
          change={change}
          pictures={pictures}
          hasText={issue.hasText}
          isBookmarked={bookmarks.isBookmarked}
          onTap={() => { if (hidden) wake(); else hide() }}
        />
        <VisuallyHidden.Root role="status" aria-live="polite">{name}</VisuallyHidden.Root>
        <Controls
          onPointerDown={wake}
          onPointerMove={wake}
          onPointerUp={releaseControl}
          onFocus={() => onControlFocus(true)}
          onBlur={loseControlFocus}
        >
          <TopBar>
            <ReaderToolbar
              issue={issue}
              page={state.page}
              bookmarked={bookmarks.isBookmarked(state.page)}
              view={view}
              twoPages={showsTwoPages(state)}
              shifted={state.shifted}
              full={full}
              panel={panel}
              short={coversPages || state.stage.width < TOOLBAR_ROOM}
              onBack={onLeave}
              onBookmark={() => bookmarks.toggle(state.page)}
              onSwitchSearch={() => { if (panel === 'search') closePanel(); else openPanel('search', true) }}
              onSwitchLists={switchLists}
              onChooseView={choose}
              onShiftPairs={() => change(shiftPairs())}
              onSwitchFull={() => onSwitchFull(!full)}
              onFocusPages={focusPages}
            />
          </TopBar>
          <TurnButton
            variant="ghost"
            size="icon-lg"
            aria-label="Previous page"
            style={{ left: 'var(--space-md)' }}
            disabled={!before}
            onClick={() => change(turnPage(-1))}
          >
            <ChevronLeft />
          </TurnButton>
          <TurnButton
            variant="ghost"
            size="icon-lg"
            aria-label="Next page"
            style={{ right: 'var(--space-md)' }}
            disabled={!after}
            onClick={() => change(turnPage(1))}
          >
            <ChevronRight />
          </TurnButton>
          <WayOn
            issue={issue}
            returnPage={returnPage(state)}
            previous={shown.includes(1) ? issue.previous : null}
            next={showsEnd ? issue.next : null}
            onGoBack={() => change(goBack())}
            onOpenIssue={onOpenIssue}
          />
          <BottomBar>
            <PageChooser
              page={state.page}
              pageCount={pageCount}
              shown={name}
              onChoose={page => change(goToPage(page))}
              onDone={focusPages}
            />
          </BottomBar>
        </Controls>
      </Pages>
      {panel && (
        <ReaderPanel
          ref={panelElement}
          tab={panel}
          issueId={issue.publicId}
          pageCount={pageCount}
          pageSizes={issue.pageSizes}
          hasText={issue.hasText}
          bookmarks={bookmarks}
          query={searched}
          shown={shown}
          onSwitchTab={switchTab}
          onSearch={setSearched}
          onChoose={chooseInPanel}
          onWriteNote={setNoted}
          onLoseFocus={focusPanel}
          onClose={closePanel}
        />
      )}
      {noted !== null && (
        <NoteDialog
          key={noted}
          page={noted}
          note={bookmarkOf(bookmarks.marks, noted)?.note ?? ''}
          save={note => bookmarks.saveNote(noted, note)}
          onClose={() => setNoted(null)}
          restoreFocus={() => {
            const entry = panelElement.current?.querySelector<HTMLElement>(`[data-mark-page="${noted}"]`)
            if (entry) entry.focus()
            else if (panel) focusPanel()
            else focusPages()
          }}
        />
      )}
    </Reader>
  )
}
