import { NoteLines } from '@/features/reader/components/NoteLines'
import type { BookMark } from '../../api/types'
import { firstWords } from '../../lib/first-words'
import { useSectionText } from '../../services/opened-book'
import { ChapterPlace } from '../ChapterPlace'

interface BookmarkPlaceProps {
  mark: BookMark
  /** The address of the prepared files, which hold the text. */
  files: string
  language: string | null
}

/** The place of a bookmark that has no words of its own, with those that stand there. */
export function BookmarkPlace({ mark, files, language }: BookmarkPlaceProps) {
  const { data: text } = useSectionText(files, mark.section)
  const words = text ? firstWords(text, mark.start, mark.chapter) : ''

  return (
    <>
      <ChapterPlace at={mark} language={language} />
      {words !== '' && <NoteLines language={language}>{words}</NoteLines>}
    </>
  )
}
