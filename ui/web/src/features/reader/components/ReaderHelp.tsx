import { Fragment } from 'react'
import styled from 'styled-components'
import { KeyboardShortcutsHelp } from '@/shared/components/keyboard-shortcuts-help'
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/shared/components/ui/dialog'
import { useMediaQuery } from '@/shared/hooks/use-media-query'
import { textRole } from '@/shared/theme'
import { gesturesOf, handsOf } from '../lib/gestures'
import { useOpenReaderStore } from '../stores/open-reader-store'

const Gestures = styled.dl`
  ${textRole('body')}
  position: relative;
  max-height: 60dvh;
  margin: 0;
  overflow-y: auto;

  dt { font-weight: 500; }

  dd {
    margin: 0;
    color: var(--color-muted-foreground);
  }

  dd:not(:last-child) { margin-bottom: var(--space-md); }
`

interface ReaderHelpProps {
  open: boolean
  onOpenChange: (open: boolean) => void
}

/** How to read with what is at hand: the keys, or for a finger what it can do on the pages. */
export function ReaderHelp({ open, onOpenChange }: ReaderHelpProps) {
  const { reads, isPair } = useOpenReaderStore()
  const byFinger = useMediaQuery('(pointer: coarse)')
  if (!reads) return null
  if (!byFinger) return <KeyboardShortcutsHelp open={open} onOpenChange={onOpenChange} reader={handsOf(reads)} />

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent aria-describedby={undefined}>
        <DialogHeader><DialogTitle>Reading by touch</DialogTitle></DialogHeader>
        <Gestures>
          {gesturesOf(reads, isPair).map(({ hand, effect }) => (
            <Fragment key={hand}>
              <dt>{hand}</dt>
              <dd>{effect}</dd>
            </Fragment>
          ))}
        </Gestures>
      </DialogContent>
    </Dialog>
  )
}
