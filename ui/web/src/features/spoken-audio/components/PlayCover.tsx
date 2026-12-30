import type { ReactNode, Ref } from 'react'
import styled from 'styled-components'
import { CoverButton } from '@/shared/components/media-cards'
import { Spinner } from '@/shared/components/ui/spinner'
import type { PlayAction } from '../hooks/use-played-item'

const Button = styled(CoverButton)`
  position: relative;
`

const Starting = styled.span`
  position: absolute;
  inset: 0;
  display: grid;
  place-content: center;
  background-color: color-mix(in srgb, var(--color-background) 60%, transparent);
  color: var(--color-foreground);
`

interface PlayCoverProps {
  ref: Ref<HTMLButtonElement>
  action: PlayAction
  /** The name of the item. */
  name: string
  children: ReactNode
}

/** A cover that plays its item, and shows as long as that is under way. */
export function PlayCover({ ref, action: { label, isStarting, run }, name, children }: PlayCoverProps) {
  return (
    <Button ref={ref} type="button" aria-label={`${label} ${name}`} aria-busy={isStarting} onClick={run}>
      {children}
      {isStarting && <Starting><Spinner size={24} /></Starting>}
    </Button>
  )
}
