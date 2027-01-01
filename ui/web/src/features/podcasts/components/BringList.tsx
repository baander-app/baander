import { useId, useRef, useState, type ChangeEvent } from 'react'
import styled from 'styled-components'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import { Problem } from '@/shared/components/corrections/correction-styles'
import { Button } from '@/shared/components/ui/button'
import { textRole } from '@/shared/theme'
import type { useBringList } from '../api/hooks'

/** The server takes no larger list, and says so only once it has the whole file. */
const LIST_MAX_BYTES = 4 * 1024 * 1024

const Offer = styled.div`
  display: grid;
  justify-items: start;
  gap: var(--space-sm);
  min-width: 0;
`

const Sentence = styled.p`
  ${textRole('body')}
  margin: 0;
  color: var(--color-muted-foreground);
`

interface BringListProps {
  /** The ID of the library that gets the podcasts. */
  library: string
  bring: ReturnType<typeof useBringList>
  /** While an address is on its way. */
  isDisabled: boolean
}

/** Takes a list of podcasts that another app saved. */
export function BringList({ library, bring, isDisabled }: BringListProps) {
  const input = useRef<HTMLInputElement>(null)
  const [isTooLarge, setIsTooLarge] = useState(false)
  const problemId = useId()
  const problem = isTooLarge
    ? 'This file is too large for a list of podcasts.'
    : bring.error && parseApiError(bring.error, 'Bånder does not answer. Try again.').message

  function choose({ target }: ChangeEvent<HTMLInputElement>) {
    const file = target.files?.[0]
    // A browser tells of no change when the same file is chosen again.
    target.value = ''
    if (!file) return
    setIsTooLarge(file.size > LIST_MAX_BYTES)
    if (file.size <= LIST_MAX_BYTES) bring.mutate({ file, library })
  }

  return (
    <Offer>
      <Sentence>You have podcasts in another app? Save them there as an OPML file and bring the whole list.</Sentence>
      <input
        ref={input}
        type="file"
        accept=".opml,.xml,text/x-opml,text/xml,application/xml"
        aria-label="List of podcasts"
        hidden
        onChange={choose}
      />
      {/* A disabled button would lose the focus, which a refusal needs here. */}
      <Button
        type="button"
        variant="outline"
        disabled={isDisabled}
        aria-disabled={bring.isPending}
        aria-describedby={problem ? problemId : undefined}
        onClick={() => { if (!bring.isPending) input.current?.click() }}
      >
        {bring.isPending ? 'Bringing…' : 'Bring a list'}
      </Button>
      {problem && <Problem id={problemId} role="alert">{problem}</Problem>}
    </Offer>
  )
}
