import { DEFAULT_LOOK, nextSize, useBookLook } from '@/features/books/stores/book-look-store'
import { paperSample } from '@/features/reader/components/PaperSample'
import { TextSizeSteps } from '@/features/reader/components/TextSizeSteps'
import { OnOff, Options, ViewPanel, type PanelEntry } from '@/features/reader/components/ViewPanel'
import { PAGE_LAYOUTS } from '@/features/reader/lib/page-layouts'
import { PAPERS } from '@/features/reader/lib/paper'
import type { ReaderView, ReadingDirection } from '../../stores/reader-view-store'
import type { PageFit } from './page-geometry'

const FITS: { value: PageFit; name: string }[] = [
  { value: 'page', name: 'Fit page' },
  { value: 'width', name: 'Fit width' },
]

const DIRECTIONS: { value: ReadingDirection; name: string }[] = [
  { value: 'leftToRight', name: 'Left to right' },
  { value: 'rightToLeft', name: 'Right to left' },
]

/** A page is one picture, so its photos are inverted with the paper. */
const PICTURE_PAPERS = PAPERS.map(paper => paper.value === 'inverted' ? { ...paper, name: 'Inverted, photos too' } : paper)

/** The same size as in the books. */
function TextSize() {
  const { look: { size }, chooseLook } = useBookLook()

  return (
    <TextSizeSteps
      size={size}
      ordinary={DEFAULT_LOOK.size}
      nextSize={nextSize}
      onChoose={chosen => chooseLook({ size: chosen })}
    />
  )
}

interface IssueViewPanelProps {
  isComic: boolean
  view: Pick<ReaderView, 'layout' | 'fit' | 'paper'>
  /** How much larger than the chosen size the page is shown. */
  zoom: number
  twoPages: boolean
  shifted: boolean
  /** Whether the words are read in the place of the pages, or null for an issue that has none. */
  asText: boolean | null
  /** The direction that the open title is read in, or null where it is no choice. */
  rightToLeft: boolean | null
  entries: readonly PanelEntry[]
  onChoose: (choice: Partial<ReaderView>) => void
  onShiftPairs: () => void
  onReadAsText: (asText: boolean) => void
  onChooseDirection: (rightToLeft: boolean) => void
  onDone: () => void
}

/** How the pages stand, which way they go, how large they are and on what paper. */
export function IssueViewPanel({
  isComic,
  view,
  zoom,
  twoPages,
  shifted,
  asText,
  rightToLeft,
  entries,
  onChoose,
  onShiftPairs,
  onReadAsText,
  onChooseDirection,
  onDone,
}: IssueViewPanelProps) {
  const percent = Math.round(zoom * 100)

  return (
    <ViewPanel entries={entries} reads={isComic ? 'comic' : 'magazine'} onDone={onDone}>
      <Options label="Pages" value={view.layout} choices={PAGE_LAYOUTS} onChoose={layout => onChoose({ layout })} />
      {twoPages && <OnOff label="Move pairs by one page" on={shifted} onSwitch={onShiftPairs} />}
      {asText !== null && <OnOff label="Read as text" on={asText} onSwitch={onReadAsText} />}
      {rightToLeft !== null && (
        <Options
          label="Reading direction of this title"
          value={rightToLeft ? 'rightToLeft' : 'leftToRight'}
          choices={DIRECTIONS}
          onChoose={direction => onChooseDirection(direction === 'rightToLeft')}
        />
      )}
      {asText && <TextSize />}
      {/* While a page is enlarged none of them is on, and each leads back. Pages that scroll have one size. */}
      {!asText && view.layout !== 'scroll' && (
        <Options
          label={percent === 100 ? 'Size' : `Size, ${percent}\u00a0%`}
          value={percent === 100 ? view.fit : null}
          choices={FITS}
          onChoose={fit => onChoose({ fit })}
        />
      )}
      <Options
        label="Paper"
        value={view.paper}
        choices={PICTURE_PAPERS}
        sampleOf={paperSample}
        onChoose={paper => onChoose({ paper })}
      />
    </ViewPanel>
  )
}
