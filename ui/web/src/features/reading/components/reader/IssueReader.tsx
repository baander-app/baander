import { useEffect, useReducer, useRef, type FocusEvent, type PointerEvent } from 'react'
import { ChevronLeft, ChevronRight } from 'lucide-react'
import { VisuallyHidden } from 'radix-ui'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import type { IssueDetail } from '../../api/types'
import { issueFullName } from '../../lib/issue-label'
import { PAGE_WIDTHS } from '../../services/reader-api'
import { usePagePictures } from '../../services/use-page-pictures'
import { usePositionReports } from '../../services/use-position-reports'
import { PageChooser } from './PageChooser'
import { spreadName } from './page-spreads'
import { PageStage } from './PageStage'
import {
  goToPage,
  openReader,
  placeSpread,
  readPage,
  shiftPairs,
  showsTwoPages,
  spreadsAround,
  switchFit,
  turnPage,
  type ReaderChange,
  type ReaderState,
} from './reader-state'
import { ReaderToolbar } from './ReaderToolbar'
import { useFullWindow } from './use-full-window'
import { useReaderKeys } from './use-reader-keys'
import { useRestingControls } from './use-resting-controls'

const Reader = styled.section`
  position: relative;
  height: 100%;
  overflow: hidden;
  outline: none;
  background-color: var(--color-background);

  &[data-full] {
    position: fixed;
    inset: 0;
    z-index: 40;
    height: auto;
  }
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
  min-height: 3rem;
  align-items: center;
  gap: var(--space-sm);
  padding: var(--space-xs) var(--space-md);
  background-color: var(--color-card);
  color: var(--color-card-foreground);
  transition: opacity 120ms ease-out;

  @media (max-width: 767px) { padding: var(--space-xs) var(--space-sm); }
`

const TopBar = styled(Bar)`
  top: 0;
  border-bottom: 1px solid var(--color-border);

  @media (max-width: 767px) { gap: 0; }
`

const BottomBar = styled(Bar)`
  bottom: 0;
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
  onLeave: () => void
}

export function IssueReader({ issue, pageCount, onLeave }: IssueReaderProps) {
  const reader = useRef<HTMLElement>(null)
  const [state, change] = useReducer(applyChange, null, () => (
    openReader({ pageCount, pageSizes: issue.pageSizes, page: issue.reading.page })
  ))
  const { full, setFullWindow } = useFullWindow()
  const { hidden, wake, hide, onControlFocus } = useRestingControls()

  const { before, shown, after } = spreadsAround(state)
  const name = spreadName(shown, pageCount)
  const pictures = usePagePictures(issue.publicId, {
    pages: shown,
    pageCount,
    forward: state.forward,
    large: needsLargePictures(state, shown),
  })
  const stoodAt = readPage(state)
  usePositionReports(issue.publicId, state.turned || stoodAt === pageCount ? stoodAt : null)

  const switchFull = () => setFullWindow(!full)
  useReaderKeys({
    change,
    onFullScreen: switchFull,
    onEscape: () => { if (full) setFullWindow(false); else onLeave() },
  })

  const focusPages = () => reader.current?.focus({ preventScroll: true })
  useEffect(() => reader.current?.focus({ preventScroll: true }), [])

  /** A pointer that used a control leaves the focus to the pages, so that Space reads on. */
  const releaseControl = (event: PointerEvent) => {
    if (!(event.target instanceof HTMLInputElement)) focusPages()
  }
  const loseControlFocus = (event: FocusEvent) => {
    if (!event.currentTarget.contains(event.relatedTarget)) onControlFocus(false)
  }

  return (
    <Reader
      ref={reader}
      tabIndex={-1}
      aria-label={issueFullName(issue)}
      data-full={full || undefined}
      data-rested={hidden || undefined}
      onPointerMove={event => { if (event.pointerType === 'mouse') wake() }}
    >
      <PageStage
        issueId={issue.publicId}
        coverUrl={issue.coverUrl}
        state={state}
        change={change}
        pictures={pictures}
        hasText={issue.hasText}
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
            fit={state.fit}
            twoPages={showsTwoPages(state)}
            shifted={state.shifted}
            full={full}
            onBack={onLeave}
            onSwitchFit={() => change(switchFit())}
            onShiftPairs={() => change(shiftPairs())}
            onSwitchFull={switchFull}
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
    </Reader>
  )
}
