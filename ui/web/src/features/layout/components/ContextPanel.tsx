import { Button } from '@/shared/components/ui/button'
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/shared/components/ui/tooltip'
import styled, { css } from 'styled-components'
import { useEffect, useState, useRef } from 'react'
import { ListMusic, FileText, Info, Pencil, Users, X } from 'lucide-react'
import { NARROW_LAYOUT_QUERY, useContextPanelStore, type ContextPanelTab } from '../stores/context-panel-store'
import { Tabs, TabsList, TabsTrigger, TabsContent } from '@/shared/components/ui/tabs'
import { Separator } from '@/shared/components/ui/separator'
import { QueueTab } from './QueueTab'
import { LyricsTab } from './LyricsTab'
import { DetailsTab } from './DetailsTab'
import { PlayerBar } from './PlayerBar'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { useSpokenStore } from '@/features/player/stores/spoken-store'
import { useRadioStore } from '@/features/radio/stores/radio-store'
import { PartyPanel } from '@/features/party/components/PartyPanel'
import { usePartyViewAvailable } from '@/features/party/hooks/use-party-view'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'

const ExpandedTabs = styled(Tabs)`
  display: flex;
  flex: 1;
  flex-direction: column;
  overflow: hidden;
`

const FullWidthTabsList = styled(TabsList)`
  width: 100%;
`

const PanelTabTrigger = styled(TabsTrigger)`
  flex: 1;
  gap: 0.375rem;
  ${textRole('caption')}
  font-weight: 500;
  background: transparent !important;

  &[data-state="active"] {
    background: transparent !important;
  }

  &:hover {
    background: color-mix(in srgb, var(--color-foreground) 8%, transparent) !important;
  }
`

const TabLabel = styled.span`
  display: none;
  @media (min-width: 1280px) {
    display: inline;
  }
`

const PanelTabsContent = styled(TabsContent)<{ $scrollable?: boolean }>`
  margin-top: 0;
  min-height: 0;
  flex: 1;
  padding: 0.75rem;
  ${({ $scrollable }) => $scrollable && css`overflow-y: auto;`}
`

const PanelAside = styled.aside`
  position: relative;
  @media (max-width: 1023px) {
    position: absolute;
    inset: 0 0 0 auto;
    z-index: 20;
    max-width: calc(100% - 3.5rem);
    box-shadow: 0 4px 24px rgba(0, 0, 0, 0.4);
  }
  display: flex;
  height: 100%;
  flex-shrink: 0;
  flex-direction: column;
  border-left: 1px solid var(--color-border);
  background-color: var(--color-sidebar);
`

const ResizeContainer = styled.div`
  position: absolute;
  left: 0;
  top: 0;
  bottom: 0;
  width: 0.25rem;
  cursor: col-resize;
  z-index: 10;
`

const ResizeLine = styled.div`
  position: absolute;
  left: 0;
  top: 0;
  bottom: 0;
  width: 1px;
  background-color: var(--color-border);
  opacity: 0;
  transition: opacity 100ms ease-out;

  ${ResizeContainer}:hover & {
    opacity: 1;
  }
`

const ResizeHitArea = styled.div`
  position: absolute;
  left: 0;
  top: 0;
  bottom: 0;
  width: 0.25rem;
  transition: background-color 100ms ease-out;

  &:hover {
    background-color: color-mix(in srgb, var(--color-primary) 20%, transparent);
  }
`

const PanelHeader = styled.div`
  position: relative;
  display: flex;
  height: 2.5rem;
  align-items: center;
  justify-content: space-between;
  padding: 0 0.75rem;
`

const CompactLabel = styled.span`
  ${textRole('label')}
  color: var(--color-muted-foreground);
`

const HeaderActions = styled.div`
  position: relative;
  display: flex;
  align-items: center;
  gap: 0.5rem;
`

const TabBarWrapper = styled.div`
  padding: 0.5rem 0.75rem 0;
`

const TabContentZone = styled.div`
  display: flex;
  min-height: 0;
  flex: 1;
  flex-direction: column;
`

