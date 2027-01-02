import { paperSample } from '@/features/reader/components/PaperSample'
import { Options, Steps, ViewPanel, type PanelEntry } from '@/features/reader/components/ViewPanel'
import { PAGE_LAYOUTS } from '@/features/reader/lib/page-layouts'
import { PAPERS } from '@/features/reader/lib/paper'
import { DEFAULT_LOOK, nextSize, type BookLook } from '../../stores/book-look-store'

const MARGINS: { value: BookLook['margins']; name: string }[] = [
  { value: 'narrow', name: 'Narrow' },
  { value: 'normal', name: 'Normal' },
  { value: 'wide', name: 'Wide' },
]

const LINES: { value: BookLook['lines']; name: string }[] = [
  { value: 'printed', name: 'As printed' },
  { value: 'wide', name: 'Wide' },
  { value: 'wider', name: 'Wider' },
]

/** What the text is set in: the fonts and colors of the publisher, or simple text in one of these faces. */
const TYPEFACES: { value: 'printed' | BookLook['typeface']; name: string }[] = [
  { value: 'printed', name: 'As printed' },
  { value: 'sans', name: 'Sans-serif' },
  { value: 'serif', name: 'Serif' },
  { value: 'readable', name: 'Easy to read' },
]

interface BookViewPanelProps {
  look: BookLook
  /** Whether the publisher laid out every page, which leaves nothing to choose about the text. */
  isFixed: boolean
  entries: readonly PanelEntry[]
  onChoose: (choice: Partial<BookLook>) => void
  onDone: () => void
}

/** How the pages stand, how the text looks and on what paper. */
export function BookViewPanel({ look, isFixed, entries, onChoose, onDone }: BookViewPanelProps) {
  const sizes = [
    { name: 'Larger', size: nextSize(look.size, 1) },
    { name: 'Smaller', size: nextSize(look.size, -1) },
    { name: 'Back to 100\u00a0%', size: DEFAULT_LOOK.size },
  ]

  return (
    <ViewPanel entries={entries} onDone={onDone}>
      <Options label="Pages" value={look.pages} choices={PAGE_LAYOUTS} onChoose={pages => onChoose({ pages })} />
      {!isFixed && (
        <>
          <Steps
            label={`Text size, ${look.size}\u00a0%`}
            steps={sizes.map(({ name, size }) => ({
              name,
              disabled: size === look.size,
              press: () => onChoose({ size }),
            }))}
          />
          <Options
            label="Typeface"
            value={look.simple ? look.typeface : 'printed'}
            choices={TYPEFACES}
            onChoose={face => onChoose(face === 'printed' ? { simple: false } : { simple: true, typeface: face })}
          />
          <Options label="Margins" value={look.margins} choices={MARGINS} onChoose={margins => onChoose({ margins })} />
          <Options label="Lines" value={look.lines} choices={LINES} onChoose={lines => onChoose({ lines })} />
        </>
      )}
      <Options
        label="Paper"
        value={look.paper}
        choices={PAPERS}
        sampleOf={paperSample}
        onChoose={paper => onChoose({ paper })}
      />
    </ViewPanel>
  )
}
