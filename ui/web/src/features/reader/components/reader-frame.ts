import styled, { css } from 'styled-components'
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

  /* In a phone held sideways the pages are low already. The bars keep room for a finger. */
  @media (max-height: 479px) {
    --upper-bar: calc(2.75rem + 1px);
    --lower-bar: calc(2.75rem + 1px);
  }
`

/** The ring of a control that lies on a page. Its edges tell it from paper of any color. */
export const ringOnPaper = css`
  &:focus-visible {
    outline: 2px solid var(--color-ring);
    outline-offset: 2px;
    box-shadow: 0 0 0 6px var(--color-background);
  }
`

/** The same inside of a control that reaches to the edge of the pages, which would cut off what lies around it. */
export const ringWithinPaper = css`
  &:focus-visible {
    outline: 2px solid var(--color-ring);
    outline-offset: -4px;
    box-shadow: inset 0 0 0 6px var(--color-background);
  }
`

/**
 * The pages with their controls, which make room for the panel beside them. None of them is drawn over one that covers them.
 * The ring tells that a key brought the focus to the pages.
 */
export const Pages = styled.div`
  position: relative;
  isolation: isolate;
  flex: 1;
  min-width: 0;
  overflow: hidden;

  [data-by-tab] > &::after, &:has(> [data-by-tab])::after {
    content: '';
    position: absolute;
    inset: 0;
    box-shadow: inset 0 0 0 2px var(--color-ring), inset 0 0 0 4px var(--color-background);
    pointer-events: none;
  }
`

/** The attribute of an entry that stays while its bar goes away. */
export const STAYS = { 'data-stays': '' }

/** Rested controls keep their place in the tab order, and come back with the focus. */
export const Controls = styled.div`
  [data-rested] & > * { pointer-events: none; }
  [data-rested] & > :not(:has(> [data-stays])), [data-rested] & > * > :not([data-stays]) { opacity: 0; }

  [data-rested] & > :has(> [data-stays]) {
    border-color: transparent;
    background-color: transparent;
  }
  [data-stays] { pointer-events: auto; }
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

/** Lies on the pages, so it shows for a mouse near it and for the focus. A screen reader finds it at all times. */
export const TurnButton = styled(Button)`
  position: absolute;
  top: calc(50% - 1.125rem);
  border-color: var(--color-border);
  background-color: var(--color-card);
  transition: opacity 120ms ease-out;
  ${ringOnPaper}

  &:hover { background-color: var(--color-hover); }
  &:active:not(:has([aria-haspopup])) { transform: none; background-color: var(--color-pressed); }

  &:not([data-near], :focus-visible) {
    opacity: 0;
    pointer-events: none;
  }
`
