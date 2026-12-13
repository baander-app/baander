import styled from 'styled-components'
import { ContentText } from '@/shared/typography'
import { Skeleton } from '@/shared/components/ui/skeleton'

const LibraryList = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
`

const LibraryLabel = styled.label`
  display: flex;
  align-items: center;
  gap: 0.5rem;
  cursor: pointer;
`

const Checkbox = styled.input.attrs({ type: 'checkbox' })`
  border-radius: 0.25rem;
  border-color: var(--color-border);
`

const SkeletonLine = styled(Skeleton)`
  height: 1.25rem;
  background: var(--color-muted);
`

export interface LibraryChoice {
  id: string
  name: string
}

interface LibraryChecklistProps {
  libraries: readonly LibraryChoice[]
  isChecked: (id: string) => boolean
  onToggle: (id: string) => void
  disabled?: boolean
}

/** One checkbox per library, named by the library. */
export function LibraryChecklist({ libraries, isChecked, onToggle, disabled }: LibraryChecklistProps) {
  return (
    <LibraryList>
      {libraries.map((library) => (
        <LibraryLabel key={library.id}>
          <Checkbox
            checked={isChecked(library.id)}
            onChange={() => onToggle(library.id)}
            disabled={disabled}
          />
          <ContentText textRole="body" text={library.name} />
        </LibraryLabel>
      ))}
    </LibraryList>
  )
}

/** Stands in for the checklist while the libraries load. */
export function LibraryChecklistPlaceholder({ label }: { label: string }) {
  return (
    <LibraryList aria-busy="true" aria-label={label}>
      <SkeletonLine />
      <SkeletonLine />
      <SkeletonLine />
    </LibraryList>
  )
}
