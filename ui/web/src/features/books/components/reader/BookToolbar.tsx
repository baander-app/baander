import type { ReactNode } from 'react'
import { ReaderToolbar } from '@/features/reader/components/ReaderToolbar'
import { ContentTextList } from '@/shared/typography'
import { useDownloadBook } from '../../api/hooks'
import type { BookDetail } from '../../api/types'
import type { BookLook } from '../../stores/book-look-store'
import type { BookTab } from './BookPanel'
import { BookViewPanel } from './BookViewPanel'

interface BookToolbarProps {
  book: BookDetail
  /** Whether the page that the button concerns has a bookmark. */
  bookmarked: boolean
  look: BookLook
  isFixed: boolean
  full: boolean
  panel: BookTab | null
  /** Whether the download and full screen have to stand in the panel View. */
  short: boolean
  /** Whether there is room for words in the place of the icons. */
  hasWords: boolean
  noteOffer: ReactNode
  onBack: () => void
  onBookmark: () => void
  onSwitchSearch: () => void
  onSwitchLists: (byKey: boolean) => void
  onChooseLook: (choice: Partial<BookLook>) => void
  onSwitchFull: (() => void) | null
  onFocusPages: () => void
}

export function BookToolbar({
  book,
  bookmarked,
  look,
  isFixed,
  full,
  panel,
  short,
  hasWords,
  noteOffer,
  onBack,
  onBookmark,
  onSwitchSearch,
  onSwitchLists,
  onChooseLook,
  onSwitchFull,
  onFocusPages,
}: BookToolbarProps) {
  const download = useDownloadBook()
  const { title, language, authors, canDownload } = book

  return (
    <ReaderToolbar
      title={title}
      language={language}
      caption={authors.length > 0 && <ContentTextList names={authors} textRole="caption" />}
      bookmark={{
        label: bookmarked ? 'Remove the bookmark' : 'Bookmark this page',
        on: bookmarked,
        press: onBookmark,
      }}
      noteOffer={noteOffer}
      search={{ label: 'Search this book', on: panel === 'search', press: onSwitchSearch }}
      lists={{
        label: 'Contents and bookmarks',
        word: 'Contents',
        on: panel === 'contents' || panel === 'bookmarks',
        press: onSwitchLists,
      }}
      download={canDownload ? {
        label: download.isPending ? 'Downloading the file…' : 'Download the file',
        disabled: download.isPending,
        run: () => download.mutate(book),
      } : null}
      full={full}
      onSwitchFull={onSwitchFull}
      onBack={onBack}
      short={short}
      hasWords={hasWords}
      renderView={entries => (
        <BookViewPanel
          look={look}
          isFixed={isFixed}
          entries={entries}
          onChoose={onChooseLook}
          onDone={onFocusPages}
        />
      )}
    />
  )
}
