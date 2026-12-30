import { useState, type ReactNode } from 'react'
import { Ellipsis, Gauge, Moon, TableOfContents, type LucideIcon } from 'lucide-react'
import styled from 'styled-components'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/shared/components/ui/dropdown-menu'
import { Popover, PopoverContent, PopoverTrigger } from '@/shared/components/ui/popover'
import { Sheet, SheetContent, SheetHeader, SheetTitle } from '@/shared/components/ui/sheet'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { useSleepMinutes } from '../hooks/use-sleep-minutes'
import { backToMusic } from '../services/spoken-controls'
import { usePlayerStore } from '../stores/player-store'
import { shownRate, useSpokenStore } from '../stores/spoken-store'
import { PlayerBarButton } from './PlayerBarButton'
import { SpokenPanel, type SpokenPanelName } from './SpokenPanels'
import { EqualizerEntry } from './VolumeControls'

const PanelTitle = styled.h2`
  ${textRole('body')}
  font-weight: 600;
  margin: 0 0 var(--space-sm);
`

const SheetBody = styled.div`
  padding: 0 var(--space-md) var(--space-lg);
`

const MoreMenu = styled(DropdownMenuContent)`
  min-width: 14rem;
`

interface SpokenTool {
  name: SpokenPanelName
  icon: LucideIcon
  title: string
  /** The title with what is chosen. */
  state: string
  on: boolean
}

function useSpokenTools(): SpokenTool[] {
  const { t } = useTranslation()
  const rate = useSpokenStore(shownRate)
  const sleep = useSpokenStore(state => state.sleep)
  const hasChapters = useSpokenStore(state => (state.item?.chapters.length ?? 0) > 0)
  const minutes = useSleepMinutes()
  const sleepState = minutes !== null
    ? t('player.spoken.sleep.minutesLeft', { count: minutes })
    : t(sleep === null ? 'player.spoken.sleep.title' : 'player.spoken.sleep.untilChapterEnd')

  return [
    {
      name: 'speed',
      icon: Gauge,
      title: t('player.spoken.speed.title'),
      state: t('player.spoken.speed.hint', { rate }),
      on: rate !== 1,
    },
    ...(hasChapters
      ? [{
          name: 'chapters' as const,
          icon: TableOfContents,
          title: t('player.spoken.chapters.title'),
          state: t('player.spoken.chapters.title'),
          on: false,
        }]
      : []),
    { name: 'sleep', icon: Moon, title: t('player.spoken.sleep.title'), state: sleepState, on: sleep !== null },
  ]
}

function SpokenToolButton({ name, icon: Icon, title, state, on }: SpokenTool) {
  const [open, setOpen] = useState(false)

  return (
    <Popover open={open} onOpenChange={setOpen}>
      <PlayerBarButton
        label={state}
        on={on}
        wrap={(button: ReactNode) => <PopoverTrigger asChild>{button}</PopoverTrigger>}
      >
        <Icon size={16} />
      </PlayerBarButton>
      <PopoverContent side="top" aria-label={title}>
        <PanelTitle>{title}</PanelTitle>
        <SpokenPanel name={name} onDone={() => setOpen(false)} />
      </PopoverContent>
    </Popover>
  )
}

/** Speed, chapters and the sleep timer, each as a button with its panel. */
export function SpokenToolButtons() {
  return useSpokenTools().map(tool => <SpokenToolButton key={tool.name} {...tool} />)
}

/** The same behind one button, for a bar without room for them. */
export function SpokenMoreMenu() {
  const { t } = useTranslation()
  const tools = useSpokenTools()
  const hasSong = usePlayerStore(state => state.currentTrack !== null)
  const [panel, setPanel] = useState<SpokenTool | null>(null)

  return (
    <>
      <DropdownMenu>
        <PlayerBarButton
          label={t('player.spoken.more')}
          on={tools.some(({ on }) => on)}
          wrap={(button: ReactNode) => <DropdownMenuTrigger asChild>{button}</DropdownMenuTrigger>}
        >
          <Ellipsis size={16} />
        </PlayerBarButton>
        <MoreMenu align="end" side="top">
          {tools.map(tool => (
            <DropdownMenuItem key={tool.name} onSelect={() => setPanel(tool)}>{tool.state}</DropdownMenuItem>
          ))}
          <DropdownMenuSeparator />
          {hasSong && (
            <DropdownMenuItem onSelect={() => { backToMusic() }}>{t('player.spoken.backToMusic')}</DropdownMenuItem>
          )}
          <EqualizerEntry />
        </MoreMenu>
      </DropdownMenu>
      <Sheet open={panel !== null} onOpenChange={open => { if (!open) setPanel(null) }}>
        <SheetContent side="bottom" aria-describedby={undefined}>
          <SheetHeader>
            <SheetTitle>{panel?.title}</SheetTitle>
          </SheetHeader>
          <SheetBody>
            {panel !== null && <SpokenPanel name={panel.name} onDone={() => setPanel(null)} />}
          </SheetBody>
        </SheetContent>
      </Sheet>
    </>
  )
}
