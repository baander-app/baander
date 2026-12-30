import { ArrowLeft, Download, Maximize2, Minimize, Search } from 'lucide-react'
import styled from 'styled-components'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { useDownloadIssue } from '../../api/hooks'
import type { IssueDetail } from '../../api/types'
import { issueLabel } from '../../lib/issue-label'
import { ControlButton } from './control-button'
import { IconControl } from './IconControl'
import { PlaybackControl } from './PlaybackControl'
import type { PageFit } from './page-geometry'

const Names = styled.div`
  flex: 1;
  min-width: 0;
`

const Title = styled(ContentText)`
  overflow: hidden;
  margin: 0;
  font-weight: 600;
  text-overflow: ellipsis;
  white-space: nowrap;
`

const Issue = styled.p`
  ${textRole('caption')}
  overflow: hidden;
  margin: 0;
  color: var(--color-muted-foreground);
  text-overflow: ellipsis;
  white-space: nowrap;
`

interface ReaderToolbarProps {
  issue: IssueDetail
  fit: PageFit
  twoPages: boolean
  shifted: boolean
  full: boolean
  searching: boolean
  onBack: () => void
  onSwitchFit: () => void
  onShiftPairs: () => void
  onSwitchFull: () => void
  onSwitchSearch: () => void
}

export function ReaderToolbar({
  issue,
  fit,
  twoPages,
  shifted,
  full,
  searching,
  onBack,
  onSwitchFit,
  onShiftPairs,
  onSwitchFull,
  onSwitchSearch,
}: ReaderToolbarProps) {
  const download = useDownloadIssue()
  const { title } = issue.publication
  const { name } = issueLabel(issue)

  return (
    <>
      <IconControl label="Back" onClick={onBack}>
        <ArrowLeft />
      </IconControl>
      <Names>
        <Title element="h1" textRole="body" text={title} />
        {name !== title && <Issue>{name}</Issue>}
      </Names>
      <PlaybackControl />
      {twoPages && (
        <ControlButton variant="ghost" size="sm" aria-pressed={shifted} onClick={onShiftPairs}>
          Shift pairs
        </ControlButton>
      )}
      <ControlButton variant="ghost" size="sm" aria-pressed={fit === 'width'} onClick={onSwitchFit}>
        Fit width
      </ControlButton>
      <IconControl label="Search this issue" aria-expanded={searching} onClick={onSwitchSearch}>
        <Search />
      </IconControl>
      {issue.canDownload && (
        <IconControl
          label={download.isPending ? 'Downloading the PDF…' : 'Download the PDF'}
          disabled={download.isPending}
          onClick={() => download.mutate(issue)}
        >
          <Download />
        </IconControl>
      )}
      <IconControl label={full ? 'Leave full screen' : 'Full screen'} onClick={onSwitchFull}>
        {full ? <Minimize /> : <Maximize2 />}
      </IconControl>
    </>
  )
}
