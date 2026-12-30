import * as React from 'react';
import { Popover as PopoverPrimitive } from 'radix-ui';
import styled from 'styled-components';
import { textRole } from '@/shared/theme';

function Popover(props: React.ComponentProps<typeof PopoverPrimitive.Root>) {
  return <PopoverPrimitive.Root data-slot="popover" {...props} />;
}

function PopoverTrigger(props: React.ComponentProps<typeof PopoverPrimitive.Trigger>) {
  return <PopoverPrimitive.Trigger data-slot="popover-trigger" {...props} />;
}

const StyledContent = styled(PopoverPrimitive.Content)`
  z-index: 50;
  width: 20rem;
  max-width: calc(100vw - 1rem);
  max-height: var(--radix-popover-content-available-height);
  overflow: hidden;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-xl);
  background-color: var(--color-popover);
  padding: var(--space-md);
  ${textRole('body')}
  color: var(--color-popover-foreground);
  box-shadow: 0 4px 24px rgb(0 0 0 / 0.4);
  outline: none;

  &[data-state='open'] { animation: fadeIn 100ms ease-out; }
  &[data-state='closed'] { animation: fadeOut 100ms ease-out; }
`;

/** An overlay with controls, where a menu has only entries. */
function PopoverContent({ sideOffset = 8, collisionPadding = 8, ...props }: React.ComponentProps<typeof PopoverPrimitive.Content>) {
  return (
    <PopoverPrimitive.Portal>
      <StyledContent data-slot="popover-content" sideOffset={sideOffset} collisionPadding={collisionPadding} {...props} />
    </PopoverPrimitive.Portal>
  );
}

export { Popover, PopoverContent, PopoverTrigger };
