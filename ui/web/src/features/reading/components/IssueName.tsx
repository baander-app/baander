import type { TextRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { issueLabel, type NamedIssue } from '../lib/issue-label'

interface IssueNameProps {
  issue: NamedIssue
  /** The type role of the line around it. */
  textRole: TextRole
  /** Adds the story to a comic that is named by its number. */
  withStory?: boolean
}

/** The name of an issue. A story in it is a content name, in the language of the comic. */
export function IssueName({ issue, textRole, withStory = false }: IssueNameProps) {
  const { name, caption, story } = issueLabel(issue)
  if (story === 'name') return <ContentText textRole={textRole} text={name} />
  if (!withStory || story === null || caption === null) return name

  return <>{name} · <ContentText textRole={textRole} text={caption} /></>
}

/** What stands below the name: the story, or the number of an issue that is named by its date. */
export function IssueCaption({ issue, textRole }: Omit<IssueNameProps, 'withStory'>) {
  const { caption, story } = issueLabel(issue)

  return story === 'caption' && caption !== null ? <ContentText textRole={textRole} text={caption} /> : caption
}
