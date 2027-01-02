import * as React from "react"
import { Dialog as DialogPrimitive } from "radix-ui"
import styled, { keyframes, type DataAttributes } from "styled-components"
import { useFocusReturn } from "@/shared/hooks/use-focus-return"
import { ClearGround } from "./clear-ground"
import { textRole, touchSize } from "@/shared/theme"

import { Button } from "@/shared/components/ui/button"
import { XIcon } from "lucide-react"

/* ─── Keyframes ─── */

const fadeIn = keyframes`
  from { opacity: 0; }
  to { opacity: 1; }
`

const fadeOut = keyframes`
  from { opacity: 1; }
  to { opacity: 0; }
`

const contentShow = keyframes`
  from {
    opacity: 0;
    transform: translate(-50%, -50%) scale(0.95);
  }
  to {
    opacity: 1;
    transform: translate(-50%, -50%) scale(1);
  }
`

const contentHide = keyframes`
  from {
    opacity: 1;
    transform: translate(-50%, -50%) scale(1);
  }
  to {
    opacity: 0;
    transform: translate(-50%, -50%) scale(0.95);
  }
`

/* ─── Simple wrappers (no styling) ─── */

function Dialog({ ...props }: React.ComponentProps<typeof DialogPrimitive.Root>) {
  return <DialogPrimitive.Root data-slot="dialog" {...props} />
}

function DialogTrigger({ ...props }: React.ComponentProps<typeof DialogPrimitive.Trigger>) {
  return <DialogPrimitive.Trigger data-slot="dialog-trigger" {...props} />
}

function DialogPortal({ ...props }: React.ComponentProps<typeof DialogPrimitive.Portal>) {
  return <DialogPrimitive.Portal data-slot="dialog-portal" {...props} />
}

function DialogClose({ ...props }: React.ComponentProps<typeof DialogPrimitive.Close>) {
  return <DialogPrimitive.Close data-slot="dialog-close" {...props} />
}

/* ─── Styled Overlay ─── */

const Overlay = styled(DialogPrimitive.Overlay).attrs<DataAttributes>({
  'data-slot': 'dialog-overlay',
})`
  position: fixed;
  inset: 0;
  isolation: isolate;
  z-index: 50;
  background: rgba(0, 0, 0, 0.4);
  transition-duration: 100ms;

  @supports (backdrop-filter: blur(0px)) {
    backdrop-filter: blur(12px);
  }

  &[data-state="open"] {
    animation: ${fadeIn} 120ms ease-out;
  }

  &[data-state="closed"] {
    animation: ${fadeOut} 120ms ease-out;
  }
`

/* ─── Styled Content ─── */

/** The widest a dialog grows from small screens up: compact by default, wide for comparisons and tables. */
const DIALOG_WIDTHS = {
  default: '24rem',
  wide: '48rem',
} as const

type DialogSize = keyof typeof DIALOG_WIDTHS

const StyledContent = styled(DialogPrimitive.Content).attrs<DataAttributes>({
  'data-slot': 'dialog-content',
})<{ $size: DialogSize }>`
  position: fixed;
  top: 50%;
  left: 50%;
  z-index: 50;
  display: grid;
  width: calc(100% - 2rem);
  max-width: calc(100% - 2rem);
  max-height: calc(100dvh - 2rem);
  overflow-y: auto;
  overflow-wrap: anywhere;
  min-width: 0;
  transform: translate(-50%, -50%);
  gap: 1rem;
  border-radius: var(--radius-xl);
  background-color: var(--color-popover);
  padding: 1rem;
  ${textRole('body')}
  color: var(--color-popover-foreground);
  box-shadow: 0 4px 24px rgb(0 0 0 / 0.4);
  transition-duration: 100ms;
  outline: none;

  @media (min-width: 640px) {
    max-width: ${({ $size }) => DIALOG_WIDTHS[$size]};
  }

  &[data-state="open"] {
    animation: ${contentShow} 120ms ease-out;
  }

  &[data-state="closed"] {
    animation: ${contentHide} 120ms ease-out;
  }
`

/* ─── Styled Close Button ─── */

