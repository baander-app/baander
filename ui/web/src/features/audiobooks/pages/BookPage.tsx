import { useEffect } from 'react'
import { Pause, Play } from 'lucide-react'
import { useParams } from 'react-router-dom'
import styled from 'styled-components'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { isGone } from '@/shared/api-client/answers'
import { RetryNotice } from '@/shared/components/load-notices'
import { Page, PageMessage, TextLink } from '@/shared/components/page-layout'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { useAudiobook } from '../api/hooks'
import type { AudiobookDetail } from '../api/types'
import { AuthorLinks } from '../components/AuthorLinks'
import { BackButton } from '../components/BackButton'
import { BookCover } from '../components/BookCover'
import { ChapterList } from '../components/ChapterList'
import { FinishedMark } from '../components/FinishedMark'
import { Fact, Header, Names, Title } from '../components/header-styles'
import { useCurrentChapter, usePlayAction } from '../hooks/use-played-book'
import { BOOKS_ROUTE } from '../lib/audiobook-routes'
import { isFinished, leftText, lengthText } from '../lib/listening'
import { playAudiobook } from '../services/play-audiobook'

/** The header stays in its place while the chapters scroll below it. */
const BookLayout = styled.div`
  display: flex;
  flex-direction: column;
  height: 100%;
  min-width: 0;
  container-type: inline-size;
`

const BookHeader = styled(Header)`
  flex-shrink: 0;
  padding: var(--space-md) var(--space-md) var(--space-md) var(--space-sm);

  @container (max-width: 32rem) {
    flex-wrap: wrap;
  }
`

/** In a narrow page the buttons stand below the names, which need the line. */
const Actions = styled.div`
  display: flex;
  gap: var(--space-sm);

  @container (max-width: 32rem) {
    flex-basis: 100%;
    padding-inline-start: var(--space-sm);

    > :last-child {
      flex: 1;
    }
  }
`

const Cover = styled(BookCover)`
  flex-shrink: 0;
  width: 2.5rem;
  border-radius: var(--radius-sm);
`

const Notice = styled.div`
  padding: 0 var(--space-lg);
`

const LoadingRow = styled(Skeleton)`
  height: 2.5rem;
  margin: 0 var(--space-md) var(--space-sm);
`

/** Shows the book in the details beside the page while they are open, and leaves closed ones closed. */
function useDetailsBeside(bookId: string) {
  useEffect(() => {
    const { isOpen, setSelectedItem } = useContextPanelStore.getState()
    if (isOpen) setSelectedItem({ type: 'audiobook', publicId: bookId }, { focus: false })
  }, [bookId])
}

function OpenedBook({ book }: { book: AudiobookDetail }) {
  const { publicId, title, authors, chapters, listening } = book
  const showDetails = useContextPanelStore(state => state.setSelectedItem)
  const play = usePlayAction(book)
  const currentChapter = useCurrentChapter(book)
  const PlayIcon = play.label === 'Pause' ? Pause : Play

  return (
    <>
      <BookHeader>
        <BackButton home={BOOKS_ROUTE} />
        <Cover source={book.coverUrl} />
        <Names>
          <Title text={title} textRole="title" element="h1" />
          <span><AuthorLinks authors={authors} /></span>
          {isFinished(listening) ? <FinishedMark /> : <Fact>{leftText(book) ?? lengthText(book.durationMs)}</Fact>}
        </Names>
        <Actions>
          <Button variant="ghost" onClick={() => showDetails({ type: 'audiobook', publicId })}>Details</Button>
          <Button onClick={play.run}>
            <PlayIcon size={14} fill="currentColor" aria-hidden="true" />
            {play.label}
          </Button>
        </Actions>
      </BookHeader>
      {chapters.length > 0 ? (
        <ChapterList
          chapters={chapters}
          current={currentChapter}
          onPlay={({ startMs }) => playAudiobook(publicId, { fromMs: startMs })}
        />
      ) : <Notice><PageMessage>This audiobook has no chapters.</PageMessage></Notice>}
    </>
  )
}

function LoadingBook() {
  return (
    <div role="status" aria-label="Loading audiobook">
      <BookHeader as="div">
        <Skeleton style={{ width: '20rem', height: '2.5rem' }} />
      </BookHeader>
      {[0, 1, 2, 3, 4, 5, 6, 7].map(index => <LoadingRow key={index} />)}
    </div>
  )
}

export function BookPage() {
  const { bookId = '' } = useParams<{ bookId: string }>()
  const book = useAudiobook(bookId)
  useDetailsBeside(bookId)

  if (isGone(book.error)) {
    return (
      <Page>
        <PageMessage role="alert">This audiobook is no longer in your libraries.</PageMessage>
        <TextLink to={BOOKS_ROUTE}>All audiobooks</TextLink>
      </Page>
    )
  }

  return (
    <BookLayout>
      {book.data && <OpenedBook key={bookId} book={book.data.data} />}
      {book.isPending && <LoadingBook />}
      {book.isLoadingError && (
        <Page><RetryNotice message="The audiobook could not be loaded." retry={book.refetch} /></Page>
      )}
    </BookLayout>
  )
}
