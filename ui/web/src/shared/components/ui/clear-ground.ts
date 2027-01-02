import styled from 'styled-components'

/**
 * Takes the presses beside a modal layer that leaves everything behind it in sight. Without an element there, WebKit
 * sends no click for the tap of a finger, and the layer never hears that somebody wants it closed.
 */
export const ClearGround = styled.div`
  position: fixed;
  inset: 0;
  z-index: 50;
  pointer-events: auto;
`
