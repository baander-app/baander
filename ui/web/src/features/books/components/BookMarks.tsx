import { Navigate } from 'react-router-dom'
import styled from 'styled-components'
import { MarkRow } from '@/features/reader/components/MarkRow'
import { MarksOfMember, type MarkNoteProps } from '@/features/reader/components/MarksOfMember'
import { NoteDialog } from '@/features/reader/components/NoteDialog'
import { NoteLines } from '@/features/reader/components/NoteLines'
import { PrintedCover } from '@/features/reader/components/PrintedCover'
import { usePageParam } from '@/shared/hooks/use-page-param'
import { useAllBookMarks } from '../api/marks'
import type { MarkInBook } from '../api/types'
import { useBookMarkActions } from '../hooks/use-book-marks'
import { bookHighlightLabel, bookMarkName, isBookHighlight, NO_BOOK_MARKS_YET, placeName } from '../lib/book-marks'
import { bookPlaceRoute } from '../lib/book-routes'
import { ChapterPlace } from './ChapterPlace'

const MARKS_PER_PAGE = 50

const Cover = styled(PrintedCover)`
  border-radius: var(--radius-sm);
`

function BookMarkRow({ mark, onWriteNote }: { mark: MarkInBook; onWriteNote: () => void }) {
  const { section, start, book } = mark
  const { publicId, title, language } = book
  const { remove } = useBookMarkActions(publicId)

  return (
    <MarkRow
      mark={mark}
      name={`${bookMarkName(mark)} of ${title}`}
      route={bookPlaceRoute(publicId, { place: { section, character: start } })}
      label={isBookHighlight(mark) ? `${title}, ${bookHighlightLabel(mark)}` : undefined}
      cover={<Cover source={book.coverUrl} />}
      title={title}
      language={language}
      place={(
        <>
          <ChapterPlace at={mark} language={language} />
          {mark.note === null && mark.words !== null && <NoteLines language={language}>{mark.words}</NoteLines>}
        </>
      )}
      onWriteNote={onWriteNote}
      onRemove={() => remove([mark])}
    />
  )
}

function BookMarkNote({ mark, ...dialog }: MarkNoteProps<MarkInBook>) {
  const { saveNote } = useBookMarkActions(mark.book.publicId)

  return (
    <NoteDialog
      title={placeName(mark)}
      note={mark.note ?? ''}
      passage={mark.text}
      save={text => saveNote(mark.publicId, text)}
      {...dialog}
    />
  )
}

/** The member's bookmarks and highlights in all books. */
export function BookMarks({ query, onEmpty }: { query: string; onEmpty: () => void }) {
  const { page, changePage, beyond } = usePageParam()
  const { meta, ...listed } = useAllBookMarks({
    page,
    limit: MARKS_PER_PAGE,
    ...(query !== '' && { q: query }),
  })
  const outside = beyond(meta)
  if (outside) return <Navigate to={outside} replace />

  return (
    <MarksOfMember
      {...listed}
      meta={meta}
      emptyText={query === '' ? NO_BOOK_MARKS_YET : 'No bookmark or highlight has these words.'}
      onPage={changePage}
      renderRow={(mark, writeNote) => <BookMarkRow mark={mark} onWriteNote={writeNote} />}
      Note={BookMarkNote}
      onEmpty={onEmpty}
    />
  )
}
