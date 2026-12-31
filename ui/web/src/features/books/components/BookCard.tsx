import { VideoContextActions } from '@/features/catalog/components/VideoActionMenu'
import { useSelectionStore } from '@/features/catalog/stores/selection-store'
import { PrintedCover } from '@/features/reader/components/PrintedCover'
import { ReadMark } from '@/features/reader/components/ReadMark'
import { Card, CardLine, CardLink, CardText, CoverButton, CoverLink, NamesLine } from '@/shared/components/media-cards'
import { useOpenByKey } from '@/shared/hooks/use-open-by-key'
import { ContentText, ContentTextList } from '@/shared/typography'
import type { Book } from '../api/types'
import { useBookActions } from '../hooks/use-book-actions'
import { bookRoute, readBookRoute } from '../lib/book-routes'
import { bookProblem, isRead, progressText } from '../lib/book-state'
import { bookFullName, numberText } from '../lib/book-text'

/** What stands below the title: who wrote the book, or where it belongs on the page of its author or series. */
type BookCardLine = 'authors' | 'series' | 'number'

function Line({ book, shows }: { book: Book; shows: BookCardLine }) {
  const { authors, series } = book
  const number = numberText(book)

  if (shows === 'authors') {
    return authors.length > 0 && <NamesLine><ContentTextList names={authors} textRole="caption" /></NamesLine>
  }
  if (shows === 'number') return number && <NamesLine>{number}</NamesLine>

  return series && (
    <NamesLine>
      <ContentText text={series} textRole="caption" />
      {number && `, ${number.toLowerCase()}`}
    </NamesLine>
  )
}

interface BookCardProps {
  book: Book
  shows?: BookCardLine
}

/** A book among others: a click previews it, Enter opens its page. */
export function BookCard({ book, shows = 'authors' }: BookCardProps) {
  const { publicId, title, language } = book
  const openByKey = useOpenByKey(bookRoute(publicId))
  const actions = useBookActions(book)
  const select = useSelectionStore(state => state.select)
  const selected = useSelectionStore(state => state.selectedType === 'book' && state.selectedId === publicId)
  const problem = bookProblem(book.state)
  const progress = progressText(book)

  return (
    <VideoContextActions actions={actions}>
      <Card data-selected={selected} aria-label={bookFullName(book)}>
        <CoverButton
          type="button"
          aria-label={`Preview ${bookFullName(book)}`}
          aria-pressed={selected}
          onClick={() => select(publicId, 'book')}
          onKeyDown={openByKey}
        >
          <PrintedCover source={book.coverUrl} />
        </CoverButton>
        <CardText>
          <CardLink to={bookRoute(publicId)}>
            <ContentText text={title} language={language} textRole="body-sm" />
          </CardLink>
          <Line book={book} shows={shows} />
          {problem && <CardLine>{problem}</CardLine>}
          {isRead(book) && <ReadMark />}
          {progress && <CardLine>{progress}</CardLine>}
        </CardText>
      </Card>
    </VideoContextActions>
  )
}

/** An unfinished book under Continue Reading, where a click goes on reading. */
export function ContinueBookCard({ book }: { book: Book }) {
  const actions = useBookActions(book)
  const route = readBookRoute(book.publicId)

  return (
    <VideoContextActions actions={actions}>
      <Card aria-label={bookFullName(book)}>
        <CoverLink to={route} aria-label={`Continue ${bookFullName(book)}`}>
          <PrintedCover source={book.coverUrl} />
        </CoverLink>
        <CardText>
          <CardLink to={route}>
            <ContentText text={book.title} language={book.language} textRole="body-sm" />
          </CardLink>
          <Line book={book} shows="authors" />
          <CardLine>{progressText(book)}</CardLine>
        </CardText>
      </Card>
    </VideoContextActions>
  )
}
