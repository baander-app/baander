import { Fragment } from 'react'
import styled from 'styled-components'
import {
  ArrowBigUp,
  ArrowDown,
  ArrowLeft,
  ArrowRight,
  ArrowUp,
  Command,
  CornerDownLeft,
  Delete,
  type LucideIcon,
} from 'lucide-react'
import { textRole } from '@/shared/theme'
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogDescription,
} from '@/shared/components/ui/dialog'
import { Separator } from '@/shared/components/ui/separator'
import {
  getShortcutsByCategory,
  isPlatformMac,
  parseKeyAlternatives,
  ShortcutCategory,
} from '@/shared/lib/shortcut-registry'

interface KeyboardShortcutsHelpProps {
  open: boolean
  onOpenChange: (open: boolean) => void
  /** What keys and mouse do in the open issue or book, which then comes first. Null while none is open. */
  reader?: ReaderHands | null
}

export interface MouseHand {
  effect: string
  /** What is held meanwhile. */
  key?: string
  hand: string
}

export interface ReaderHands {
  /** Whether there are words to select and to search. */
  hasWords: boolean
  mouse: readonly MouseHand[]
}

interface KeyIcon {
  icon: LucideIcon
  label: string
}

/** Arrow keys are drawn as icons on every platform. */
const ARROW_KEY_ICONS: Record<string, KeyIcon> = {
  ArrowLeft: { icon: ArrowLeft, label: 'Left arrow' },
  ArrowRight: { icon: ArrowRight, label: 'Right arrow' },
  ArrowUp: { icon: ArrowUp, label: 'Up arrow' },
  ArrowDown: { icon: ArrowDown, label: 'Down arrow' },
}

/** macOS draws its modifier and editing keys as symbols; other platforms name them in words. */
const MAC_KEY_ICONS: Record<string, KeyIcon> = {
  ...ARROW_KEY_ICONS,
  Cmd: { icon: Command, label: 'Command' },
  Shift: { icon: ArrowBigUp, label: 'Shift' },
  Enter: { icon: CornerDownLeft, label: 'Return' },
  Backspace: { icon: Delete, label: 'Delete' },
}

const StyledDialogContent = styled(DialogContent)`
  @media (min-width: 640px) {
    max-width: 32rem;
  }
`

const ScrollArea = styled.div`
  max-height: 60vh;
  position: relative;
  overflow-y: auto;
`

const CategoryGroup = styled.div`
  margin-bottom: 1rem;

  &:last-child {
    margin-bottom: 0;
  }
`

const CategoryTitle = styled.h3`
  margin-bottom: 0.5rem;
  ${textRole('label')}
  color: var(--color-foreground);
`

const ShortcutList = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.125rem;
`

const ShortcutRow = styled.div`
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  padding: 0.375rem 0;
`

const ShortcutDescription = styled.span`
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

const KeyGroup = styled.div`
  display: flex;
  flex: none;
  align-items: center;
  gap: 0.25rem;
`

const Kbd = styled.kbd`
  display: inline-flex;
  height: 1.5rem;
  min-width: 1.5rem;
  align-items: center;
  justify-content: center;
  border-radius: var(--radius-md);
  background-color: var(--color-secondary);
  padding: 0 0.375rem;
  ${textRole('caption')}
  font-weight: 500;
  color: var(--color-foreground);
  white-space: nowrap;
`

const Hand = styled.span`
  ${textRole('caption')}
  color: var(--color-foreground);
  white-space: nowrap;
`

const Or = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const Footer = styled.p`
  margin-top: 0.5rem;
  ${textRole('caption')}
  color: var(--color-muted-foreground);
  text-align: center;
`

export function KeyboardShortcutsHelp({ open, onOpenChange, reader = null }: KeyboardShortcutsHelpProps) {
  const categories = getShortcutsByCategory(reader)
  const mac = isPlatformMac()
  const keyIcons = mac ? MAC_KEY_ICONS : ARROW_KEY_ICONS

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <StyledDialogContent>
        <DialogHeader>
          <DialogTitle>Keyboard shortcuts</DialogTitle>
          <DialogDescription>
            {reader
              ? 'Turn pages, set bookmarks and search from your keyboard.'
              : 'Navigate and control playback from your keyboard.'}
          </DialogDescription>
        </DialogHeader>
        <Separator />
        <ScrollArea>
          {Array.from(categories.entries()).map(([category, shortcuts]) => {
            if (shortcuts.length === 0) return null
            const isReading = reader !== null && category === ShortcutCategory.Reading
            return (
              <Fragment key={category}>
                <CategoryGroup>
                  <CategoryTitle>{isReading ? 'Reading' : category}</CategoryTitle>
                  <ShortcutList>
                    {shortcuts.map((shortcut) => {
                      const display = mac ? shortcut.keys.mac : shortcut.keys.default

                      return (
                        <ShortcutRow key={shortcut.id}>
                          <ShortcutDescription>{shortcut.description}</ShortcutDescription>
                          <KeyGroup>
                            {parseKeyAlternatives(display).map((keys, index) => (
                              <Fragment key={keys.join('+')}>
                                {index > 0 && <Or>or</Or>}
                                {keys.map(name => (
                                  <Kbd key={name}>
                                    <KeyLabel name={name} icon={keyIcons[name]} />
                                  </Kbd>
                                ))}
                              </Fragment>
                            ))}
                          </KeyGroup>
                        </ShortcutRow>
                      )
                    })}
                  </ShortcutList>
                </CategoryGroup>
                {isReading && <MouseInReader hands={reader.mouse} keyIcons={keyIcons} />}
              </Fragment>
            )
          })}
        </ScrollArea>
        <Separator />
        <Footer>Shortcuts work when no text field is focused.</Footer>
      </StyledDialogContent>
    </Dialog>
  )
}

interface MouseInReaderProps {
  hands: readonly MouseHand[]
  keyIcons: Partial<Record<string, KeyIcon>>
}

function MouseInReader({ hands, keyIcons }: MouseInReaderProps) {
  return (
    <CategoryGroup>
      <CategoryTitle>With the mouse</CategoryTitle>
      <ShortcutList>
        {hands.map(({ effect, key, hand }) => (
          <ShortcutRow key={effect}>
            <ShortcutDescription>{effect}</ShortcutDescription>
            <KeyGroup>
              {key && <Kbd><KeyLabel name={key} icon={keyIcons[key]} /></Kbd>}
              <Hand>{hand}</Hand>
            </KeyGroup>
          </ShortcutRow>
        ))}
      </ShortcutList>
    </CategoryGroup>
  )
}

function KeyLabel({ name, icon }: { name: string; icon: KeyIcon | undefined }) {
  if (!icon) return <>{name}</>

  const Icon = icon.icon

  return <Icon size={14} role="img" aria-label={icon.label} />
}
