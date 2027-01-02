import styled from 'styled-components'
import { Offer } from './way-on-styles'

const Back = styled(Offer)`
  gap: 0;
`

const Cut = styled.span`
  overflow: hidden;
  text-overflow: ellipsis;
`

const Whole = styled.span`
  flex: none;
  white-space: pre;
`

interface BackOfferProps {
  /** The name of the place, which is cut where there is no room for it. */
  to: string
  /** What follows the name and is never cut. */
  share?: string
  onGoBack: () => void
}

/** Leads back to where a jump began. */
export function BackOffer({ to, share, onGoBack }: BackOfferProps) {
  return (
    <Back variant="ghost" aria-label={['Back to ' + to, share].filter(Boolean).join(', ')} onClick={onGoBack}>
      {/* The comma is cut together with the name, behind which it would stand apart. */}
      <Cut>Back to <bdi>{to}</bdi>{share && ','}</Cut>
      {share && <Whole>{` ${share}`}</Whole>}
    </Back>
  )
}
