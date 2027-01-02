import {
  useCallback,
  useEffect,
  useEffectEvent,
  useMemo,
  useReducer,
  useRef,
  useState,
  type PointerEvent,
} from 'react'
import { flushSync } from 'react-dom'
import { toast } from 'sonner'
import styled from 'styled-components'
import { SpokenText } from '@/features/reader/components/Announcement'
import { FindStrip } from '@/features/reader/components/FindStrip'
import { HighlightBar } from '@/features/reader/components/HighlightBar'
import { NoteDialog } from '@/features/reader/components/NoteDialog'
import { NoteOffer } from '@/features/reader/components/NoteOffer'
import { BottomBar, Pages, Reader, ringOnPaper, TopBar } from '@/features/reader/components/reader-frame'
import { PlaceNotSaved } from '@/features/reader/components/PlaceNotSaved'
import { ReaderControls } from '@/features/reader/components/ReaderControls'
import { RibbonControl } from '@/features/reader/components/RibbonControl'
import { TurnButtons } from '@/features/reader/components/TurnButtons'
import { useFindSteps } from '@/features/reader/hooks/use-find-steps'
import { useFocusByTab } from '@/features/reader/hooks/use-focus-by-tab'
import { useNoticeRoom } from '@/features/reader/hooks/use-notice-room'
import { usePanel } from '@/features/reader/hooks/use-panel'
import { useRestingControls } from '@/features/reader/hooks/use-resting-controls'
import { useSize } from '@/features/reader/hooks/use-size'
import { useSpoken } from '@/features/reader/hooks/use-spoken'
import { useTimeInSight } from '@/features/reader/hooks/use-time-in-sight'
import { copyWords } from '@/features/reader/lib/copy-text'
import type { Area } from '@/features/reader/lib/geometry'
import { markRefusal, NOT_HIGHLIGHTED, NOTE_BUTTON, noteLabel } from '@/features/reader/lib/mark-notices'
import type { HighlightColor } from '@/features/reader/lib/marks'
import { searchable } from '@/features/reader/lib/search-words'
import { ONE_ROW_FROM, WIDE_READER } from '@/features/reader/lib/thresholds'
import { useOpenReader } from '@/features/reader/stores/open-reader-store'
import { Button } from '@/shared/components/ui/button'
import { useImageBlob } from '@/shared/hooks/use-image-blob'
import { textRole, touchSize } from '@/shared/theme'
import type { BookEvent, BookEventOf, EnlargedPart, Target } from '../../../../../../book-view/src/index.ts'
import { useBookMarks } from '../../api/marks'
import type { BookDetail, BookMark, BookPlace } from '../../api/types'
import { useBookMarkActions } from '../../hooks/use-book-marks'
import { isBookHighlight, placeName, type BookPassage, type NamedPlace } from '../../lib/book-marks'
import { isPlaceToRead, isReadAt } from '../../lib/book-end'
import { minutesLeft, namedPlace, orderOf } from '../../lib/book-order'
import { pagesInSight, type BookPage } from '../../lib/book-pages'
import { hasWords } from '../../lib/book-text'
import { outsideAddress, type OutsideAddress } from '../../lib/outside-address'
import { holds, isBeginning, isBehind, isSameView, NOTHING_SEEN, readingState } from '../../lib/reading-state'
import { placeOfFind } from '../../lib/book-finds'
import { hasBookChanged } from '../../lib/refusals'
import { useBookFinds } from '../../services/use-book-finds'
import { useBookPosition } from '../../services/use-book-position'
import { useBookView } from '../../services/use-book-view'
import { useNextBook } from '../../services/use-next-book'
import { DEFAULT_LOOK, nextSize, useBookLook, type BookLook } from '../../stores/book-look-store'
import { BookPanel } from './BookPanel'
import { BookPlaceBar } from './BookPlaceBar'
import { BookRibbons } from './BookRibbons'
import { BookToolbar } from './BookToolbar'
import { BookWayOn } from './BookWayOn'
import { NotePanel, type BookNote } from './NotePanel'
import { OutsideLinkDialog } from './OutsideLinkDialog'
import { useBookKeys } from './use-book-keys'
import { useLostSections } from './use-lost-sections'
import { useMissingPictures } from './use-missing-pictures'