const MIN_WIDTH = 240
const MAX_WIDTH = 600
const SIDEBAR_WIDTH = 224 // w-56 = 14rem = 224px

function useMaxAvailableWidth() {
  const [available, setAvailable] = useState(() => window.innerWidth - SIDEBAR_WIDTH - MIN_WIDTH)
  useEffect(() => {
    const handleResize = () => setAvailable(window.innerWidth - SIDEBAR_WIDTH - MIN_WIDTH)
    window.addEventListener('resize', handleResize)
    return () => window.removeEventListener('resize', handleResize)
  }, [])
  return available
}

function ResizeHandle({ width, onWidthChange }: { width: number; onWidthChange: (width: number) => void }) {
  const handleMouseDown = (e: React.MouseEvent) => {
    e.preventDefault()
    const startX = e.clientX
    const startWidth = width

    const handleMouseMove = (moveEvent: MouseEvent) => {
      const next = Math.min(MAX_WIDTH, Math.max(MIN_WIDTH, startWidth + (startX - moveEvent.clientX)))
      onWidthChange(next)
    }

    const handleMouseUp = () => {
      document.removeEventListener('mousemove', handleMouseMove)
      document.removeEventListener('mouseup', handleMouseUp)
      document.body.style.cursor = ''
      document.body.style.userSelect = ''
    }

    document.body.style.cursor = 'col-resize'
    document.body.style.userSelect = 'none'
    document.addEventListener('mousemove', handleMouseMove)
    document.addEventListener('mouseup', handleMouseUp)
  }

  return (
    <ResizeContainer
      onMouseDown={handleMouseDown}
    >
      <ResizeLine />
      <ResizeHitArea />
    </ResizeContainer>
  )
}

const PARTY_TAB = 'party'

function isSavedTab(value: string): value is ContextPanelTab {
  return value === 'queue' || value === 'lyrics' || value === 'details' || value === 'info'
}

