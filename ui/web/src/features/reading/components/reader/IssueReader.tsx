import { useEffect, useEffectEvent, useLayoutEffect, useReducer, useRef, useState, type CSSProperties } from 'react'
import { toast } from 'sonner'
import { DEFAULT_LOOK, nextSize, useBookLook } from '@/features/books/stores/book-look-store'
import { Announcement, SpokenText } from '@/features/reader/components/Announcement'
import { BackOffer } from '@/features/reader/components/BackOffer'
import { FindStrip } from '@/features/reader/components/FindStrip'
import { HighlightBar } from '@/features/reader/components/HighlightBar'
import { NoteDialog } from '@/features/reader/components/NoteDialog'
import { NoteOffer } from '@/features/reader/components/NoteOffer'
import { BottomBar, Pages, Reader, TopBar } from '@/features/reader/components/reader-frame'
import { PlaceNotSaved } from '@/features/reader/components/PlaceNotSaved'
import { ReaderControls } from '@/features/reader/components/ReaderControls'
import { RibbonControl } from '@/features/reader/components/RibbonControl'
import { TurnButtons } from '@/features/reader/components/TurnButtons'
import { BackPlace } from '@/features/reader/components/way-on-styles'
import { useFocusByTab } from '@/features/reader/hooks/use-focus-by-tab'
import { useNoticeRoom } from '@/features/reader/hooks/use-notice-room'
import { usePanel } from '@/features/reader/hooks/use-panel'
import { useRestingControls } from '@/features/reader/hooks/use-resting-controls'
import { useSize } from '@/features/reader/hooks/use-size'
import { useSpoken } from '@/features/reader/hooks/use-spoken'
import { useTimeInSight } from '@/features/reader/hooks/use-time-in-sight'
import { copyWords } from '@/features/reader/lib/copy-text'
import { markRefusal, NOT_HIGHLIGHTED, NOTE_BUTTON, noteLabel } from '@/features/reader/lib/mark-notices'
import type { HighlightColor } from '@/features/reader/lib/marks'
import { searchable } from '@/features/reader/lib/search-words'
import { sizeStepOf } from '@/features/reader/lib/size-keys'
import { ONE_ROW_FROM, WIDE_READER } from '@/features/reader/lib/thresholds'
import { useOpenReader } from '@/features/reader/stores/open-reader-store'
import type { Highlight, IssueDetail, PageMark } from '../../api/types'
import { usePageMarks } from '../../hooks/use-page-marks'
import { issueFullName } from '../../lib/issue-label'
import { bookmarkLabel, bookmarkOf, isHighlight, type Passage } from '../../lib/page-marks'
import { PAGE_WIDTHS } from '../../services/reader-api'
import { useIssuePosition } from '../../services/use-issue-position'
import { usePagePictures } from '../../services/use-page-pictures'
import { useHasText } from '../../services/use-reader-queries'
import { useReaderView, useReadingDirection, type ReaderView } from '../../stores/reader-view-store'
import { IssuePanel } from './IssuePanel'
import { IssueToolbar } from './IssueToolbar'
import { moveText } from './move-text'
import { spreadName } from './page-spreads'
import { PageChooser } from './PageChooser'
import { PageAsText } from './PageAsText'
import { PageStage } from './PageStage'
import {
  chooseDirection,
  chooseFit,
  chooseLayout,
  endFindRun,
  endZoom,
  goBack,
  goToFind,
  goToPage,
  hangsAtLeft,
  isAtEnd,
  isEnlarged,
  isScrolled,
  openReader,
  placeBox,
  placePage,
  placeSign,
  placeSpread,
  readPage,
  returnPage,
  shiftPairs,
  showsTwoPages,
  spreadsAround,
  spreadsOf,
  stayHere,
  turnPage,
  type ReaderChange,
  type ReaderState,
} from './reader-state'
import { ScrollStage } from './ScrollStage'
import { SelectionHandles } from './SelectionHandles'
import { useIssueFinds } from './use-issue-finds'
import { useReaderKeys } from './use-reader-keys'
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
  const width = isScrolled(state) ? placePage(state, shown, 0, shown[0]).width : placeSpread(state, shown, 0).width / shown.length
  if (width * window.devicePixelRatio <= PAGE_WIDTHS.usual) return []
  if (kind !== 'comic') return shown

  // The sizes of a comic are pixels, and the server makes no picture wider than its page.
  return shown.filter(page => (state.pageSizes[page - 1]?.[0] ?? 0) > PAGE_WIDTHS.usual)
}