const CloseButtonWrapper = styled(DialogPrimitive.Close).attrs<DataAttributes>({
  'data-slot': 'dialog-close',
})`
  position: absolute;
  top: 0.5rem;
  right: 0.5rem;
  ${touchSize}

  @media (pointer: coarse) {
    top: 0.25rem;
    right: 0.25rem;
  }
`

/* ─── Styled Header / Footer ─── */

const StyledHeader = styled.div.attrs<DataAttributes>({ 'data-slot': 'dialog-header' })`
  display: flex;
  flex-direction: column;
  gap: 0.5rem;

  /* The button that closes is larger for a finger. */
  @media (pointer: coarse) { padding-inline-end: 2rem; }
`

const StyledFooter = styled.div.attrs<DataAttributes>({ 'data-slot': 'dialog-footer' })`
  display: flex;
  flex-direction: column-reverse;
  flex-wrap: wrap;
  gap: 0.5rem;
  margin-left: -1rem;
  margin-right: -1rem;
  margin-bottom: -1rem;
  border-bottom-left-radius: var(--radius-xl);
  border-bottom-right-radius: var(--radius-xl);
  background-color: color-mix(in srgb, var(--color-muted) 50%, transparent);
  padding: 1rem;

  @media (min-width: 640px) {
    flex-direction: row;
    justify-content: flex-end;
  }

  > button { ${touchSize} }
`

/* ─── Styled Title / Description ─── */

const StyledTitle = styled(DialogPrimitive.Title).attrs<DataAttributes>({
  'data-slot': 'dialog-title',
})`
  margin: 0;
  ${textRole('title')}
`

const StyledDescription = styled(DialogPrimitive.Description).attrs<DataAttributes>({
  'data-slot': 'dialog-description',
})`
  margin: 0;
  ${textRole('body')}
  color: var(--color-muted-foreground);

  a {
    text-decoration: underline;
    text-underline-offset: 3px;

    &:hover {
      color: var(--color-foreground);
    }
  }
`

/* ─── Screen-reader only text ─── */

const SrOnly = styled.span`
  position: absolute;
  width: 1px;
  height: 1px;
  padding: 0;
  margin: -1px;
  overflow: hidden;
  clip: rect(0, 0, 0, 0);
  white-space: nowrap;
  border-width: 0;
`

/* ─── Composite Components ─── */

function DialogOverlay({ ...props }: React.ComponentProps<typeof DialogPrimitive.Overlay>) {
  return <Overlay {...props} />
}

function DialogContent({
  children,
  showCloseButton = true,
  size = 'default',
  dims = true,
  ...props
}: React.ComponentProps<typeof DialogPrimitive.Content> & {
  showCloseButton?: boolean
  size?: DialogSize
  /** False where somebody looks at what stands behind the dialog while it is open. */
  dims?: boolean
}) {
  const focusReturn = useFocusReturn(props)

  return (
    <DialogPortal>
      {dims ? <DialogOverlay /> : <ClearGround />}
      <StyledContent data-size={size} $size={size} {...props} {...focusReturn}>
        {children}
        {showCloseButton && (
          <CloseButtonWrapper asChild>
            <Button variant="ghost" size="icon-sm">
              <XIcon />
              <SrOnly>Close</SrOnly>
            </Button>
          </CloseButtonWrapper>
        )}
      </StyledContent>
    </DialogPortal>
  )
}

function DialogHeader({ ...props }: React.ComponentProps<"div">) {
  return <StyledHeader {...props} />
}

function DialogFooter({
  showCloseButton = false,
  children,
  ...props
}: React.ComponentProps<"div"> & {
  showCloseButton?: boolean
}) {
  return (
    <StyledFooter {...props}>
      {children}
      {showCloseButton && (
        <DialogPrimitive.Close asChild>
          <Button variant="outline">Close</Button>
        </DialogPrimitive.Close>
      )}
    </StyledFooter>
  )
}

function DialogTitle({ ...props }: React.ComponentProps<typeof DialogPrimitive.Title>) {
  return <StyledTitle {...props} />
}

function DialogDescription({ ...props }: React.ComponentProps<typeof DialogPrimitive.Description>) {
  return <StyledDescription {...props} />
}

export {
  Dialog,
  DialogClose,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogOverlay,
  DialogPortal,
  DialogTitle,
  DialogTrigger,
}