/** The most characters of a highlight that the server takes. */
const MAX_PASSAGE_LENGTH = 4000

/** Between the words and the lower bar, in px. */
const ABOVE_BAR = 8

/** The turn buttons stand in the margins of the text, and the lower bar has two rows in narrow pages. */
const BookFrame = styled(Reader)`
  --turn-inset: var(--space-xs);

  &[data-narrow] {
    --lower-bar: calc(4rem + 1px);

    @media (pointer: coarse) { --lower-bar: calc(5.5rem + 1px); }
  }
`

/** The layers of the engine stay below the controls. */
const Stage = styled.div`
  position: absolute;
  inset: 0;
  isolation: isolate;
  outline: none;
`

/** Stands over what is enlarged, and below the bars, which rest then. */
const Shrink = styled(Button)`
  position: absolute;
  bottom: var(--space-md);
  left: 50%;
  transform: translateX(-50%);
  border-color: var(--color-border);
  background-color: var(--color-card);
  color: var(--color-card-foreground);

  ${ringOnPaper}

  &:active:not(:has([aria-haspopup])) { transform: translateX(-50%); }

  @media (pointer: coarse) { min-height: 2.75rem; }
`

/** Stands on the blank sheet of what is missing. */
const TryAgain = styled(Button)`
  ${ringOnPaper}
  ${touchSize}
`

const Failure = styled.div`
  position: absolute;
  inset: 0;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: var(--space-md);
  padding: var(--space-lg);
  pointer-events: none;

  > * { pointer-events: auto; }
`

const Reason = styled.p`
  ${textRole('body')}
  margin: 0;
  padding: var(--space-md);
  border-radius: var(--radius-lg);
  background-color: var(--color-card);
  color: var(--color-destructive);
`

type Selected = NonNullable<BookEventOf<'selection'>['selected']>

/** What the open note belongs to. For words that are not highlighted yet it makes the highlight. */
type Noted =
  /** With the button that a key pressed, which gets the focus back. */
  | { kind: 'mark'; mark: BookMark; button?: HTMLElement | null }
  | { kind: 'words'; passage: BookPassage; at: NamedPlace }

function ribbonLabel({ isLeft, bookmarks, annotated }: BookPage, isPair: boolean): string {
  const page = isPair ? `the ${isLeft ? 'left' : 'right'} page` : 'this page'
  if (annotated) return `Edit the note of ${page}`

  return bookmarks.length > 0 ? `Remove the bookmark of ${page}` : `Bookmark ${page}`
}

/** What is marked now: selected words, or a highlight that was pressed. */
interface Marked {
  text: string
  box: Area
  mark: BookMark | null
}

interface BookReaderProps {
  book: BookDetail
  /** The address of the prepared files. */
  files: string
  /** Asks for the address again, for one that has run out. */
  askForFiles: () => Promise<unknown>
  /** The server counts places in another text of the book by now. */
  onChanged: () => void
  /** Null to open where the member stopped. */
  asked: BookPlace | null
  /** Whether the list of the finds is open from the start. */
  listsFinds: boolean
  /** The words whose finds are marked on the pages. */
  searched: string
  onSearch: (words: string) => void
  full: boolean
  /** Null where full screen would change nothing. */
  onSwitchFull: ((full: boolean) => void) | null
  /** The member read on from where the book opened. */
  onTurn: () => void
  onLeave: () => void
  /** Opens another book in the place of this one. */
  onOpenBook: (bookId: string) => void
  onLeaveForBooks: () => void
}

