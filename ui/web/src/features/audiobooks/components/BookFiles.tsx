import type { ReactNode } from 'react'
import styled from 'styled-components'
import { formatFileSize } from '@/features/library/utils/format'
import { lengthText } from '@/features/spoken-audio/lib/listening'
import { useVirtualRows, type RowControl } from '@/shared/hooks/use-virtual-rows'
import { focusVisibleRing, textRole } from '@/shared/theme'
import type { BookFile } from '../api/types'
import { fileName, folderName } from '../lib/book-text'

const ROW_HEIGHT = 48

const Scroller = styled.div`
  max-height: min(40vh, 18rem);
  min-width: 0;
  position: relative;
  overflow-y: auto;
  ${focusVisibleRing}
`

const Rows = styled.ul`
  position: relative;
  margin: 0;
  padding: 0;
  list-style: none;
`

const Row = styled.li`
  position: absolute;
  inset-inline: 0;
  top: 0;
  display: grid;
  align-items: center;
  height: ${ROW_HEIGHT}px;
`

const Texts = styled.span`
  display: grid;
  min-width: 0;

  > span {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
`

const Name = styled.span`
  ${textRole('mono-sm')}
`

const Facts = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const CONDITIONS: Record<BookFile['condition'], string | null> = {
  readable: null,
  damaged: 'Damaged',
  unsupported: 'No audio that can be played',
}

/** The name of a file, and below it what plays of it, or why nothing does, and its folder. */
export function FileTexts({ file }: { file: BookFile }) {
  const problem = CONDITIONS[file.condition] ?? (file.available ? null : 'Not available')

  return (
    <Texts title={file.path}>
      <Name>{fileName(file)}</Name>
      <Facts>
        {[problem ?? lengthText(file.durationMs), formatFileSize(file.size), folderName(file)]
          .filter(fact => fact !== null)
          .join(' · ')}
      </Facts>
    </Texts>
  )
}

interface FileRowsProps {
  label: string
  files: readonly BookFile[]
  /** 0 where no row has a control, so that the keys can scroll the list. */
  tabIndex: 0 | -1
  /** Draws a row. `control` goes to what takes the focus in it, where something does. */
  children: (file: BookFile, index: number, control: RowControl) => ReactNode
}

/** The files of a book in their order, of which a long book has hundreds. */
export function FileRows({ label, files, tabIndex, children }: FileRowsProps) {
  const { scroller, onKeyDown, height, rows, rowControl } = useVirtualRows({ count: files.length, rowHeight: ROW_HEIGHT })

  return (
    <Scroller ref={scroller} tabIndex={tabIndex} onKeyDown={onKeyDown}>
      <Rows aria-label={label} style={{ height }}>
        {rows.map(({ index, start }) => (
          <Row
            key={files[index].publicId}
            style={{ transform: `translateY(${start}px)` }}
            aria-setsize={files.length}
            aria-posinset={index + 1}
          >
            {children(files[index], index, rowControl(index))}
          </Row>
        ))}
      </Rows>
    </Scroller>
  )
}
