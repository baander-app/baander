import type { Ref } from 'react'
import styled from 'styled-components'
import { MarkList } from '@/features/reader/components/MarkList'
import { PanelFrame } from '@/features/reader/components/PanelFrame'
import { marksAsText } from '@/features/reader/lib/marks-as-text'
import { PageMessage } from '@/shared/components/page-layout'
import type { useBookMarks } from '../../api/marks'
import type { BookDetail, BookMark, BookPlace } from '../../api/types'
import { bookHighlightLabel, bookMarkName, isBookHighlight, NO_BOOK_MARKS_YET, NO_MARKS_IN_PICTURES_YET, placeName } from '../../lib/book-marks'
import { hasWords } from '../../lib/book-text'
import type { BookFinds } from '../../services/use-book-finds'
import { BookContents } from '../BookContents'
import { ChapterPlace } from '../ChapterPlace'
import { BookmarkPlace } from './BookmarkPlace'
import { BookSearch } from './BookSearch'

export type BookTab = 'contents' | 'bookmarks' | 'search'

const Edge = styled.div`
  padding: var(--space-md);
`

interface BookPanelProps {
  ref: Ref<HTMLElement>
  tab: BookTab
  book: BookDetail
  /** The address of the prepared files. */
  files: string
  /** The index of the chapter in sight. */
  chapter: number | null
  marks: ReturnType<typeof useBookMarks>
  query: string
  found: BookFinds
  /** Whether a place is on the pages in sight. */
  isShown: (place: BookPlace) => boolean
  /** The index of the find that somebody has stepped to, in the list of the search. */
  chosenFind: number | null
  onSwitchTab: (tab: BookTab) => void
  onSearch: (query: string) => void
  /** @param byPointer whether a pointer chose the place, which leaves the focus to the pages */
  onChoose: (place: BookPlace, byPointer: boolean) => void
  /** @param index that of the find */
  onChooseFind: (index: number, byPointer: boolean) => void
  /** Leads to the next find, or null while there is none. */
  onNextFind: (() => void) | null
  onWriteNote: (mark: BookMark) => void
  onRemoveMark: (mark: BookMark) => void
  onLoseFocus: () => void
  onClose: () => void
}

/** The lists that lead to a place in the book. */
export function BookPanel({
  ref,
  tab,
  book,
  files,
  chapter,
  marks,
  query,
  found,
  isShown,
  chosenFind,
  onSwitchTab,
  onSearch,
  onChoose,
  onChooseFind,
  onNextFind,
  onWriteNote,
  onRemoveMark,
  onLoseFocus,
  onClose,
}: BookPanelProps) {
  const hasText = hasWords(book)
  const contents = book.chapters.length === 0
    ? <Edge><PageMessage>This book has no list of its chapters.</PageMessage></Edge>
    : (
      <BookContents
        book={book}
        current={chapter}
        onChoose={({ place }, byPointer) => { if (place) onChoose(place, byPointer) }}
      />
    )
  const bookmarks = (
    <MarkList
      {...marks}
      remove={onRemoveMark}
      emptyText={hasText ? NO_BOOK_MARKS_YET : NO_MARKS_IN_PICTURES_YET}
      asText={() => marksAsText(book.title, marks.marks.map(mark => ({ ...mark, place: placeName(mark) })))}
      namesOf={mark => ({
        place: isBookHighlight(mark) || mark.note !== null
          ? <ChapterPlace at={mark} language={book.language} />
          : <BookmarkPlace mark={mark} files={files} language={book.language} />,
        name: bookMarkName(mark),
        label: isBookHighlight(mark) ? bookHighlightLabel(mark) : undefined,
      })}
      isShown={({ section, start }) => isShown({ section, character: start })}
      onChoose={({ section, start }, byPointer) => onChoose({ section, character: start }, byPointer)}
      onWriteNote={onWriteNote}
      onLoseFocus={onLoseFocus}
    />
  )
  const search = (
    <BookSearch
      query={query}
      found={found}
      language={book.language}
      isShown={isShown}
      chosen={chosenFind}
      onSearch={onSearch}
      onChoose={onChooseFind}
      onNext={onNextFind}
    />
  )

  return (
    <PanelFrame<BookTab>
      ref={ref}
      label="Contents, bookmarks and search"
      tabsLabel="Find a place"
      tab={tab}
      lists={[
        { tab: 'contents', name: 'Contents', content: contents },
        { tab: 'bookmarks', name: 'Bookmarks', content: bookmarks },
        ...(hasText ? [{ tab: 'search' as const, name: 'Search', content: search }] : []),
      ]}
      onSwitchTab={onSwitchTab}
      onClose={onClose}
    />
  )
}
