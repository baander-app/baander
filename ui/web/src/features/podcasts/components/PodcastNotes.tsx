import styled from 'styled-components'
import { ContentText } from '@/shared/typography'
import { noteParts } from '../lib/notes'

/** The paragraphs of a text stand as its source set them. */
const Notes = styled(ContentText)`
  max-width: 44rem;
  margin: 0;
  overflow-wrap: anywhere;
  white-space: pre-line;

  a {
    color: var(--color-accent-text);

    &:focus-visible {
      outline: 2px solid var(--color-ring);
      outline-offset: 2px;
    }
  }
`

/**
 * What a feed or a file says of a show or an episode: text, in which web addresses are links. The
 * page that a link opens learns neither the address of the server nor what plays there.
 */
export function PodcastNotes({ text, textRole }: { text: string; textRole: 'body' | 'body-sm' }) {
  return (
    <Notes text={text} textRole={textRole} element="p">
      {noteParts(text).map(({ text: part, address }, index) => address
        ? <a key={index} href={address} target="_blank" rel="noopener noreferrer">{part}</a>
        : part)}
    </Notes>
  )
}
