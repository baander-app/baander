import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { markColorsOfPaper } from './highlight-colors'

export const Reader = styled.section`
  ${markColorsOfPaper}
  position: relative;
  display: flex;
  height: 100%;
  overflow: hidden;
  outline: none;
  background-color: var(--color-background);
  --upper-bar: calc(3rem + 1px);
  --lower-bar: calc(3rem + 1px);
  /* Between the turn buttons and the edges. */
  --turn-inset: var(--space-md);

  @media (pointer: coarse) {
    --upper-bar: calc(3.25rem + 1px);
    --lower-bar: calc(3.25rem + 1px);
  }
`

/** The pages with their controls, which make room for the panel beside them. None of them is drawn over one that covers them. */
export const Pages = styled.div`
  position: relative;
  isolation: isolate;
  flex: 1;
  min-width: 0;
  overflow: hidden;
`

/** Rested controls keep their place in the tab order, and come back with the focus. */
export const Controls = styled.div`
  [data-rested] & > * {
    opacity: 0;
    pointer-events: none;
  }
`

const Bar = styled.div`
  position: absolute;
  right: 0;
  left: 0;
  display: flex;
  align-items: center;
  gap: var(--space-sm);
  padding: 0 var(--space-md);
  background-color: var(--color-card);
  color: var(--color-card-foreground);
  transition: opacity 120ms ease-out;

  @media (max-width: 767px) { padding: 0 var(--space-sm); }
`

export const TopBar = styled(Bar)`
  top: 0;
  height: var(--upper-bar);
  border-bottom: 1px solid var(--color-border);

  @media (max-width: 767px) { gap: 0; }
`

export const BottomBar = styled(Bar)`
  bottom: 0;
  height: var(--lower-bar);
  gap: var(--space-md);
  border-top: 1px solid var(--color-border);
`

/** Fingers swipe, so on touch alone the buttons serve screen readers and keyboards. */
export const TurnButton = styled(Button)`
  position: absolute;
  top: calc(50% - 1.125rem);
  border-color: var(--color-border);
  background-color: var(--color-card);
  transition: opacity 120ms ease-out;

  &:hover { background-color: var(--color-hover); }
  &:active:not(:has([aria-haspopup])) { transform: none; background-color: var(--color-pressed); }

  @media not all and (any-hover: hover) and (any-pointer: fine) {
    &:not(:focus-visible) {
      opacity: 0;
      pointer-events: none;
    }
  }
`