interface BookmarkNoted {
  kind: 'bookmark'
  page: number
  /** What a key pressed to open the note. */
  button?: HTMLElement | null
}

/** What the open note belongs to. For words that are not highlighted yet it makes the highlight. */
type Noted =
  | BookmarkNoted
  | { kind: 'highlight'; mark: Highlight }
  | { kind: 'words'; passage: Passage }

/** Names what a note belongs to among all notes that this reader can show, also those of another issue that it opens. */
function noteKey(issueId: string, target: Noted): string {
  switch (target.kind) {
    case 'bookmark': return `${issueId} ${target.page}`
    case 'highlight': return target.mark.publicId
    case 'words': return `${issueId} ${JSON.stringify(target.passage)}`
  }
}

function pageOf(target: Noted): number {
  if (target.kind === 'bookmark') return target.page

  return target.kind === 'highlight' ? target.mark.page : target.passage.page
}

interface IssueReaderProps {
  issue: IssueDetail
  pageCount: number
  /** Null to open where the member stopped. */
  asked: AskedPlace | null
  /** The words whose finds are marked on the pages. */
  searched: string
  onSearch: (words: string) => void
  full: boolean
  /** Null where full screen would change nothing. */
  onSwitchFull: ((full: boolean) => void) | null
  /** The member turned to another page than the one the issue opened at. */
  onTurn: () => void
  onLeave: () => void
  /** Opens another issue in the place of this one. */
  onOpenIssue: (issueId: string) => void
  /** Opens the list of all issues in the place of this one. */
  onOpenTitle: () => void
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
  onOpenTitle,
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
    isLook: asked !== null,
  }))
  const { hidden, near, mouse, wake, hide, toggle, onControlFocus, pointer } = useRestingControls()
  const [noted, setNoted] = useState<Noted | null>(null)
  /** Whether the words of the pages are read in their place. */
  const [asText, setAsText] = useState(false)
  const { look: { size: textSize }, chooseLook } = useBookLook()
  const text = useRef<HTMLDivElement>(null)
  const wayOn = useRef<HTMLDivElement>(null)
  const { height: wayOnHeight } = useSize(wayOn)
  const { spoken, speak } = useSpoken()
  const coversPages = useSize(reader).width < WIDE_READER
  const focusPages = () => reader.current?.focus({ preventScroll: true })
  const byTab = useFocusByTab()
  const panel = usePanel<ReaderView['list']>({
    element: panelElement,
    lastList: view.list,
    keepList: list => chooseView({ list }),
    coversPages,
    focusPages,
  })
  const [offered, setOffered] = useState<{ page: number; label: string } | null>(null)
  const marks = usePageMarks(issue.publicId, (page, mark) => setOffered({ page, label: noteLabel(mark) }))
  const highlights = marks.marks.filter(isHighlight)

  // Text stands in the place of one page or a pair, which it follows by turns.
  const layout = asText && view.layout === 'scroll' ? 'one' : view.layout
  useLayoutEffect(() => change(chooseLayout(layout)), [layout])

  useOpenReader(issue.kind === 'comic' ? 'comic' : 'magazine', showsTwoPages(state) && !asText)

  const { before, shown, after } = spreadsAround(state)
  const isStrip = isScrolled(state)
  // Of pages that follow each other the one in the middle is named.
  const name = spreadName(isStrip ? [state.page] : shown, pageCount, marks.isBookmarked)
  const pictures = usePagePictures(issue.publicId, {
    pages: shown,
    pageCount,
    forward: state.forward,
    large: pagesToSharpen(state, shown, issue.kind),
  })
  const hasText = useHasText(issue)
  const words = useShownWords(issue, hasText, shown, pictures, searched, asText)
  const finds = new Map([...words].map(([page, { text }]) => [page, text ? findsOf(text) : []]))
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
  const seek = useSought(asked, { state, change, words, finds, arePagesRead: !asText, highlights })
  const stoodAt = readPage(state)
  // A look at the last page is no reason to call the issue read. One that opens there has nowhere to turn.
  const opensAtEnd = !state.isLook && state.jumps.length === 0 && stoodAt === pageCount
  const isPlaceLost = useIssuePosition(issue.publicId, state.turned || opensAtEnd ? stoodAt : null)
  const showsEnd = isAtEnd(state)
  const isLooking = state.isLook && !showsEnd
  useTimeInSight(isLooking && !(panel.tab !== null && coversPages) ? state.page : null, () => change(stayHere()))
  const turned = useEffectEvent(onTurn)
  useEffect(() => { if (state.turned) turned() }, [state.turned])

  const { pages: pagesWithFinds, steps, chosenPage } = useIssueFinds({
    issueId: issue.publicId,
    query: hasText ? searched : '',
    firstShown: shown[0],
    isStepping: state.findRun !== null,
    onGo: page => {
      seek({ page, markId: null })
      change(goToFind(page))
      wake()
    },
  })
  useEffect(() => change(endFindRun()), [searched])
  const endSearch = () => {
    onSearch('')
    focusPages()
  }
  const back = returnPage(state)
  const isNarrow = state.stage.width < ONE_ROW_FROM
  useEffect(() => { if (showsEnd) wake() }, [showsEnd, wake])
  useNoticeRoom(isNarrow && pagesWithFinds.length > 0 ? '9.5rem' : undefined)

  const chooseInPanel = (page: number, byPointer: boolean, markId: string | null = null) => {
    seek({ page, markId })
    change(goToPage(page))
    panel.leadToPages(byPointer)
  }
  const chooseFind = (page: number, byPointer: boolean) => {
    steps.choose(pagesWithFinds.indexOf(page))
    panel.leadToPages(byPointer)
  }
  const choose = (choice: Partial<ReaderView>) => {
    chooseView(choice)
    if (choice.fit) change(chooseFit(choice.fit))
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
  const notedBookmark = noted?.kind === 'bookmark' ? bookmarkOf(marks.marks, noted.page) : undefined
  const passageOf = (target: Noted) => target.kind === 'words' ? target.passage.text : markOf(target)?.text ?? null

  // A page alone leaves its bookmark to the button in the upper bar, until there is a note to open.
  const ribbons = isStrip || asText
    ? []
    : shown
      .filter(page => shown.length > 1 || marks.hasNote(page))
      .map(page => ({ page, at: placeSign(state, shown, 0, page), hasNote: marks.hasNote(page) }))
  const isOfferOver = offered !== null && !shown.includes(offered.page)
  if (isOfferOver) setOffered(null)
  const offeredAt = offered && !isOfferOver && marks.isBookmarked(offered.page)
    ? placeSign(state, shown, 0, offered.page)
    : null

  const marksOn = (page: number) => ({
    highlights: highlights.filter(mark => mark.page === page),
    chosen: highlight?.publicId ?? null,
    finds: finds.get(page) ?? [],
    isChosenFind: chosenPage === page,
    selected: marked && selection?.page === page ? marked.lines : [],
    cursor: selection?.by === 'keys' && selection.page === page
      ? selectedText?.words[selection.head]?.box ?? null
      : null,
  })

  useReaderKeys({
    change,
    onFullScreen: () => onSwitchFull?.(!full),
    onEscape: () => {
      if (panel.tab) panel.close()
      else if (asText) {
        setAsText(false)
        // A button of the text goes with it.
        focusPages()
      } else if (isEnlarged(state)) change(endZoom())
      else if (pagesWithFinds.length > 0) onSearch('')
      else if (full) onSwitchFull?.(false)
      else onLeave()
    },
    onBookmark: () => marks.toggleBookmark(state.page),
    onSwitchLists: () => panel.switchLists(true),
    onSearch: issue.kind === 'comic' ? null : panel.openSearch,
    onFindStep: pagesWithFinds.length > 0 ? steps.step : null,
    onGoBack: () => change(goBack()),
    onText: key => {
      if (!asText) return false
      const step = sizeStepOf(key)
      if (step === null) {
        return moveText(text.current, key, {
          rightToLeft: state.rightToLeft,
          turn: by => change(turnPage(by)),
        })
      }
      chooseLook({ size: step === 0 ? DEFAULT_LOOK.size : nextSize(textSize, step) })

      return true
    },
    onWords: (key, isShifted) => {
      if (asText) return false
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
    onControlFocus(null)
    reader.current?.focus({ preventScroll: true })
  }, [state.page, onControlFocus])

  const Stage = isStrip ? ScrollStage : PageStage
  const strip = pagesWithFinds.length > 0 && (
    <FindStrip
      {...steps}
      text={steps.chosen === null
        ? `${pagesWithFinds.length} ${pagesWithFinds.length === 1 ? 'page' : 'pages'}`
        : `${steps.chosen + 1} of ${pagesWithFinds.length} pages`}
      onEnd={endSearch}
    />
  )

  return (
    <Reader
      ref={reader}
      {...byTab}
      tabIndex={0}
      aria-label={issueFullName(issue)}
      data-rested={hidden || undefined}
      data-paper={view.paper}
      data-panel-covers={coversPages || undefined}
      style={{ '--way-on': `${wayOnHeight}px` } as CSSProperties}
    >
      <Pages inert={panel.tab !== null && coversPages} {...pointer}>
        {/* The text says the same words. */}
        <div inert={asText}>
          <Stage
            issueId={issue.publicId}
            coverUrl={issue.coverUrl}
            state={state}
            change={change}
            pictures={pictures}
            hasText={hasText}
            isBookmarked={marks.isBookmarked}
            hasNote={marks.hasNote}
            hands={hands}
            marksOn={marksOn}
            onTap={toggle}
          />
        </div>
        {asText && (
          <PageAsText
            ref={text}
            state={state}
            change={change}
            words={words}
            chosenPage={chosenPage}
            onTap={toggle}
          />
        )}
        <Announcement text={name} />
        <Announcement text={findsText(finds)} />
        <SpokenText spoken={spoken} />
        <ReaderControls onWake={wake} onFocusChange={onControlFocus} onDone={focusPages}>
          <TopBar>
            <IssueToolbar
              issue={issue}
              page={state.page}
              bookmarked={marks.isBookmarked(state.page)}
              view={view}
              zoom={state.view.zoom}
              rightToLeft={state.rightToLeft}
              twoPages={showsTwoPages(state)}
              shifted={state.shifted}
              asText={hasText && issue.kind !== 'comic' ? asText : null}
              full={full}
              panel={panel.tab}
              width={state.stage.width}
              noteOffer={offered && offeredAt && (
                <NoteOffer
                  key={offered.page}
                  label={offered.label}
                  at={offeredAt}
                  isLeft={hangsAtLeft(state, shown, offered.page)}
                  onPress={() => {
                    setOffered(null)
                    setNoted({ kind: 'bookmark', page: offered.page })
                  }}
                  onEnd={() => setOffered(null)}
                />
              )}
              onBack={onLeave}
              onBookmark={() => marks.toggleBookmark(state.page)}
              onSwitchSearch={panel.switchSearch}
              onSwitchLists={panel.switchLists}
              onChooseView={choose}
              onChooseDirection={turnRound}
              onShiftPairs={() => change(shiftPairs())}
              onReadAsText={on => {
                hands.close()
                setAsText(on)
              }}
              onSwitchFull={onSwitchFull && (() => onSwitchFull(!full))}
              onFocusPages={focusPages}
            />
          </TopBar>
          {ribbons.map(({ page, at, hasNote }) => at && (
            <RibbonControl
              key={page}
              at={at}
              isLeft={hangsAtLeft(state, shown, page)}
              mouse={mouse}
              label={hasNote ? `Edit the note of page ${page}` : bookmarkLabel(page, marks.isBookmarked(page))}
              on={marks.isBookmarked(page)}
              opensNote={hasNote}
              isRepeated={page === state.page && !hasNote}
              onPress={pressed => {
                if (hasNote) setNoted({ kind: 'bookmark', page, button: pressed })
                else marks.toggleBookmark(page)
              }}
            />
          ))}
          {!asText && (
            <TurnButtons
              rightToLeft={state.rightToLeft}
              hasPrevious={before !== undefined}
              hasNext={after !== undefined}
              near={near}
              onTurn={step => change(turnPage(step))}
            />
          )}
          <WayOn
            ref={wayOn}
            issue={issue}
            returnPage={isNarrow ? back : null}
            previous={shown.includes(1) ? issue.previous : null}
            next={showsEnd ? issue.next : null}
            isEndOfTitle={showsEnd && issue.next === null}
            rightToLeft={state.rightToLeft}
            strip={isNarrow && strip}
            onShrink={isEnlarged(state) && !asText ? () => {
              change(endZoom())
              focusPages()
            } : null}
            onGoBack={() => change(goBack())}
            onOpenIssue={onOpenIssue}
            onOpenTitle={onOpenTitle}
          />
          <PlaceNotSaved isLost={isPlaceLost} />
          <BottomBar>
            {!isNarrow && pageCount > 1 && (
              <BackPlace>
                {back !== null && <BackOffer to={`page ${back}`} onGoBack={() => change(goBack())} />}
              </BackPlace>
            )}
            <PageChooser
              page={state.page}
              pageCount={pageCount}
              spreads={spreadsOf(state)}
              shown={name}
              rightToLeft={state.rightToLeft}
              onChoose={page => change(goToPage(page))}
              onDone={focusPages}
            />
            {!isNarrow && strip}
          </BottomBar>
        </ReaderControls>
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
            search={{
              label: 'Search this issue',
              run: () => {
                closeBar()
                onSearch(searchable(marked.text))
                panel.openSearch()
              },
            }}
            onNote={() => setNoted(highlight ? { kind: 'highlight', mark: highlight } : { kind: 'words', passage: marked })}
            onRemove={highlight ? () => {
              closeBar()
              marks.remove(highlight)
            } : undefined}
          />
        )}
      </Pages>
      {panel.tab && (
        <IssuePanel
          ref={panelElement}
          tab={panel.tab}
          issue={issue}
          pageCount={pageCount}
          rightToLeft={state.rightToLeft}
          spreads={showsTwoPages(state) ? spreadsOf(state) : null}
          hasText={hasText}
          marks={marks}
          query={searched}
          shown={shown}
          chosenPage={chosenPage}
          onSwitchTab={panel.show}
          onSearch={onSearch}
          onChoose={chooseInPanel}
          onChooseFind={chooseFind}
          onNextFind={pagesWithFinds.length === 0 ? null : () => {
            steps.step(1)
            panel.leadToPages(false)
          }}
          onChooseMark={(mark, byPointer) => chooseInPanel(mark.page, byPointer, isHighlight(mark) ? mark.publicId : null)}
          onWriteNote={mark => setNoted(
            isHighlight(mark) ? { kind: 'highlight', mark } : { kind: 'bookmark', page: mark.page },
          )}
          onLoseFocus={panel.focus}
          onClose={panel.close}
        />
      )}
      {noted && (
        <NoteDialog
          title={`Page ${pageOf(noted)}`}
          note={markOf(noted)?.note ?? ''}
          passage={passageOf(noted)}
          overPages
          draftKey={noteKey(issue.publicId, noted)}
          remove={notedBookmark && {
            label: 'Remove the bookmark',
            run: () => marks.remove(notedBookmark),
          }}
          unexplained={noted.kind === 'words' ? NOT_HIGHLIGHTED : undefined}
          save={note => saveNote(noted, note)}
          onClose={() => setNoted(null)}
          restoreFocus={() => panel.focusBehindNote(
            markOf(noted)?.publicId,
            noted.kind === 'bookmark' ? noted.button : barButtons.current?.querySelector(NOTE_BUTTON),
          )}
        />
      )}
    </Reader>
  )
}
