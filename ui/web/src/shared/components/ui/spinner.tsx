import * as React from 'react';
import { keyframes, styled } from 'styled-components';
import { LoaderCircle } from 'lucide-react';

const rotate = keyframes`
  to { transform: rotate(360deg); }
`;

const SpinnerIcon = styled(LoaderCircle)`
  flex-shrink: 0;
  color: var(--spinner-color, currentColor);
  animation: ${rotate} 900ms linear infinite;
  @media (prefers-reduced-motion: reduce) { animation: none; }
`;

interface SpinnerProps extends Omit<React.ComponentProps<typeof LoaderCircle>, 'aria-hidden'> {
  /** Edge length in pixels. */
  size?: number;
}

/** Indeterminate progress mark. Decorative: pair it with text that carries the meaning. */
function Spinner({ size = 24, ...props }: SpinnerProps) {
  return <SpinnerIcon size={size} aria-hidden="true" {...props} />;
}

export { Spinner };
