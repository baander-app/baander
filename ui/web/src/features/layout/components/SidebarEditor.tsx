import { useDraft } from '@/shared/drafts/use-draft'
import { useLiveCoordinator } from '@/shared/live/context'
import { captureOwnership, isCurrentOwnership } from '@/shared/live/ownership'
import { arrayMove } from '@dnd-kit/sortable'
import styled from 'styled-components'
import { useCallback, useState, useEffect, useRef } from 'react'
import { flushSync } from 'react-dom'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { apiPath } from '@/shared/api-client/api-path'
import { hasDownloadBridge } from '@/features/downloads/services/download-bridge'
import { useSidebarStore, type SidebarItemData } from '../stores/sidebar-store'
import { MEDIA_TYPE_LABELS, useMediaModeStore, type MediaType } from '../stores/media-mode-store'
import { useOfferedMediaTypes } from '../hooks/use-offered-media-types'
import { useSidebarConfig } from '../hooks/use-sidebar-config'
import { type MediaSidebarSchema, type SidebarSection } from '../schemas/types'
import { getSidebarIcon, SIDEBAR_ICONS } from '../schemas/icons'
import { DOWNLOADS_ROUTE } from '../schemas/yours-section'
import { Button } from '@/shared/components/ui/button'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/shared/components/ui/dialog'
import { Input } from '@/shared/components/ui/input'
import { Select, SelectTrigger, SelectValue, SelectContent, SelectItem } from '@/shared/components/ui/select'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { ChevronDown, ChevronRight, ChevronUp, Plus, Trash2 } from 'lucide-react'
import { focusVisibleRing, textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'

const ICON_OPTIONS = Object.keys(SIDEBAR_ICONS).map((key) => ({
  value: key,
  label: key,
}))

const TYPE_OPTIONS = [
  { value: 'page_link', label: 'Page link' },
  { value: 'smart_filter', label: 'Smart filter' },
  { value: 'panel_action', label: 'Panel action' },
] as const

const EditorDialogContent = styled(DialogContent)`
  @media (min-width: 640px) {
    max-width: 28rem;
  }
`

const EditorSkeleton = styled(Skeleton)`
  height: 2.5rem;
  width: 100%;
  border-radius: var(--radius-md);
`

const SmallSelectTrigger = styled(SelectTrigger)`
  height: 1.75rem;
  flex: 1;
  ${textRole('body-sm')}
`

const Notice = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
`

const NoticeText = styled.p`
  flex: 1 1 100%;
  margin: 0;
`

const ErrorText = styled(NoticeText)`
  color: var(--color-destructive);
`

const SectionList = styled.div`
  max-height: 50dvh;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
`

const SectionCard = styled.div`
  border-radius: var(--radius-lg);
  border: 1px solid color-mix(in srgb, var(--color-border) 50%, transparent);
`

const SectionHeader = styled.button`
  display: flex;
  width: 100%;
  align-items: center;
  gap: 0.5rem;
  padding: 0.5rem 0.75rem;
  text-align: left;
  ${textRole('label')}
  color: var(--color-muted-foreground);
  background: none;
  border: none;
  border-radius: var(--radius-lg);
  cursor: pointer;
  ${focusVisibleRing}
  &:focus-visible { outline-offset: -2px; }

  &:hover {
    color: var(--color-foreground);
  }
`

const SectionItemCount = styled.span`
  margin-left: auto;
  ${textRole('caption')}
  font-variant-numeric: tabular-nums;
  color: var(--color-muted-foreground);
`

const SectionItems = styled.div`
  padding: 0 0.5rem 0.5rem;

  & > * + * {
    margin-top: 0.125rem;
  }
`

const ItemRow = styled.div`
  display: flex;
  align-items: center;
  gap: 0.5rem;
  border-radius: var(--radius-md);
  background-color: color-mix(in srgb, var(--color-secondary) 50%, transparent);
  padding: 0.375rem 0.5rem;
`

const ItemIconWrapper = styled.span`
  flex-shrink: 0;
  color: var(--color-muted-foreground);
  display: inline-flex;

  & > svg {
    width: 0.75rem;
    height: 0.75rem;
  }
`

const ItemLabel = styled(ContentText)`
  flex: 1;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-weight: 500;
  color: var(--color-foreground);
`

const ItemType = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const ItemButton = styled(Button).attrs({ type: 'button', variant: 'ghost', size: 'icon-xs' })`
  color: var(--color-muted-foreground);
`

const RemoveButton = styled(ItemButton)`
  &:hover {
    color: var(--color-destructive);
  }
`

const AddFormWrapper = styled.div`
  margin-top: 0.25rem;
  border-radius: var(--radius-md);
  background-color: color-mix(in srgb, var(--color-secondary) 30%, transparent);
  padding: 0.5rem;

  & > * + * {
    margin-top: 0.5rem;
  }
`

const AddFormRow = styled.div`
  display: flex;
  gap: 0.5rem;
`

const AddFormActions = styled.div`
  display: flex;
  gap: 0.5rem;
`

const AddItemButton = styled.button`
  display: flex;
  width: 100%;
  align-items: center;
  gap: 0.25rem;
  border-radius: var(--radius-md);
  padding: 0.25rem 0.5rem;
  ${textRole('caption')}
  color: var(--color-muted-foreground);
  background: none;
  border: none;
  cursor: pointer;
  ${focusVisibleRing}
  &:focus-visible { outline-offset: -2px; }

  &:hover {
    color: var(--color-foreground);
  }
`

const LoadingSkeletons = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
`

function itemKind(item: SidebarItemData): string {
  if (item.config?.route === DOWNLOADS_ROUTE && !hasDownloadBridge()) return 'Desktop app only'
  if (item.type === 'page_link') return 'Link'
  return item.type === 'smart_filter' ? 'Smart' : 'Action'
}

/** An edit that takes away the control that has the focus passes the focus on within the section. */
function editInSection(
  control: HTMLElement,
  edit: () => void,
  next: (card: Element) => HTMLElement | null | undefined,
): void {
  const card = control.closest('[data-section]')
  flushSync(edit)
  if (card) next(card)?.focus()
}

/** Where leaving a media type leads: to another media type, or out of the editor. */
type Destination = MediaType | 'closed'

export function SidebarEditor() {
  const isEditorOpen = useSidebarStore((state) => state.isEditorOpen)
  return isEditorOpen ? <SidebarEditorDialog /> : null
}

/** Mounted only while the editor is open, so every opening starts at the media type of the page. */
function SidebarEditorDialog() {
  const setEditorOpen = useSidebarStore((state) => state.setEditorOpen)
  const offered = useOfferedMediaTypes()
  const [media, setMedia] = useState(() => useMediaModeStore.getState().activeMedia)
  const [unsaved, setUnsaved] = useState(false)
  const [destination, setDestination] = useState<Destination | null>(null)
  const opener = useRef<Element | null>(null)
  const keepEditing = useRef<HTMLButtonElement>(null)
  const asks = destination !== null && unsaved

  const takeUnsaved = useCallback((next: boolean) => {
    setUnsaved(next)
    if (!next) setDestination(null)
  }, [])
  const leaveTo = (next: Destination) => {
    setDestination(null)
    if (next === 'closed') setEditorOpen(false)
    else setMedia(next)
  }
  const requestLeave = (next: Destination) => {
    if (unsaved) setDestination(next)
    else leaveTo(next)
  }
  const requestClose = () => {
    if (asks) setDestination(null)
    else requestLeave('closed')
  }

  return (
    <Dialog open onOpenChange={(open) => { if (!open) requestClose() }}>
      <EditorDialogContent
        onOpenAutoFocus={() => { opener.current = document.activeElement }}
        onCloseAutoFocus={(event) => {
          event.preventDefault()
          if (opener.current instanceof HTMLElement) opener.current.focus()
        }}
      >
        <DialogHeader>
          <DialogTitle>Customize sidebar</DialogTitle>
          <DialogDescription>
            Choose what the sidebar lists for each media type, and in which order.
          </DialogDescription>
        </DialogHeader>

        <Select value={media} onValueChange={(value) => requestLeave(value as MediaType)}>
          <SelectTrigger aria-label="Media type">
            <SelectValue />
          </SelectTrigger>
          <SelectContent
            onCloseAutoFocus={(event) => {
              if (!keepEditing.current) return
              event.preventDefault()
              keepEditing.current.focus()
            }}
          >
            {offered.map((type) => (
              <SelectItem key={type} value={type}>{MEDIA_TYPE_LABELS[type]}</SelectItem>
            ))}
          </SelectContent>
        </Select>

        {asks && (
          <Notice role="alert">
            <NoticeText>Your changes to {MEDIA_TYPE_LABELS[media]} are not saved.</NoticeText>
            <Button ref={keepEditing} size="sm" variant="outline" autoFocus onClick={() => setDestination(null)}>
              Keep editing
            </Button>
            <Button size="sm" variant="destructive" onClick={() => leaveTo(destination)}>
              Discard changes
            </Button>
          </Notice>
        )}

        <MediaSidebar key={media} media={media} onUnsavedChange={takeUnsaved} />
      </EditorDialogContent>
    </Dialog>
  )
}

interface MediaSidebarProps {
  media: MediaType
  onUnsavedChange: (unsaved: boolean) => void
}

/**
 * Offers a media type's sections once the server has answered them: saving anything else would
 * replace the member's own. The form then stays, with its edits, whatever a later read brings.
 */
function MediaSidebar({ media, onUnsavedChange }: MediaSidebarProps) {
  const { read, retry } = useSidebarConfig(media)
  const [offered, setOffered] = useState(read === 'succeeded')
  if (read === 'succeeded' && !offered) setOffered(true)

  if (offered) return <SidebarEditorForm media={media} onUnsavedChange={onUnsavedChange} />

  if (read === undefined) {
    return (
      <LoadingSkeletons role="status" aria-label="Loading the sidebar">
        {Array.from({ length: 6 }).map((_, i) => (
          <EditorSkeleton key={i} />
        ))}
      </LoadingSkeletons>
    )
  }

  return (
    <Notice role="alert">
      <ErrorText>The sidebar could not be loaded.</ErrorText>
      <Button size="sm" variant="ghost" onClick={retry}>Try again</Button>
    </Notice>
  )
}

function SidebarEditorForm({ media, onUnsavedChange }: MediaSidebarProps) {
  const setEditorOpen = useSidebarStore((state) => state.setEditorOpen)
  const setSchema = useSidebarStore((state) => state.setSchema)
  const serverSections = useSidebarStore((state) => state.schemas[media].sections)
  const read = useSidebarStore((state) => state.reads[media])
  const coordinator = useLiveCoordinator()
  const draft = useDraft({ identity: `sidebar:${media}`, initialData: { sections: serverSections } })
  const editingSections = draft.values.sections ?? []
  const editRevision = useRef(0)
  const setEditingSections = (update: SidebarSection[] | ((sections: SidebarSection[]) => SidebarSection[])) => {
    editRevision.current++
    draft.updateField('sections', typeof update === 'function' ? update(editingSections) : update)
  }
  const receive = draft.receive
  const revokeAccess = draft.revokeAccess
  useEffect(() => {
    if (read === 'refused') revokeAccess()
    else if (read === 'succeeded') receive({ sections: serverSections })
  }, [serverSections, receive, revokeAccess, read])
  const unsaved = draft.dirty.size > 0
  useEffect(() => {
    onUnsavedChange(unsaved)
    return () => onUnsavedChange(false)
  }, [onUnsavedChange, unsaved])
  const mounted = useRef(false)
  useEffect(() => {
    mounted.current = true
    return () => { mounted.current = false }
  }, [])
  const [isSaving, setIsSaving] = useState(false)
  const [requestFailed, setRequestFailed] = useState(false)
  const [collapsedSections, setCollapsedSections] = useState<Set<string>>(new Set())
  const [showAddForm, setShowAddForm] = useState<string | null>(null) // section id
  const [newLabel, setNewLabel] = useState('')
  const [newIcon, setNewIcon] = useState('home')
  const [newType, setNewType] = useState<SidebarItemData['type']>('page_link')
  const [newRoute, setNewRoute] = useState('/')

  const toggleCollapse = (sectionId: string) => {
    setCollapsedSections((prev) => {
      const next = new Set(prev)
      if (next.has(sectionId)) {
        next.delete(sectionId)
      } else {
        next.add(sectionId)
      }
      return next
    })
  }

  const updateItems = (sectionId: string, update: (items: SidebarItemData[]) => SidebarItemData[]) => {
    setEditingSections((prev) => prev.map((s) => s.id === sectionId ? { ...s, items: update(s.items) } : s))
  }

  const handleDeleteItem = (control: HTMLElement, sectionId: string, index: number) => {
    editInSection(control, () => {
      updateItems(sectionId, (items) => items.filter((_, i) => i !== index))
    }, (card) => {
      const buttons = card.querySelectorAll<HTMLElement>('[data-remove-item]')
      return buttons[Math.min(index, buttons.length - 1)] ?? card.querySelector('[data-add-item], input')
    })
  }

  const handleMoveItem = (control: HTMLButtonElement, sectionId: string, from: number, to: number) => {
    editInSection(control, () => {
      updateItems(sectionId, (items) => arrayMove(items, from, to))
    }, () => control.disabled ? control.parentElement?.querySelector<HTMLElement>('button:enabled') : control)
  }

  const closeAddForm = (control: HTMLElement, edit?: () => void) => {
    editInSection(control, () => {
      edit?.()
      setShowAddForm(null)
    }, (card) => card.querySelector<HTMLElement>('[data-add-item]'))
  }

  const newItemComplete = newLabel.trim() !== '' && (newType === 'panel_action' || newRoute.trim() !== '')

  const handleAddItem = (control: HTMLElement, sectionId: string) => {
    if (!newItemComplete) return
    const item: SidebarItemData = {
      id: `${newType}-${crypto.randomUUID()}`,
      type: newType,
      label: newLabel.trim(),
      icon: newIcon,
      config: newType === 'panel_action' ? { tab: 'queue' } : { route: newRoute.trim() },
    }

    closeAddForm(control, () => {
      updateItems(sectionId, (items) => [...items, item])
      setNewLabel('')
      setNewIcon('home')
      setNewType('page_link')
      setNewRoute('/')
    })
  }

  const takeAnswer = (answer: MediaSidebarSchema | undefined) => {
    if (answer?.mediaType) setSchema(media, answer)
  }

  const handleSave = async () => {
    const submission = draft.beginSave()
    if (!submission) return
    const owner = captureOwnership()
    const revision = editRevision.current
    const release = coordinator?.beginMutation(['preferences'])
    setIsSaving(true)
    setRequestFailed(false)
    try {
      const res = await AXIOS_INSTANCE.put(apiPath`/api/user/sidebar-config/${media}`, submission.values)
      if (!isCurrentOwnership(owner)) return
      if (mounted.current) draft.completeSave(submission)
      takeAnswer(res.data?.data)
      if (mounted.current && revision === editRevision.current) setEditorOpen(false)
    } catch {
      if (!mounted.current || !isCurrentOwnership(owner)) return
      draft.failSave(submission)
      setRequestFailed(true)
    } finally {
      release?.()
      if (mounted.current && isCurrentOwnership(owner)) setIsSaving(false)
    }
  }

  const handleReset = async () => {
    const owner = captureOwnership()
    const revision = editRevision.current
    const release = coordinator?.beginMutation(['preferences'])
    setIsSaving(true)
    setRequestFailed(false)
    try {
      const res = await AXIOS_INSTANCE.delete(apiPath`/api/user/sidebar-config/${media}`)
      if (!isCurrentOwnership(owner)) return
      const schema = res.data?.data as MediaSidebarSchema | undefined
      takeAnswer(schema)
      if (mounted.current && revision === editRevision.current) {
        draft.resetToServer({ sections: schema?.sections ?? [] })
      }
    } catch {
      if (mounted.current && isCurrentOwnership(owner)) setRequestFailed(true)
    } finally {
      release?.()
      if (mounted.current && isCurrentOwnership(owner)) setIsSaving(false)
    }
  }

  return (
    <>
      {draft.status === 'conflict' && (
        <Notice role="alert">
          <NoticeText>The sidebar changed elsewhere. Choose which version to keep.</NoticeText>
          <Button size="sm" variant="outline" onClick={() => draft.resolveConflict('local')}>Keep my edits</Button>
          <Button size="sm" variant="outline" onClick={() => draft.resolveConflict('server')}>Use server version</Button>
        </Notice>
      )}
      {draft.status === 'unavailable' && (
        <Notice role="alert">
          <ErrorText>This sidebar is unavailable. Your edits are preserved.</ErrorText>
        </Notice>
      )}
      {requestFailed && (
        <Notice role="alert">
          <ErrorText>The sidebar could not be saved. Try again.</ErrorText>
        </Notice>
      )}

      <SectionList>
        {editingSections.map((section) => {
          const isCollapsed = collapsedSections.has(section.id)
          return (
            <SectionCard key={section.id} data-section>
              {/* Section header */}
              <SectionHeader
                type="button"
                aria-expanded={!isCollapsed}
                onClick={() => toggleCollapse(section.id)}
              >
                {isCollapsed ? <ChevronRight size={12} /> : <ChevronDown size={12} />}
                {section.label}
                <SectionItemCount>{section.items.length}</SectionItemCount>
              </SectionHeader>

              {/* Section items */}
              {!isCollapsed && (
                <SectionItems>
                  {section.items.map((item, index) => {
                    const ItemIcon = getSidebarIcon(item.icon)
                    return (
                      <ItemRow key={item.id}>
                        <ItemIconWrapper><ItemIcon size={12} /></ItemIconWrapper>
                        <ItemLabel textRole="body-sm" text={item.label} />
                        <ItemType>
                          {itemKind(item)}
                        </ItemType>
                        <ItemButton
                          onClick={(event) => handleMoveItem(event.currentTarget, section.id, index, index - 1)}
                          disabled={index === 0}
                          aria-label={`Move ${item.label} up`}
                        >
                          <ChevronUp />
                        </ItemButton>
                        <ItemButton
                          onClick={(event) => handleMoveItem(event.currentTarget, section.id, index, index + 1)}
                          disabled={index === section.items.length - 1}
                          aria-label={`Move ${item.label} down`}
                        >
                          <ChevronDown />
                        </ItemButton>
                        <RemoveButton
                          data-remove-item
                          onClick={(event) => handleDeleteItem(event.currentTarget, section.id, index)}
                          aria-label={`Remove ${item.label}`}
                        >
                          <Trash2 />
                        </RemoveButton>
                      </ItemRow>
                    )
                  })}

                  {/* Add to this section */}
                  {showAddForm === section.id ? (
                    <AddFormWrapper>
                      <Input
                        placeholder="Label"
                        value={newLabel}
                        onChange={(e) => setNewLabel(e.target.value)}
                        autoFocus
                      />
                      <AddFormRow>
                        <Select value={newType} onValueChange={(value) => setNewType(value as SidebarItemData['type'])}>
                          <SmallSelectTrigger aria-label="Type">
                            <SelectValue />
                          </SmallSelectTrigger>
                          <SelectContent>
                            {TYPE_OPTIONS.map((opt) => (
                              <SelectItem key={opt.value} value={opt.value}>{opt.label}</SelectItem>
                            ))}
                          </SelectContent>
                        </Select>
                        <Select value={newIcon} onValueChange={setNewIcon}>
                          <SmallSelectTrigger aria-label="Icon">
                            <SelectValue />
                          </SmallSelectTrigger>
                          <SelectContent>
                            {ICON_OPTIONS.map((opt) => (
                              <SelectItem key={opt.value} value={opt.value}>{opt.label}</SelectItem>
                            ))}
                          </SelectContent>
                        </Select>
                      </AddFormRow>
                      {newType !== 'panel_action' && (
                        <Input
                          placeholder="Route (e.g. /albums)"
                          value={newRoute}
                          onChange={(e) => setNewRoute(e.target.value)}
                        />
                      )}
                      <AddFormActions>
                        <Button size="sm" onClick={(event) => handleAddItem(event.currentTarget, section.id)} disabled={!newItemComplete}>
                          Add
                        </Button>
                        <Button size="sm" variant="ghost" onClick={(event) => closeAddForm(event.currentTarget)}>
                          Cancel
                        </Button>
                      </AddFormActions>
                    </AddFormWrapper>
                  ) : (
                    <AddItemButton
                      type="button"
                      data-add-item
                      aria-label={`Add item to ${section.label}`}
                      onClick={() => setShowAddForm(section.id)}
                    >
                      <Plus size={10} />
                      Add item
                    </AddItemButton>
                  )}
                </SectionItems>
              )}
            </SectionCard>
          )
        })}
      </SectionList>

      <DialogFooter>
        <Button size="sm" variant="ghost" onClick={handleReset} disabled={isSaving || draft.status === 'unavailable'}>
          Reset
        </Button>
        <Button size="sm" onClick={handleSave} disabled={isSaving || !draft.canSave}>
          {isSaving ? 'Saving…' : 'Save changes'}
        </Button>
      </DialogFooter>
    </>
  )
}
