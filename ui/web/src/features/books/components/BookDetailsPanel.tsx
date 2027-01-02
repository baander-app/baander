import { useRef, type MouseEvent } from 'react'
import { useMatch } from 'react-router-dom'
import styled from 'styled-components'
import { useIsAdmin } from '@/features/auth/hooks/use-admin-check'
import { FavoriteButton } from '@/features/catalog/components/FavoriteToggle'
import { formatFileSize } from '@/features/library/utils/format'
import { PrintedCover } from '@/features/reader/components/PrintedCover'
import { ReadLink } from '@/features/reader/components/ReadLink'
import { ReadMark } from '@/features/reader/components/ReadMark'
import {
  Actions,
  Administration,
  AdministrationTitle,
  Facts,
  Names,
  Panel,
} from '@/features/spoken-audio/components/details-styles'
import { LabelledLine } from '@/features/spoken-audio/components/LabelledLine'
import { isGone } from '@/shared/api-client/answers'
import { RetryNotice } from '@/shared/components/load-notices'
import { PageMessage, TextLink } from '@/shared/components/page-layout'
import { Button } from '@/shared/components/ui/button'
import { useCorrections } from '@/shared/hooks/use-corrections'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { useAdministeredBook, useBook, useBookLove, useDownloadBook } from '../api/hooks'
import type { BookDetail, BookFile } from '../api/types'
import { readLabel, useReadMarkActions } from '../hooks/use-book-actions'
import { BOOK_CORRECTIONS, type OpenBookCorrection } from '../lib/book-corrections'
import { bookRoute, bookSeriesRoute, readBookRoute } from '../lib/book-routes'
import { bookProblem, isRead, progressText } from '../lib/book-state'
import { numberText } from '../lib/book-text'
import { BookAuthors } from './BookAuthors'
import { BookCorrectionDialog } from './corrections/BookCorrectionDialog'

const Cover = styled(PrintedCover)`
  height: 18rem;
  aspect-ratio: auto;
  border-radius: var(--radius-lg);
`

const Description = styled.div`
  display: grid;
  gap: var(--space-sm);
  min-width: 0;
  overflow-wrap: anywhere;

  > p { margin: 0; }
`

const Files = styled.ul`
  display: grid;
  gap: var(--space-md);
  margin: 0;
  padding: 0;
  list-style: none;
`

const File = styled.li`
  display: grid;
  justify-items: start;
  gap: var(--space-xs);
  min-width: 0;
`

const Path = styled.span`
  ${textRole('mono-sm')}
  min-width: 0;
  overflow-wrap: anywhere;
`

const FileFacts = styled(Facts)`
  margin: 0;
`

/** Why a file is not read, or how long its text is. */
function fileFacts({ size, state, characterCount, available }: BookFile): string {
  const condition = available ? bookProblem(state) : 'Not available'

  return [formatFileSize(size), condition ?? `${characterCount.toLocaleString()} characters`].join(' · ')
}

function AdministrationOf({ book }: { book: BookDetail }) {
  const heading = useRef<HTMLHeadingElement>(null)
  const administered = useAdministeredBook(book.publicId)
  const corrections = useCorrections<OpenBookCorrection>(() => heading.current)
  const files = administered.data?.data.files ?? []

  return (
    <Administration aria-labelledby="book-files">
      <AdministrationTitle id="book-files" ref={heading} tabIndex={-1}>{files.length > 1 ? 'Files' : 'File'}</AdministrationTitle>
      {administered.isLoadingError && <RetryNotice message="The files could not be loaded." retry={administered.refetch} />}
      {administered.isPending && <PageMessage role="status">Loading files…</PageMessage>}
      <Files aria-label="Files">
        {files.map(file => (
          <File key={file.publicId}>
            <Path>{file.path}</Path>
            <FileFacts>{fileFacts(file)}</FileFacts>
            {files.length > 1 && (
              <Button
                variant="outline"
                size="sm"
                aria-label={`Separate file ${file.path}`}
                onClick={({ currentTarget }: MouseEvent<HTMLButtonElement>) => (
                  corrections.start({ kind: 'separate', book, file }, currentTarget)
                )}
              >
                Separate file
              </Button>
            )}
          </File>
        ))}
      </Files>
      <Actions>
        {BOOK_CORRECTIONS.map(({ kind, label }) => (
          <Button
            key={kind}
            variant="outline"
            size="sm"
            onClick={({ currentTarget }: MouseEvent<HTMLButtonElement>) => corrections.start({ kind, book }, currentTarget)}
          >
            {label}
          </Button>
        ))}
      </Actions>
      <BookCorrectionDialog corrections={corrections} />
    </Administration>
  )
}

function BookDetails({ book }: { book: BookDetail }) {
  const { publicId, title, language, authors, series, year, publisher, description } = book
  const isAdmin = useIsAdmin()
  const isOpen = useMatch(bookRoute(publicId)) !== null
  const marks = useReadMarkActions(book)
  const love = useBookLove(book)
  const download = useDownloadBook()
  const problem = bookProblem(book.state)
  const facts = [year, publisher, progressText(book)].filter(fact => fact !== null)

  return (
    <Panel>
      <Cover source={book.coverUrl} />
      <Names>
        <ContentText text={title} language={language} textRole="title" element="h2" />
        {authors.length > 0 && <LabelledLine label="By"><BookAuthors authors={authors} /></LabelledLine>}
        {series && (
          <LabelledLine label={book.seriesNumber ? `${numberText(book)} of` : 'Part of'}>
            <TextLink to={bookSeriesRoute(series)}><ContentText text={series} textRole="body-sm" /></TextLink>
          </LabelledLine>
        )}
        {facts.length > 0 && <Facts>{facts.join(' · ')}</Facts>}
        {problem && <Facts>{problem}</Facts>}
        {isRead(book) && <ReadMark />}
      </Names>
      <Actions>
        {/* The page of the book has both in its head, beside this panel. */}
        {!isOpen && !problem && (
          <Button asChild><ReadLink to={readBookRoute(publicId)}>{readLabel(book)}</ReadLink></Button>
        )}
        {!isOpen && <FavoriteButton size="sm" love={love} />}
        {marks.map(({ label, run, disabled }) => (
          <Button key={label} variant="outline" disabled={disabled} onClick={run}>{label}</Button>
        ))}
        {book.canDownload && (
          <Button variant="outline" disabled={download.isPending} onClick={() => download.mutate(book)}>
            {download.isPending ? 'Downloading…' : 'Download'}
          </Button>
        )}
      </Actions>
      {!isOpen && !problem && <TextLink to={bookRoute(publicId)}>All chapters</TextLink>}
      {description && (
        <Description>
          {description.split('\n').map((paragraph, index) => (
            <ContentText key={index} text={paragraph} language={language} textRole="body-sm" element="p" />
          ))}
        </Description>
      )}
      {isAdmin && <AdministrationOf book={book} />}
    </Panel>
  )
}

export function BookDetailsPanel({ bookId }: { bookId: string }) {
  const book = useBook(bookId)

  if (isGone(book.error)) return <PageMessage role="status">This book is no longer in your libraries.</PageMessage>
  if (book.isLoadingError) return <RetryNotice message="The book could not be loaded." retry={book.refetch} />
  if (!book.data) return <PageMessage role="status">Loading book…</PageMessage>

  return <BookDetails key={bookId} book={book.data.data} />
}
