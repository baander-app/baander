import styled from 'styled-components'

const Bars = styled.svg`
  display: inline-block;
  fill: currentColor;
`

const Bar = styled.rect`
  animation: equalizer-bar 0.6s ease-out infinite;
`

/** Marks the song that the player has, in the place of its number. */
export function PlayingMark({ className }: { className?: string }) {
  return (
    <Bars className={className} width="14" height="14" viewBox="0 0 14 14" role="img" aria-label="Playing">
      <Bar x="1" y="8" width="2.5" height="5" rx="1" style={{ animationDelay: '0s' }} />
      <Bar x="5.5" y="4" width="2.5" height="9" rx="1" style={{ animationDelay: '0.15s' }} />
      <Bar x="10" y="6" width="2.5" height="7" rx="1" style={{ animationDelay: '0.3s' }} />
    </Bars>
  )
}
