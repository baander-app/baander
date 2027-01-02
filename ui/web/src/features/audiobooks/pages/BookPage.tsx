import { useParams } from 'react-router-dom'
import styled from 'styled-components'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { BackButton } from '@/features/spoken-audio/components/BackButton'
import { ChapterList } from '@/features/spoken-audio/components/ChapterList'
import { FinishedMark } from '@/features/spoken-audio/components/FinishedMark'
import { Fact, Names, Title } from '@/features/spoken-audio/components/header-styles'
import { LoadingItem } from '@/features/spoken-audio/components/LoadingItem'
import { HeaderActions, ItemHeader, ItemLayout } from '@/features/spoken-audio/components/page-styles'
import { PlayButton } from '@/features/spoken-audio/components/PlayButton'
import { useDetailsBeside } from '@/features/spoken-audio/hooks/use-details-beside'
import { useCurrentChapter } from '@/features/spoken-audio/hooks/use-played-item'
import { isFinished, leftText, lengthText } from '@/features/spoken-audio/lib/listening'
import { isGone } from '@/shared/api-client/answers'
import { RetryNotice } from '@/shared/components/load-notices'
import { Page, PageMessage, TextLink } from '@/shared/components/page-layout'
import { Button } from '@/shared/components/ui/button'
import { useDocumentTitle } from '@/shared/hooks/use-document-title'
import { useAudiobook } from '../api/hooks'
import type { AudiobookDetail } from '../api/types'
import { AuthorLinks } from '../components/AuthorLinks'
import { BookCover } from '../components/BookCover'
import { usePlayAction } from '../hooks/use-played-book'
import { BOOKS_ROUTE } from '../lib/audiobook-routes'
import { playAudiobook } from '../services/play-audiobook'

const Cover = styled(BookCover)`
  flex-shrink: 0;
  width: 2.5rem;
  border-radius: var(--radius-sm);
`

const Notice = styled.div`
  padding: 0 var(--space-lg);
`

function OpenedBook({ book }: { book: AudiobookDetail }) {
  const { publicId, title, authors, chapters, listening } = book
  useDocumentTitle(title)
  const showDetails = useContextPanelStore(state => state.setSelectedItem)
  const play = usePlayAction(book)
  const currentChapter = useCurrentChapter(book)

  return (
    <>
      <ItemHeader>
        <BackButton home={BOOKS_ROUTE} />
        <Cover source={book.coverUrl} />
        <Names>
          <Title text={title} textRole="title" element="h1" />
          <span><AuthorLinks authors={authors} /></span>
          {isFinished(listening) ? <FinishedMark /> : <Fact>{leftText(book) ?? lengthText(book.durationMs)}</Fact>}
        </Names>
        <HeaderActions>
          <Button variant="ghost" onClick={() => showDetails({ type: 'audiobook', publicId })}>Details</Button>
          <PlayButton action={play} />
        </HeaderActions>
      </ItemHeader>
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

export function BookPage() {
  const { bookId = '' } = useParams<{ bookId: string }>()
  const book = useAudiobook(bookId)
  useDetailsBeside('audiobook', bookId)

  if (isGone(book.error)) {
    return (
      <Page>
        <PageMessage role="alert">This audiobook is no longer in your libraries.</PageMessage>
        <TextLink to={BOOKS_ROUTE}>All audiobooks</TextLink>
      </Page>
    )
  }

  return (
    <ItemLayout>
      {book.data && <OpenedBook key={bookId} book={book.data.data} />}
      {book.isPending && <LoadingItem label="Loading audiobook" />}
      {book.isLoadingError && (
        <Page><RetryNotice message="The audiobook could not be loaded." retry={book.refetch} /></Page>
      )}
    </ItemLayout>
  )
}
