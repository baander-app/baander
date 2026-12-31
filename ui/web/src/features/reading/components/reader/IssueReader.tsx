import { useEffect, useEffectEvent, useReducer, useRef, useState, type FocusEvent, type PointerEvent } from 'react'
import { flushSync } from 'react-dom'
import { ChevronLeft, ChevronRight } from 'lucide-react'
import { VisuallyHidden } from 'radix-ui'
import { toast } from 'sonner'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { useMediaQuery } from '@/shared/hooks/use-media-query'
import type { Highlight, HighlightColor, IssueDetail, PageMark } from '../../api/types'
import {
  BOOKMARKED_NOTICE,
  markRefusal,
  NOT_HIGHLIGHTED,
  noteLabel,
  usePageMarks,
} from '../../hooks/use-page-marks'
import { copyText } from '../../lib/copy-text'
import { issueFullName } from '../../lib/issue-label'
import { bookmarkOf, isHighlight, type Passage } from '../../lib/page-marks'
import { PAGE_WIDTHS } from '../../services/reader-api'
import { usePagePictures } from '../../services/use-page-pictures'
import { usePositionReports } from '../../services/use-position-reports'
import { useHasText } from '../../services/use-reader-queries'
import { useReaderView, useReadingDirection, type ReaderView } from '../../stores/reader-view-store'
import { markColorsOfPaper } from '../highlight-colors'
import { HighlightBar } from './HighlightBar'
import { NoteDialog } from './NoteDialog'
import { PageChooser } from './PageChooser'
import { spreadName } from './page-spreads'
import { PageStage } from './PageStage'
import { ReaderPanel, type PanelTab } from './ReaderPanel'
import {
  chooseDirection,
  chooseFit,
  chooseLayout,
  goBack,
  goToPage,
  openReader,
  placeBox,
  placeSpread,
  readPage,
  returnPage,
  shiftPairs,
  showsTwoPages,
  sideOfNext,
  spreadsAround,
  turnPage,
  type ReaderChange,
  type ReaderState,
} from './reader-state'
import { COVERS_PAGES, TOOLBAR_ROOM } from './reader-thresholds'
import { ReaderToolbar } from './ReaderToolbar'
import { SelectionHandles } from './SelectionHandles'
import { useNoticeRoom } from './use-notice-room'
import { useReaderKeys } from './use-reader-keys'
import { useRestingControls } from './use-resting-controls'
import { useShownWords } from './use-shown-words'
import { useSought, type AskedPlace } from './use-sought'
import { useWordSelection } from './use-word-selection'
import { WayOn } from './WayOn'
import {
  around,
  findsOf,
  passageLines,
  passageProblem,
  passageText,
  rangeOf,
  type Find,
  type WordSelection,
} from './word-selection'

const COPY_NOTICE = 'reading-copied'