export function ContextPanel() {
  const { t } = useTranslation()
  const closeRef = useRef<HTMLButtonElement>(null)
  const panelRef = useRef<HTMLElement>(null)
  const hasCurrentTrack = usePlayerStore((s) => Boolean(s.currentTrack))
  const hasRadioStation = useRadioStore((s) => Boolean(s.activeStation))
  const hasBook = useSpokenStore((s) => s.item !== null)
  const mode = useContextPanelStore((s) => s.mode)
  const activeTab = useContextPanelStore((s) => s.activeTab)
  const isOpen = useContextPanelStore((s) => s.isOpen)
  const focusRequest = useContextPanelStore((s) => s.focusRequest)
  const handledFocusRequest = useRef(focusRequest)
  const returnFocusTo = useRef<Element | null>(null)
  const setOpen = useContextPanelStore((s) => s.setOpen)
  const width = useContextPanelStore((s) => s.width)
  const setActiveTab = useContextPanelStore((s) => s.setActiveTab)
  const setWidth = useContextPanelStore((s) => s.setWidth)
  const showsParty = useContextPanelStore((s) => s.showsParty)
  const openParty = useContextPanelStore((s) => s.openParty)
  const partyAvailable = usePartyViewAvailable()
  const shownTab = showsParty && partyAvailable ? PARTY_TAB : activeTab

  // Initialize notification fetching

  useEffect(() => {
    const narrow = window.matchMedia(NARROW_LAYOUT_QUERY)
    const closeWhenConstrained = () => { if (narrow.matches) setOpen(false) }
    closeWhenConstrained()
    narrow.addEventListener('change', closeWhenConstrained)
    return () => narrow.removeEventListener('change', closeWhenConstrained)
  }, [setOpen])

  // On a narrow screen the panel covers the page, so an open the user asked for moves focus to the
  // close button, and closing the panel returns it. An open without a focus request leaves focus
  // where it is: an open notification pane closes when focus leaves it.
  useEffect(() => {
    if (focusRequest === handledFocusRequest.current) return
    handledFocusRequest.current = focusRequest
    const narrow = window.matchMedia(NARROW_LAYOUT_QUERY).matches
    if (!isOpen || !narrow || panelRef.current?.contains(document.activeElement)) return
    returnFocusTo.current = document.activeElement
    closeRef.current?.focus()
  }, [focusRequest, isOpen])

  useEffect(() => {
    if (isOpen) return
    const target = returnFocusTo.current
    returnFocusTo.current = null
    if (target instanceof HTMLElement && target.isConnected) target.focus()
  }, [isOpen])

  const maxAvailable = useMaxAvailableWidth()
  const effectiveMax = Math.max(MIN_WIDTH, Math.min(MAX_WIDTH, maxAvailable))

  if (!isOpen) return null

  // Compact mode uses fixed width, resizable only in expanded
  const panelWidth = mode === 'compact' ? 280 : Math.min(width, effectiveMax)

  return (
    <PanelAside ref={panelRef} style={{ width: panelWidth }} onKeyDown={(event) => {
      if (event.key === 'Escape') { event.stopPropagation(); setOpen(false) }
    }}>
      {mode !== 'compact' && <ResizeHandle width={width} onWidthChange={(w) => setWidth(Math.min(w, effectiveMax))} />}

      <PanelHeader>
        {mode === 'compact' ? (
          <CompactLabel>Now Playing</CompactLabel>
        ) : (
          <div />
        )}
        <HeaderActions>
          <TooltipProvider delayDuration={300}>
            <Tooltip>
              <TooltipTrigger asChild>
                <Button ref={closeRef} variant="ghost" size="icon-xs" aria-label="Close context panel" onClick={() => setOpen(false)}>
                  <X size={14} />
                </Button>
              </TooltipTrigger>
              <TooltipContent>Close context panel</TooltipContent>
            </Tooltip>
          </TooltipProvider>
        </HeaderActions>
      </PanelHeader>

      <Separator />

      <ExpandedTabs value={shownTab} onValueChange={(v) => {
        if (v === PARTY_TAB) openParty()
        else if (isSavedTab(v)) setActiveTab(v)
      }}>
        <TabBarWrapper>
          <FullWidthTabsList variant="line">
            <PanelTabTrigger value="queue" aria-label="Queue">
              <ListMusic size={12} />
              <TabLabel>Queue</TabLabel>
            </PanelTabTrigger>
            <PanelTabTrigger value="lyrics" aria-label="Lyrics">
              <FileText size={12} />
              <TabLabel>Lyrics</TabLabel>
            </PanelTabTrigger>
            <PanelTabTrigger value="details" aria-label="Details">
              <Info size={12} />
              <TabLabel>Details</TabLabel>
            </PanelTabTrigger>
            <PanelTabTrigger value="info" aria-label="Edit">
              <Pencil size={12} />
              <TabLabel>Edit</TabLabel>
            </PanelTabTrigger>
            {partyAvailable && (
              <PanelTabTrigger value={PARTY_TAB} aria-label={t('party.tab')}>
                <Users size={12} />
                <TabLabel>{t('party.tab')}</TabLabel>
              </PanelTabTrigger>
            )}
          </FullWidthTabsList>
        </TabBarWrapper>

        <TabContentZone>
          <PanelTabsContent value="queue" $scrollable>
            <QueueTab />
          </PanelTabsContent>
          <PanelTabsContent value="lyrics">
            <LyricsTab />
          </PanelTabsContent>
          <PanelTabsContent value="details" $scrollable>
            <DetailsTab />
          </PanelTabsContent>
          <PanelTabsContent value="info" $scrollable>
            <DetailsTab />
          </PanelTabsContent>
          {partyAvailable && (
            <PanelTabsContent value={PARTY_TAB} $scrollable>
              <PartyPanel />
            </PanelTabsContent>
          )}
        </TabContentZone>
      </ExpandedTabs>

      {mode !== 'compact' && !hasCurrentTrack && !hasRadioStation && !hasBook && (
        <>
          <Separator />
          <PlayerBar />
        </>
      )}
    </PanelAside>
  )
}
