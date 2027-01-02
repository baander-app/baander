import type { MouseEvent, ReactNode } from 'react'
import { ArrowLeft, Bookmark, Download, Maximize2, Minimize, PanelRight, Search } from 'lucide-react'
import styled from 'styled-components'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { OPENS_PANEL } from '../hooks/use-panel'
import { BarHasWords } from '../lib/bar-has-words'
import { ALL_WORDS_FROM, FIRST_WORDS_FROM, TOOLBAR_ROOM } from '../lib/thresholds'
import { IconControl } from './IconControl'
import { PlaybackControl } from './PlaybackControl'
import type { PanelEntry } from './ViewPanel'

const Names = styled.div`
  flex: 1;
  min-width: 0;
`

const Title = styled(ContentText)`
  overflow: hidden;
  margin: 0;
  font-weight: 600;
  text-overflow: ellipsis;
  white-space: nowrap;
`

const Caption = styled.p`
  ${textRole('caption')}
  overflow: hidden;
  margin: 0;
  color: var(--color-muted-foreground);
  text-overflow: ellipsis;
  white-space: nowrap;
`

/** A button that stands for something that can be on. */
interface ToggleControl {
  label: string
  on: boolean
}

interface ReaderToolbarProps {
  title: string
  language?: string | null
  /** What stands below the title. */
  caption: ReactNode
  bookmark: ToggleControl & { press: () => void }
  noteOffer: ReactNode
  /** Null where there are no words. */
  search: ToggleControl & { press: () => void } | null
  lists: ToggleControl & { word: string; press: (byKey: boolean) => void }
  /** Null without the permission. */
  download: PanelEntry | null
  full: boolean
  /** Null where full screen would change nothing. */
  onSwitchFull: (() => void) | null
  onBack: () => void
  /** The width of the bar, in px. A short one leaves the download and full screen to the panel View. */
  width: number
  /** The panel View, with the entries that the bar has no room for. */
  renderView: (entries: readonly PanelEntry[]) => ReactNode
}

/** What the upper bar of an open issue or book holds, in one row. */
export function ReaderToolbar({
  title,
  language,
  caption,
  bookmark,
  noteOffer,
  search,
  lists,
  download,
  full,
  onSwitchFull,
  onBack,
  width,
  renderView,
}: ReaderToolbarProps) {
  const isShort = width < TOOLBAR_ROOM
  const hasAllWords = width >= ALL_WORDS_FROM
  const fullScreen = onSwitchFull && { label: full ? 'Leave full screen' : 'Full screen', run: onSwitchFull }

  return (
    <BarHasWords value={width >= FIRST_WORDS_FROM}>
      <IconControl label="Back" shortcut="Esc" onClick={onBack}>
        <ArrowLeft />
      </IconControl>
      <Names>
        <Title element="h1" textRole="body" text={title} language={language} />
        {caption && <Caption>{caption}</Caption>}
      </Names>
      <PlaybackControl />
      <IconControl label={bookmark.label} shortcut="B" on={bookmark.on} onClick={bookmark.press}>
        <Bookmark fill={bookmark.on ? 'currentColor' : 'none'} />
      </IconControl>
      {noteOffer}
      {search && (
        <IconControl
          {...OPENS_PANEL}
          label={search.label}
          word="Search"
          shortcut="Ctrl+F"
          on={search.on}
          aria-expanded={search.on}
          onClick={search.press}
        >
          <Search />
        </IconControl>
      )}
      <IconControl
        {...OPENS_PANEL}
        label={lists.label}
        word={lists.word}
        shortcut="O"
        on={lists.on}
        aria-expanded={lists.on}
        onClick={({ detail }: MouseEvent) => lists.press(detail === 0)}
      >
        <PanelRight />
      </IconControl>
      {renderView(isShort ? [download, fullScreen].filter(entry => entry !== null) : [])}
      {!isShort && download && (
        <IconControl label={download.label} word={hasAllWords ? 'Download' : undefined} disabled={download.disabled} onClick={download.run}>
          <Download />
        </IconControl>
      )}
      {!isShort && fullScreen && (
        <IconControl label={fullScreen.label} word={hasAllWords ? fullScreen.label : undefined} shortcut="F" onClick={fullScreen.run}>
          {full ? <Minimize /> : <Maximize2 />}
        </IconControl>
      )}
    </BarHasWords>
  )
}