const Reader = styled.section`
  ${markColorsOfPaper}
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

/** How many finds the shown pages have, which a screen reader gets as a number instead of one by one. */
function findsText(finds: ReadonlyMap<number, readonly Find[]>): string {
  return [...finds]
    .filter(([, found]) => found.length > 0)
    .map(([page, { length }]) => `${length} ${length === 1 ? 'find' : 'finds'} on page ${page}`)
    .join(', ')
}

function applyChange(state: ReaderState, change: ReaderChange): ReaderState {
  return change(state)
}

/** The shown pages that have more device pixels to fill than the usual picture holds, and can fill them. */
function pagesToSharpen(state: ReaderState, shown: readonly number[], kind: IssueDetail['kind']): readonly number[] {
  const { width } = placeSpread(state, shown, 0)
  if (width / shown.length * window.devicePixelRatio <= PAGE_WIDTHS.usual) return []
  if (kind !== 'comic') return shown

  // The sizes of a comic are pixels, and the server makes no picture wider than its page.
  return shown.filter(page => (state.pageSizes[page - 1]?.[0] ?? 0) > PAGE_WIDTHS.usual)
}

/** What the open note belongs to. For words that are not highlighted yet it makes the highlight. */
type Noted =
  | { kind: 'bookmark'; page: number }
  | { kind: 'highlight'; mark: Highlight }
  | { kind: 'words'; passage: Passage }

interface IssueReaderProps {
  issue: IssueDetail
  pageCount: number
  /** Null to open where the member stopped. */
  asked: AskedPlace | null
  /** The words whose finds are marked on the pages. */
  searched: string
  onSearch: (words: string) => void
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
  asked,
  searched,
  onSearch,
  full,
  onSwitchFull,
  onTurn,
  onLeave,
  onOpenIssue,
}: IssueReaderProps) {
  const reader = useRef<HTMLElement>(null)
  const panelElement = useRef<HTMLElement>(null)
  const barButtons = useRef<HTMLDivElement>(null)
  /** The selection as a finger found it when it took one of its handles. */
  const taken = useRef<WordSelection | null>(null)
  const { view, chooseView } = useReaderView()
  const direction = useReadingDirection(issue.publication)
  const [state, change] = useReducer(applyChange, null, () => openReader({
    pageCount,
    pageSizes: issue.pageSizes,
    page: asked?.page ?? issue.reading.page,
    layout: view.layout,
    fit: view.fit,
    rightToLeft: direction.rightToLeft,
  }))
  const { hidden, wake, hide, onControlFocus } = useRestingControls()
  const [panel, setPanel] = useState<PanelTab | null>(null)
  const [noted, setNoted] = useState<Noted | null>(null)
  const [spoken, setSpoken] = useState({ count: 0, text: '' })
  const coversPages = useMediaQuery(COVERS_PAGES)
  const focusPages = () => reader.current?.focus({ preventScroll: true })
  const marks = usePageMarks(issue.publicId, page => {
    // The notices give their focus back when they lose it, which would take it out of the dialog again.
    focusPages()
    setNoted({ kind: 'bookmark', page })
  })
  const highlights = marks.marks.filter(isHighlight)

  const { before, shown, after } = spreadsAround(state)
  const name = spreadName(shown, pageCount, marks.isBookmarked)
  const pictures = usePagePictures(issue.publicId, {
    pages: shown,
    pageCount,
    forward: state.forward,
    large: pagesToSharpen(state, shown, issue.kind),
  })
  const hasText = useHasText(issue)
  const words = useShownWords(issue, hasText, shown, pictures, searched)
  const finds = new Map([...words].map(([page, { text }]) => [page, text ? findsOf(text) : []]))
  const speak = (text: string) => setSpoken(({ count }) => ({ count: count + 1, text }))
  const hands = useWordSelection({
    state,
    change,
    words,
    highlights,
    onRefuse: reason => toast(reason, { id: 'reading-no-words' }),
    onLead: text => {
      // The first words of a page can lie under the upper bar.
      hide()
      speak(text)
    },
    onAskBar: () => barButtons.current?.querySelector<HTMLElement>('button:not(:disabled)')?.focus(),
  })
  const seek = useSought(asked, { state, change, finds, highlights })
  const stoodAt = readPage(state)
  // A look at the last page is no reason to call the issue read. One that opens there has nowhere to turn.
  const opensAtEnd = asked === null && state.jumps.length === 0 && stoodAt === pageCount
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
  const chooseInPanel = (page: number, byPointer: boolean, markId: string | null = null) => {
    seek({ page, markId })
    change(goToPage(page))
    if (coversPages) closePanel()
    else if (byPointer) focusPages()
  }
  const choose = (choice: Partial<ReaderView>) => {
    chooseView(choice)
    if (choice.fit) change(chooseFit(choice.fit))
    if (choice.layout) change(chooseLayout(choice.layout))
  }

  const turnRound = (rightToLeft: boolean) => {
    direction.chooseDirection(rightToLeft)
    change(chooseDirection(rightToLeft))
  }

  const { selection, highlight } = hands
  const selected = selection && rangeOf(selection)
  const selectedText = selection && words.get(selection.page)?.text
  /** The selected words, or the highlight whose bar is open. */
  const marked: Passage | null = selected && selectedText
    ? { page: selection.page, text: passageText(selectedText, selected), lines: passageLines(selectedText, selected) }
    : highlight
  const copyWords = (text: string) => {
    copyText(text)
      .then(() => toast('Copied', { id: COPY_NOTICE }))
      .catch(() => toast.error('The words could not be copied.', { id: COPY_NOTICE }))
  }
  const closeBar = () => {
    hands.close()
    focusPages()
  }
  const pressColor = (color: HighlightColor) => {
    closeBar()
    if (highlight) {
      if (color !== highlight.color) marks.recolor(highlight.publicId, color)
    } else if (marked) {
      marks.highlight(marked, color)
        .then(() => speak(`Highlighted in ${color}`))
        .catch((error: unknown) => {
          toast.error(markRefusal(error, NOT_HIGHLIGHTED))
          hands.selectAgain(selection)
        })
    }
  }
  const saveNote = async (target: Noted, note: string) => {
    if (target.kind === 'bookmark') await marks.saveBookmarkNote(target.page, note)
    else if (target.kind === 'highlight') await marks.saveHighlightNote(target.mark.publicId, note)
    else {
      await marks.highlight(target.passage, 'yellow', note)
      hands.close()
    }
  }
  const markOf = (target: Noted): PageMark | null => {
    if (target.kind === 'words') return null

    return target.kind === 'highlight' ? target.mark : bookmarkOf(marks.marks, target.page) ?? null
  }

  const marksOn = (page: number) => ({
    highlights: highlights.filter(mark => mark.page === page),
    chosen: highlight?.publicId ?? null,
    finds: finds.get(page) ?? [],
    selected: marked && selection?.page === page ? marked.lines : [],
    cursor: selection?.by === 'keys' && selection.page === page
      ? selectedText?.words[selection.head]?.box ?? null
      : null,
  })

  useReaderKeys({
    change,
    onFullScreen: () => onSwitchFull(!full),
    onEscape: () => {
      if (panel) closePanel()
      else if (full) onSwitchFull(false)
      else onLeave()
    },
    onBookmark: () => marks.toggleBookmark(state.page),
    onSwitchLists: () => switchLists(true),
    onGoBack: () => change(goBack()),
    onWords: (key, isShifted) => {
      const isTaken = hands.onKey(key, isShifted)
      // The bar takes the focus along when Escape closes it.
      if (isTaken && key === 'Escape') focusPages()

      return isTaken
    },
    onCopy: () => {
      if (marked) copyWords(marked.text)

      return marked !== null
    },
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
          hasText={hasText}
          isBookmarked={marks.isBookmarked}
          hands={hands}
          marksOn={marksOn}
          onTap={() => { if (hidden) wake(); else hide() }}
        />
        <VisuallyHidden.Root role="status" aria-live="polite">{name}</VisuallyHidden.Root>
        <VisuallyHidden.Root role="status" aria-live="polite">{findsText(finds)}</VisuallyHidden.Root>
        {/* A space more makes another text of a word that comes twice, so that it is announced again. */}
        <VisuallyHidden.Root role="status" aria-live="polite">
          {spoken.text + (spoken.count % 2 === 0 ? '' : '\u00a0')}
        </VisuallyHidden.Root>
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
              bookmarked={marks.isBookmarked(state.page)}
              view={view}
              rightToLeft={state.rightToLeft}
              twoPages={showsTwoPages(state)}
              shifted={state.shifted}
              full={full}
              panel={panel}
              short={coversPages || state.stage.width < TOOLBAR_ROOM}
              onBack={onLeave}
              onBookmark={() => marks.toggleBookmark(state.page)}
              onSwitchSearch={() => { if (panel === 'search') closePanel(); else openPanel('search', true) }}
              onSwitchLists={switchLists}
              onChooseView={choose}
              onChooseDirection={turnRound}
              onShiftPairs={() => change(shiftPairs())}
              onSwitchFull={() => onSwitchFull(!full)}
              onFocusPages={focusPages}
            />
          </TopBar>
          {([[-1, 'Previous page', before], [1, 'Next page', after]] as const).map(([step, label, spread]) => {
            const isAtLeft = step !== sideOfNext(state)

            return (
              <TurnButton
                key={label}
                variant="ghost"
                size="icon-lg"
                aria-label={label}
                style={{ [isAtLeft ? 'left' : 'right']: 'var(--space-md)' }}
                disabled={!spread}
                onClick={() => change(turnPage(step))}
              >
                {isAtLeft ? <ChevronLeft /> : <ChevronRight />}
              </TurnButton>
            )
          })}
          <WayOn
            issue={issue}
            returnPage={returnPage(state)}
            previous={shown.includes(1) ? issue.previous : null}
            next={showsEnd ? issue.next : null}
            rightToLeft={state.rightToLeft}
            onGoBack={() => change(goBack())}
            onOpenIssue={onOpenIssue}
          />
          <BottomBar>
            <PageChooser
              page={state.page}
              pageCount={pageCount}
              shown={name}
              rightToLeft={state.rightToLeft}
              onChoose={page => change(goToPage(page))}
              onDone={focusPages}
            />
          </BottomBar>
        </Controls>
        {marked && selection?.by === 'finger' && (
          <SelectionHandles
            first={placeBox(state, marked.page, marked.lines[0])}
            last={placeBox(state, marked.page, marked.lines[marked.lines.length - 1])}
            onTake={() => { taken.current = selection }}
            onDrag={(handle, point) => { if (taken.current) hands.drag(taken.current, handle, point) }}
            onLetGo={hands.finish}
          />
        )}
        {marked && !hands.isMoving && (
          <HighlightBar
            ref={barButtons}
            around={placeBox(state, marked.page, around(marked.lines))}
            stage={state.stage}
            color={highlight?.color ?? null}
            note={highlight?.note ?? null}
            noteLabel={highlight ? noteLabel(highlight) : 'Note'}
            problem={selected && selectedText ? passageProblem(selectedText, selected) : null}
            onCopy={() => copyWords(marked.text)}
            onColor={pressColor}
            onNote={() => setNoted(highlight ? { kind: 'highlight', mark: highlight } : { kind: 'words', passage: marked })}
            onRemove={highlight ? () => {
              closeBar()
              marks.remove(highlight)
            } : undefined}
          />
        )}
      </Pages>
      {panel && (
        <ReaderPanel
          ref={panelElement}
          tab={panel}
          issue={issue}
          pageCount={pageCount}
          rightToLeft={state.rightToLeft}
          hasText={hasText}
          marks={marks}
          query={searched}
          shown={shown}
          onSwitchTab={switchTab}
          onSearch={onSearch}
          onChoose={chooseInPanel}
          onChooseMark={(mark, byPointer) => chooseInPanel(mark.page, byPointer, isHighlight(mark) ? mark.publicId : null)}
          onWriteNote={mark => setNoted(
            isHighlight(mark) ? { kind: 'highlight', mark } : { kind: 'bookmark', page: mark.page },
          )}
          onLoseFocus={focusPanel}
          onClose={closePanel}
        />
      )}
      {noted && (
        <NoteDialog
          page={noted.kind === 'bookmark' ? noted.page : noted.kind === 'highlight' ? noted.mark.page : noted.passage.page}
          note={markOf(noted)?.note ?? ''}
          unexplained={noted.kind === 'words' ? NOT_HIGHLIGHTED : undefined}
          save={note => saveNote(noted, note)}
          onClose={() => setNoted(null)}
          restoreFocus={() => {
            const entry = panelElement.current?.querySelector<HTMLElement>(`[data-mark="${markOf(noted)?.publicId}"]`)
            if (entry) entry.focus()
            else if (panel) focusPanel()
            else focusPages()
          }}
        />
      )}
    </Reader>
  )
}
