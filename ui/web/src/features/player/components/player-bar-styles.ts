import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { textRole, wellColors, wellHandoffTransition, wellShading, wellYielded } from '@/shared/theme'
import { ContentText } from '@/shared/typography'

export const PlayerContainer = styled.section`
  border-top: 1px solid var(--color-border);
  background-color: var(--color-card);
  color: var(--color-card-foreground);
`

export const PlayerContent = styled.div`
  display: grid;
  grid-template-columns: minmax(12.5rem, 1fr) minmax(0, 40rem) minmax(12.5rem, 1fr);
  align-items: center;
  gap: var(--space-lg);
  max-width: 76rem;
  margin: 0 auto;
  padding: 6px var(--space-lg) 8px;

  @media (max-width: 1023px) {
    grid-template-columns: minmax(11.5rem, 1fr) minmax(0, 40rem) minmax(11.5rem, 1fr);
    gap: var(--space-md);
  }

  @media (max-width: 767px) {
    grid-template-columns: auto minmax(0, 1fr);
    gap: var(--space-sm);
    padding: 6px var(--space-md) 8px;
  }

  /* The controls do not fit side by side. */
  @media (max-width: 359px) {
    grid-template-columns: minmax(0, 1fr);
    justify-items: center;
  }
`

export const TrackDisplay = styled.div`
  ${wellColors('var(--color-muted)')}

  display: grid;
  grid-template-columns: 3rem minmax(0, 1fr);
  align-items: center;
  gap: var(--space-md);
  min-width: 0;
  padding: var(--space-sm) var(--space-md);
  border-radius: var(--radius-lg);
  background-color: var(--color-muted);
  ${wellShading}
  ${wellHandoffTransition}
  color: var(--color-foreground);

  &[data-well='yielded'] {
    ${wellYielded}
  }

  [data-slot='slider-track'] {
    background-color: color-mix(in srgb, var(--color-input-boundary) 90%, var(--color-foreground));
  }

  @media (max-width: 767px) {
    grid-column: 1 / -1;
    grid-row: 1;
    justify-self: stretch;
  }
`

export const CoverThumbnail = styled.div`
  width: 3rem;
  height: 3rem;
  overflow: hidden;
  border-radius: var(--radius-md);
`

export const TrackInfo = styled.div`
  min-width: 0;
  text-align: center;
`

export const TrackTitle = styled(ContentText)`
  display: block;
  margin: 0;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  font-weight: 500;
`

export const TrackSubtitle = styled.p`
  margin: 0;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  ${textRole('caption')}
  color: var(--well-secondary-text);
`

export const TransportControls = styled.div`
  display: flex;
  align-items: center;
  justify-self: end;
  gap: var(--space-sm);

  @media (max-width: 1023px) {
    gap: var(--space-xs);
  }

  @media (max-width: 767px) {
    justify-self: start;
  }

  @media (max-width: 359px) {
    justify-self: center;
  }
`

export const PlayButton = styled(Button)`
  width: 2.5rem;
  height: 2.5rem;
`

export const VolumeGroup = styled.div`
  display: flex;
  align-items: center;
  justify-self: start;
  gap: var(--space-sm);

  @media (max-width: 1023px) {
    gap: var(--space-xs);
  }

  @media (max-width: 767px) {
    justify-self: stretch;
    justify-content: flex-end;
    min-width: 0;
  }

  @media (max-width: 359px) {
    justify-self: center;
  }
`

export const VolumeSliderWrap = styled.div`
  display: flex;
  width: 5rem;
  min-width: 2rem;
  align-items: center;
`

export const ProgressRow = styled.div`
  display: grid;
  grid-template-columns: auto minmax(2rem, 1fr) auto;
  grid-auto-columns: auto;
  grid-auto-flow: column;
  align-items: center;
  gap: var(--space-md);
  min-height: 1.5rem;
`

export const TimeLabel = styled.span`
  white-space: nowrap;
  ${textRole('timecode')}
  color: var(--well-secondary-text, var(--color-muted-foreground));
`

const PlaceInItem = styled.span`
  flex-shrink: 0;
  white-space: nowrap;
  ${textRole('mono-sm')}
  color: var(--well-secondary-text);
`

/** The time in the whole book with its length, beside the slider. */
export const WidePlaceInItem = styled(PlaceInItem)`
  @container (max-width: 25.999rem) {
    display: none;
  }
`

/** The time in the whole book, in the line above when the slider leaves no room beside it. */
export const NarrowPlaceInItem = styled(PlaceInItem)`
  @container (min-width: 26rem) {
    display: none;
  }
`