export function BookReader({
  book,
  files,
  askForFiles,
  onChanged,
  asked,
  listsFinds,
  searched,
  onSearch,
  full,
  onSwitchFull,
  onTurn,
  onLeave,
  onOpenBook,
  onLeaveForBooks,
}: BookReaderProps) {
  const { publicId: bookId, title, language, rightToLeft } = book
  const reader = useRef<HTMLElement>(null)
  const stage = useRef<HTMLDivElement>(null)
  const panelElement = useRef<HTMLElement>(null)
  const barButtons = useRef<HTMLDivElement>(null)
  const lowerBar = useRef<HTMLDivElement>(null)
  const stageSize = useSize(stage)
  const isNarrow = stageSize.width < ONE_ROW_FROM
  const { height: barHeight } = useSize(lowerBar)
  const order = useMemo(() => orderOf(book), [book])
  const { look, chooseLook } = useBookLook()
  const [{ sight, moves, jumps, findRun, isLooking, hasTurned, stoodAt }, read] = useReducer(readingState, NOTHING_SEEN)
  const { hidden, near, mouse, wake, hide, toggle, onControlFocus, pointer } = useRestingControls()
  const [selected, setSelected] = useState<Selected | null>(null)
  const [pressed, setPressed] = useState<{ markId: string; box: Area } | null>(null)
  const [note, setNote] = useState<BookNote | null>(null)
  const [outside, setOutside] = useState<OutsideAddress | null>(null)
  const [enlarged, setEnlarged] = useState<EnlargedPart | null>(null)
  const [noted, setNoted] = useState<Noted | null>(null)
  /** A bookmark that was just set, whose note is offered. */
  const [offered, setOffered] = useState<BookMark | null>(null)
  const { spoken, speak } = useSpoken()
  const coversPages = useSize(reader).width < WIDE_READER
  const marks = useBookMarks(bookId)
  const actions = useBookMarkActions(bookId, { revision: book.revision, onChanged })
  const found = useBookFinds(bookId, searched)
  const steps = useFindSteps({
    query: searched,
    count: found.finds.length,
    isStepping: findRun !== null,
    nextInSight: sight ? found.finds.findIndex(find => !isBehind(sight.start, placeOfFind(find))) : 0,
    onGo: index => {
      read({ type: 'goToFind' })
      go(placeOfFind(found.finds[index]))
      wake()
    },
  })

  /** Only a cover that is a picture has a small one that can stand in for it. */
  const beginsWithPicture = book.sections.find(({ linear }) => linear)?.length === 1
  const { src: cover } = useImageBlob(beginsWithPicture ? book.coverUrl : null)
  const send = useBookView({
    stage,
    book,
    files,
    cover,
    look,
    roomBelow: barHeight + ABOVE_BAR,
    marks: marks.marks,
    finds: found.finds,
    chosenFind: steps.chosen,
    chosen: pressed?.markId ?? null,
    at: asked ?? book.reading.place ?? 'start',
    onEvent: event => hear(event),
  })
  const byTab = useFocusByTab()
  const focusPages = useCallback(() => send({ type: 'focus' }), [send])
  const go = (to: Target) => send({ type: 'go', to })
  const retry = () => send({ type: 'retry' })
  const lost = useLostSections(askForFiles, retry)
  const hearPictures = useMissingPictures(askForFiles, retry, speak)
  const panel = usePanel<BookLook['list']>({
    element: panelElement,
    opensAt: listsFinds ? 'search' : null,
    lastList: look.list,
    keepList: list => chooseLook({ list }),
    coversPages,
    focusPages,
  })

  const isPlaceLost = useBookPosition({ book, stoodAt, onChanged })
  useEffect(() => read({ type: 'endFinds' }), [searched])
  const turned = useEffectEvent(onTurn)
  useEffect(() => { if (hasTurned) turned() }, [hasTurned])
  const mayStay = isLooking && enlarged === null && sight !== null && isPlaceToRead(book, sight) && !(panel.tab !== null && coversPages)
  useTimeInSight(mayStay ? moves : null, () => read({ type: 'stay' }))
  // What only a link leads to has no place in the order of reading, and leads on with a turn.
  const isAtEnd = sight?.share.end === 1 && book.sections[sight.end.section - 1]?.linear === true
  const hasBeenRead = sight !== null && isReadAt(book, sight.end)
  const next = useNextBook(book, hasBeenRead)
  useEffect(() => { if (isAtEnd || hasBeenRead) wake() }, [isAtEnd, hasBeenRead, wake])
  useNoticeRoom(isNarrow ? '6.5rem' : '4rem')
  useEffect(() => focusPages(), [focusPages])

  const isShown = (place: BookPlace) => sight?.pages.some(page => holds(page, place)) ?? false
  const isOfferOver = offered !== null && !isShown({ section: offered.section, character: offered.start })
  if (isOfferOver) setOffered(null)
  const pages = sight ? pagesInSight(sight, marks.marks, stageSize.width) : []
  useOpenReader(hasWords(book) ? 'book' : 'pictureBook', pages.length === 2)
  /** Of two pages the button and the key concern the one that a jump led to, or the first. */
  const barPage = pages.find(({ isHeld }) => isHeld) ?? pages.at(0)
  // A page alone leaves its bookmark to the button in the upper bar, until there is a note to open.
  const ribbons = pages.filter(({ annotated }) => pages.length === 2 || annotated)
  const findsInSight = found.finds.filter(({ section, words }) => (
    words.some(([character]) => isShown({ section, character }))
  )).length
  /** After a jump its target has the name, also where that begins on the second page. */
  const shown = sight && namedPlace(order, sight.held)
  /** The share is that of the last word in sight, as the lower bar has it. */
  const shownName = sight && shown ? placeName({ ...shown, progress: sight.share.end }) : ''
  const isFixed = book.sections.every(({ linear, size }) => !linear || size !== null)

  function markedNow(): Marked | null {
    if (selected) return selected.settled ? { text: selected.text, box: selected.box, mark: null } : null
    const mark = marks.marks.find(({ publicId }) => publicId === pressed?.markId)

    return pressed && mark && isBookHighlight(mark) ? { text: mark.text, box: pressed.box, mark } : null
  }
  const marked = markedNow()

  function onLink({ to }: BookEventOf<'link'>) {
    if (!('address' in to)) return go(to)
    const address = outsideAddress(to.address)
    if (address) setOutside(address)
    else toast('This link leads to nothing that a browser opens.')
  }

  function onTap({ zone, hand }: BookEventOf<'tap'>) {
    if (note) return setNote(null)
    if (pressed) return setPressed(null)
    if (hand !== 'finger') return
    const isOnward = (zone === 'right') !== rightToLeft
    const hasPageThere = isOnward ? !isAtEnd : sight !== null && sight.share.start > 0
    if (zone === 'middle' || look.pages === 'scroll' || !hasPageThere) {
      toggle()
      return
    }
    send({ type: 'turn', by: isOnward ? 1 : -1 })
  }

  function hear(event: BookEvent) {
    switch (event.type) {
      case 'place':
        read({ type: 'see', sight: event, opensWhereRead: asked === null })
        if (isSameView(event, sight)) return
        setPressed(null)
        setNote(null)
        if (event.by !== 'layout') lost.forget()
        return
      case 'edge':
        if (event.side === 'end') wake()
        return
      case 'tap': return onTap(event)
      case 'selection':
        setSelected(event.selected)
        if (event.selected) {
          setPressed(null)
          setNote(null)
        }
        return
      case 'cursor':
        // The first words of a page can lie under the upper bar.
        hide()
        speak(event.selected === 0
          ? event.word
          : `${event.word}, ${event.selected} ${event.selected === 1 ? 'word' : 'words'} selected`)
        return
      case 'mark':
        setNote(null)
        flushSync(() => setPressed({ markId: event.mark, box: event.box }))
        if (event.hand === 'keys') focusBar()
        return
      case 'note':
        setPressed(null)
        setNote(event)
        return
      case 'link':
        setNote(null)
        return onLink(event)
      case 'enlarged':
        setEnlarged(event.part)
        if (!event.part) return
        setPressed(null)
        setNote(null)
        speak(`The ${event.part} is enlarged`)
        return
      case 'section': return lost.hear(event)
      case 'pictures': return hearPictures(event)
    }
  }

  function focusBar() {
    barButtons.current?.querySelector<HTMLElement>('button:not(:disabled)')?.focus()
  }
  const asksForBar = selected?.settled === true && selected.asked
  useEffect(() => { if (asksForBar) focusBar() }, [asksForBar])

  /** A press on the pages comes from the engine, which knows what it meant. */
  const leaveNote = ({ target }: PointerEvent) => {
    const isElsewhere = target instanceof Element
      && !stage.current?.contains(target)
      && !target.closest('[data-note]')
    if (note && isElsewhere) setNote(null)
  }

  const chooseInPanel = (place: BookPlace, byPointer: boolean) => {
    go(place)
    panel.leadToPages(byPointer)
  }

  const chooseFind = (index: number, byPointer: boolean) => {
    steps.choose(index)
    panel.leadToPages(byPointer)
  }
  const strip = found.finds.length > 0 && (
    <FindStrip
      {...steps}
      text={steps.chosen === null
        ? `${found.total.toLocaleString()} ${found.total === 1 ? 'find' : 'finds'}`
        : `${steps.chosen + 1} of ${found.total.toLocaleString()}`}
      onEnd={() => {
        onSearch('')
        focusPages()
      }}
    />
  )

  /** The engine has the same key for it as the pages have. */
  const shrink = () => {
    send({ type: 'key', key: 'Escape', shift: false })
    focusPages()
  }

  const back = jumps.at(-1)
  const goBack = () => {
    if (!back) return
    read({ type: 'goBack' })
    go(back.held)
  }
  const toggleBookmark = (page = barPage) => {
    if (!page || !sight) return
    const place = page.isHeld ? sight.held : page.start
    if (page.bookmarks.length > 0) actions.remove(page.bookmarks)
    else actions.addBookmark(place, namedPlace(order, place), setOffered)
  }

  const closeBar = () => {
    if (selected) send({ type: 'select', passage: null })
    setPressed(null)
    focusPages()
  }
  const wordsOf = ({ section, start, end, text }: Selected) => ({
    passage: { section, start, end, text },
    at: namedPlace(order, { section, character: start }),
  })
  const pressColor = (color: HighlightColor) => {
    closeBar()
    if (marked?.mark) {
      if (color !== marked.mark.color) actions.recolor(marked.mark.publicId, color)
    } else if (selected) {
      const { passage, at } = wordsOf(selected)
      actions.highlight(passage, at, color)
        .then(() => speak(`Highlighted in ${color}`))
        .catch((error: unknown) => {
          if (hasBookChanged(error)) return onChanged()
          toast.error(markRefusal(error, NOT_HIGHLIGHTED))
          send({ type: 'select', passage })
        })
    }
  }
  const saveNote = async (target: Noted, text: string) => {
    if (target.kind === 'mark') await actions.saveNote(target.mark.publicId, text)
    else {
      await actions.highlight(target.passage, target.at, 'yellow', text)
      send({ type: 'select', passage: null })
    }
  }

  useBookKeys({
    stage,
    onPagesKey: (key, shift) => send({ type: 'key', key, shift }),
    onEscape: () => {
      if (enlarged) shrink()
      else if (note) {
        setNote(null)
        focusPages()
      } else if (marked) closeBar()
      else if (panel.tab) panel.close()
      else if (found.finds.length > 0) onSearch('')
      else if (full) onSwitchFull?.(false)
      else onLeave()
    },
    onFullScreen: () => onSwitchFull?.(!full),
    onBookmark: () => toggleBookmark(),
    onSwitchLists: () => panel.switchLists(true),
    onSearch: hasWords(book) ? panel.openSearch : null,
    onFindStep: found.finds.length > 0 ? steps.step : null,
    onGoBack: goBack,
    onSize: step => {
      if (!isFixed) chooseLook({ size: step === 0 ? DEFAULT_LOOK.size : nextSize(look.size, step) })
    },
    onCopy: () => {
      if (marked) copyWords(marked.text)

      return marked !== null
    },
  })

  // A button that goes with its page takes the focus along without a word.
  useEffect(() => {
    if (document.activeElement !== document.body) return
    onControlFocus(null)
    focusPages()
  }, [sight, onControlFocus, focusPages])

  const offeredOn = offered && !enlarged ? pages.find(({ bookmarks }) => bookmarks.some(({ publicId }) => publicId === offered.publicId)) : undefined

  return (
    <BookFrame
      ref={reader}
      aria-label={title}
      // The bars would lie on what somebody wants to see closely.
      data-rested={hidden || enlarged !== null || undefined}
      data-paper={look.paper}
      data-narrow={isNarrow || undefined}
      data-panel-covers={coversPages || undefined}
      onPointerDown={leaveNote}
    >
      <Pages inert={panel.tab !== null && coversPages} {...pointer}>
        <Stage ref={stage} lang={language ?? undefined} {...byTab} />
        <BookRibbons pages={pages} />
        <SpokenText spoken={{ count: moves, text: shownName + (pages.some(({ bookmarks }) => bookmarks.length > 0) ? ', bookmarked' : '') }} />
        <SpokenText
          spoken={{
            count: moves,
            text: findsInSight === 0 ? '' : `${findsInSight} ${findsInSight === 1 ? 'find' : 'finds'} on these pages`,
          }}
        />
        <SpokenText spoken={spoken} />
        {enlarged && <Shrink variant="secondary" onClick={shrink}>Whole page</Shrink>}
        {lost.isLost && (
          <Failure role="alert">
            <Reason>This part of the book could not be loaded.</Reason>
            <TryAgain
              variant="secondary"
              onClick={() => {
                lost.tryAgain()
                focusPages()
              }}
            >
              Retry
            </TryAgain>
          </Failure>
        )}
        <ReaderControls onWake={wake} onFocusChange={onControlFocus} onDone={focusPages}>
          <TopBar>
            <BookToolbar
              book={book}
              bookmarked={barPage !== undefined && barPage.bookmarks.length > 0}
              look={look}
              isFixed={isFixed}
              full={full}
              panel={panel.tab}
              width={stageSize.width}
              noteOffer={offered && offeredOn && (
                <NoteOffer
                  key={offered.publicId}
                  label={noteLabel(offered)}
                  at={offeredOn.ribbonAt}
                  isLeft={offeredOn.isLeft}
                  onPress={() => {
                    setOffered(null)
                    setNoted({ kind: 'mark', mark: offered })
                  }}
                  onEnd={() => setOffered(null)}
                />
              )}
              onBack={onLeave}
              onBookmark={() => toggleBookmark()}
              onSwitchSearch={panel.switchSearch}
              onSwitchLists={panel.switchLists}
              onChooseLook={chooseLook}
              onSwitchFull={onSwitchFull && (() => onSwitchFull(!full))}
              onFocusPages={focusPages}
            />
          </TopBar>
          {ribbons.map(page => (
            <RibbonControl
              key={page.ribbonAt.x}
              at={page.ribbonAt}
              isLeft={page.isLeft}
              mouse={mouse}
              label={ribbonLabel(page, pages.length === 2)}
              on={page.bookmarks.length > 0}
              opensNote={page.annotated !== undefined}
              isRepeated={page === barPage && !page.annotated}
              onPress={button => {
                if (page.annotated) setNoted({ kind: 'mark', mark: page.annotated, button })
                else toggleBookmark(page)
              }}
            />
          ))}
          <TurnButtons
            rightToLeft={rightToLeft}
            hasPrevious={sight !== null && sight.share.start > 0}
            hasNext={sight !== null && !isAtEnd}
            near={enlarged ? null : near}
            onTurn={by => send({ type: 'turn', by })}
          />
          <PlaceNotSaved isLost={isPlaceLost} />
          <BottomBar ref={lowerBar}>
            {sight && shown && (
              <BookPlaceBar
                sight={sight}
                shown={shown}
                back={back ? { ...namedPlace(order, back.held), progress: back.share.end, isBeginning: isBeginning(back) } : null}
                strip={strip}
                wayOn={hasBeenRead && next !== undefined && (
                  <BookWayOn {...{ next, rightToLeft, onOpenBook, onLeaveForBooks }} />
                )}
                isNarrow={isNarrow}
                language={language}
                minutes={hasWords(book) ? minutesLeft(book, order, sight.chapter, sight.share.end) : null}
                rightToLeft={rightToLeft}
                placeAt={share => namedPlace(order, order.placeAt(share))}
                onGo={share => go({ share })}
                onGoBack={goBack}
              />
            )}
          </BottomBar>
        </ReaderControls>
        {marked && (
          <HighlightBar
            ref={barButtons}
            around={marked.box}
            stage={stageSize}
            color={marked.mark?.color ?? null}
            note={marked.mark?.note ?? null}
            noteLabel={marked.mark ? noteLabel(marked.mark) : 'Note'}
            problem={[...marked.text].length > MAX_PASSAGE_LENGTH
              ? 'A highlight has at most 4,000 characters. Select less.'
              : null}
            onCopy={() => copyWords(marked.text)}
            onColor={pressColor}
            search={{
              label: 'Search this book',
              run: () => {
                closeBar()
                onSearch(searchable(marked.text))
                panel.openSearch()
              },
            }}
            onNote={() => {
              if (marked.mark) setNoted({ kind: 'mark', mark: marked.mark })
              else if (selected) setNoted({ kind: 'words', ...wordsOf(selected) })
            }}
            onRemove={marked.mark ? () => {
              closeBar()
              actions.remove([marked.mark!])
            } : undefined}
          />
        )}
        {note && (
          <NotePanel
            note={note}
            language={language}
            stage={stageSize}
            onGo={() => {
              setNote(null)
              go(note.to)
              focusPages()
            }}
            onClose={() => setNote(null)}
            onDone={focusPages}
          />
        )}
      </Pages>
      {panel.tab && (
        <BookPanel
          ref={panelElement}
          tab={panel.tab}
          book={book}
          files={files}
          chapter={sight?.chapter ?? null}
          marks={marks}
          query={searched}
          found={found}
          isShown={isShown}
          chosenFind={steps.chosen}
          onSwitchTab={panel.show}
          onSearch={onSearch}
          onChoose={chooseInPanel}
          onChooseFind={chooseFind}
          onNextFind={found.finds.length === 0 ? null : () => {
            steps.step(1)
            panel.leadToPages(false)
          }}
          onWriteNote={mark => setNoted({ kind: 'mark', mark })}
          onRemoveMark={mark => actions.remove([mark])}
          onLoseFocus={panel.focus}
          onClose={panel.close}
        />
      )}
      {noted && (
        <NoteDialog
          title={placeName(noted.kind === 'mark' ? noted.mark : noted.at)}
          note={noted.kind === 'mark' ? noted.mark.note ?? '' : ''}
          passage={noted.kind === 'mark' ? noted.mark.text : noted.passage.text}
          overPages
          draftKey={noted.kind === 'mark' ? noted.mark.publicId : JSON.stringify(noted.passage)}
          remove={noted.kind === 'mark' && noted.mark.kind === 'bookmark' ? {
            label: 'Remove the bookmark',
            run: () => actions.remove([noted.mark]),
          } : undefined}
          unexplained={noted.kind === 'words' ? NOT_HIGHLIGHTED : undefined}
          save={text => saveNote(noted, text)}
          onClose={() => setNoted(null)}
          restoreFocus={() => panel.focusBehindNote(
            noted.kind === 'mark' ? noted.mark.publicId : undefined,
            (noted.kind === 'mark' ? noted.button : null) ?? barButtons.current?.querySelector(NOTE_BUTTON),
          )}
        />
      )}
      {outside && <OutsideLinkDialog address={outside} onClose={() => setOutside(null)} restoreFocus={focusPages} />}
    </BookFrame>
  )
}
