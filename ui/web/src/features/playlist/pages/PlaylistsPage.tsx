import { capturePrincipal, isCurrentOwnership } from '@/shared/live/ownership'
import { usePostPlaylistStore, useDeletePlaylistDestroy } from '@/features/playlist/hooks/use-playlist-mutations'
import { useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import styled from 'styled-components'
import { interactiveTransition, noTextSelection, textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { usePlaylistIndex } from '../hooks/use-playlist-index'
import { SmartPlaylistEditor, type SmartRule } from '../components/SmartPlaylistEditor'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { Badge } from '@/shared/components/ui/badge'
import { Button } from '@/shared/components/ui/button'
import { LoadFailure } from '@/shared/components/LoadFailure'
import { Input } from '@/shared/components/ui/input'
import { ConfirmDialog } from '@/shared/components/confirm-dialog'
import { Plus, Trash2 } from 'lucide-react'
import { toast } from 'sonner'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import { PLAYLIST_DESCRIPTION_MAX_LENGTH, PLAYLIST_NAME_MAX_LENGTH } from '../lib/playlist-limits'

const PageContainer = styled.div`
  display: flex;
  flex-direction: column;
  height: 100%;
`

const ContentArea = styled.div`
  flex: 1;
  overflow-y: auto;
  background-color: color-mix(in srgb, var(--color-card) 50%, transparent);
`

const PageHeader = styled.div`
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 1rem;
`

const PageTitle = styled.h1`
  ${textRole('title-lg')}
`

const CreateForm = styled.div`
  border-bottom: 1px solid var(--color-border);
  padding: 0 0.75rem 0.75rem;
`

const CreateFormInner = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
`

const SmartToggle = styled.button<{ $active: boolean }>`
  border-radius: var(--radius-md);
  padding: 0.25rem 0.5rem;
  ${textRole('body-sm')}
  border: none;
  cursor: pointer;
  transition: background-color 0.15s, color 0.15s;
  background: ${({ $active }) =>
    $active ? 'color-mix(in srgb, var(--color-primary) 10%, transparent)' : 'transparent'};
  color: ${({ $active }) =>
    $active ? 'var(--color-accent-text)' : 'var(--color-muted-foreground)'};

  &:hover {
    background-color: ${({ $active }) =>
      $active
        ? 'color-mix(in srgb, var(--color-primary) 10%, transparent)'
        : 'color-mix(in srgb, var(--color-highlight) 50%, transparent)'};
  }
`

const ActionRow = styled.div`
  display: flex;
  gap: 0.25rem;
`

const ItemsArea = styled.div`
  flex: 1;
  overflow-y: auto;
  padding: 0 0.5rem;
`

const SkeletonList = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
`

const EmptyState = styled.div`
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 0.5rem;
  padding: 3rem 1rem;
`

const EmptyText = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
  text-align: center;
`

const PlaylistList = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.125rem;
`

const PlaylistItem = styled.div`
  ${noTextSelection}
  display: flex;
  align-items: center;
  border-radius: var(--radius-md);
  padding: 0.5rem 0.75rem;
  color: var(--color-muted-foreground);
  ${interactiveTransition(['background-color', 'color'])}

  &:hover {
    background-color: color-mix(in srgb, var(--color-highlight) 50%, transparent);
    color: var(--color-highlight-foreground);
  }
`

const PlaylistLink = styled(Link)`
  min-width: 0;
  flex: 1;
  text-align: left;
  text-decoration: none;
  color: inherit;
`

const NameRow = styled.div`
  display: flex;
  align-items: center;
  gap: 0.5rem;
  min-width: 0;
`

const SharedBadge = styled(Badge)`
  height: auto;
  min-height: 1rem;
  padding: 0 0.375rem;
  ${textRole('caption', { dense: true })}
`

const PlaylistName = styled(ContentText)`
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-weight: 500;
`

const PlaylistMeta = styled.p`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const DeleteButton = styled(Button).attrs({ variant: 'ghost', size: 'icon-xs' })`
  color: var(--color-muted-foreground);

  &:hover {
    color: var(--color-destructive);
  }

  /* A pointer finds it on the row under it. The keyboard and touch have no such row. */
  @media (hover: hover) {
    opacity: 0;

    ${PlaylistItem}:hover &,
    ${PlaylistItem}:focus-within & {
      opacity: 1;
    }
  }
`

const SmallInput = styled(Input)`
  height: 1.75rem;
  ${textRole('body-sm')}
`

const SmartToggleRow = styled.div`
  display: flex;
  align-items: center;
  gap: 0.5rem;
`

export function PlaylistsPage() {
  const [showCreate, setShowCreate] = useState(false)
  const [newName, setNewName] = useState('')
  const [newDescription, setNewDescription] = useState('')
  const [isSmart, setIsSmart] = useState(false)
  const [smartRules, setSmartRules] = useState<SmartRule[]>([])
  const draftRevision = useRef(0)
  // The playlist stays named while the closed dialog fades out.
  const [deleting, setDeleting] = useState<{ publicId: string; name: string } | null>(null)
  const [confirmingDelete, setConfirmingDelete] = useState(false)
  const { data, isPending: isLoading, isLoadingError, refetch } = usePlaylistIndex()
  const createPlaylist = usePostPlaylistStore()
  const deletePlaylist = useDeletePlaylistDestroy()

  const viewerPublicId = useAuthStore((s) => s.user?.publicId)

  const items = data?.data

  const handleCreate = async () => {
    if (!newName.trim()) return
    const submittedRevision = draftRevision.current
    const owner = capturePrincipal()
    try {
      await createPlaylist.mutateAsync({
        data: {
          name: newName.trim(),
          description: newDescription.trim() || null,
          isPublic: false,
          isCollaborative: false,
          isSmart,
          smartRules: isSmart
            ? smartRules.map((r) => ({ field: r.field, operator: r.operator, value: r.value }))
            : [],
        },
      })
      if (!isCurrentOwnership(owner)) return
      toast.success(isSmart ? 'Smart playlist created' : 'Playlist created')
      if (draftRevision.current !== submittedRevision) return
      setShowCreate(false)
      setNewName('')
      setNewDescription('')
      setIsSmart(false)
      setSmartRules([])
    } catch (failure: unknown) {
      if (!isCurrentOwnership(owner)) return
      toast.error(parseApiError(failure, 'Failed to create playlist').message)
    }
  }

  const handleDelete = async (publicId: string) => {
    const owner = capturePrincipal()
    try {
      await deletePlaylist.mutateAsync({ publicId })
      if (!isCurrentOwnership(owner)) return
      toast.success('Playlist deleted')
    } catch {
      if (!isCurrentOwnership(owner)) return
      toast.error('Failed to delete playlist')
    }
  }

  return (
    <PageContainer>
      <ContentArea>
        <PageHeader>
          <PageTitle>Playlists</PageTitle>
          <Button
            variant="ghost"
            size="icon-xs"
            onClick={() => {
              draftRevision.current++
              setShowCreate(!showCreate)
            }}
            aria-label="Create playlist"
          >
            <Plus size={14} />
          </Button>
        </PageHeader>

        {showCreate && (
          <CreateForm>
            <CreateFormInner>
              <SmallInput
                placeholder="Playlist name"
                maxLength={PLAYLIST_NAME_MAX_LENGTH}
                value={newName}
                onChange={(e) => {
                  draftRevision.current++
                  setNewName(e.target.value)
                }}
                autoFocus
              />
              <SmallInput
                placeholder="Description (optional)"
                maxLength={PLAYLIST_DESCRIPTION_MAX_LENGTH}
                value={newDescription}
                onChange={(e) => {
                  draftRevision.current++
                  setNewDescription(e.target.value)
                }}
              />
              <SmartToggleRow>
                <SmartToggle
                  type="button"
                  $active={isSmart}
                  onClick={() => {
                    draftRevision.current++
                    setIsSmart(!isSmart)
                  }}
                >
                  Smart playlist
                </SmartToggle>
              </SmartToggleRow>
              {isSmart && (
                <SmartPlaylistEditor rules={smartRules} onChange={(rules) => {
                  draftRevision.current++
                  setSmartRules(rules)
                }} />
              )}
              <ActionRow>
                <Button size="xs" onClick={handleCreate} disabled={!newName.trim() || createPlaylist.isPending}>
                  Create
                </Button>
                <Button
                  variant="ghost"
                  size="xs"
                  onClick={() => {
                    draftRevision.current++
                    setShowCreate(false)
                    setNewName('')
                    setNewDescription('')
                    setIsSmart(false)
                    setSmartRules([])
                  }}
                >
                  Cancel
                </Button>
              </ActionRow>
            </CreateFormInner>
          </CreateForm>
        )}

        <ItemsArea>
          {isLoadingError ? (
            <LoadFailure message="Failed to load playlists" onRetry={() => refetch()} />
          ) : isLoading ? (
            <SkeletonList>
              {Array.from({ length: 6 }).map((_, i) => (
                <Skeleton key={i} style={{ height: '2.25rem', width: '100%', borderRadius: 'var(--radius-md)' }} />
              ))}
            </SkeletonList>
          ) : !items?.length ? (
            <EmptyState>
              <EmptyText>No playlists yet</EmptyText>
              <Button variant="ghost" size="xs" onClick={() => setShowCreate(true)}>
                <Plus size={12} />
                Create one
              </Button>
            </EmptyState>
          ) : (
            <PlaylistList>
              {items.map((item) => {
                // Until the viewer is known, no playlist is treated as shared or as owned.
                const isOwner = viewerPublicId !== undefined && item.ownerPublicId === viewerPublicId
                const isShared = viewerPublicId !== undefined && item.ownerPublicId !== viewerPublicId
                return (
                <PlaylistItem key={item.publicId}>
                  <PlaylistLink to={`/music/playlists/${item.publicId}`}>
                    <NameRow>
                      <PlaylistName textRole="body-sm" text={item.name} element="p" />
                      {isShared && (
                        <SharedBadge variant="secondary">Shared with you</SharedBadge>
                      )}
                    </NameRow>
                    {item.isSmart && (
                      <PlaylistMeta>Smart</PlaylistMeta>
                    )}
                  </PlaylistLink>
                  {isOwner && (
                    <DeleteButton
                      onClick={() => {
                        setDeleting({ publicId: item.publicId, name: item.name })
                        setConfirmingDelete(true)
                      }}
                      aria-label={`Delete ${item.name}`}
                    >
                      <Trash2 size={12} />
                    </DeleteButton>
                  )}
                </PlaylistItem>
                )
              })}
            </PlaylistList>
          )}
        </ItemsArea>
      </ContentArea>
      <ConfirmDialog
        open={confirmingDelete}
        variant="destructive"
        title="Delete playlist?"
        description={`“${deleting?.name ?? ''}” will be deleted. Its songs stay in the library.`}
        confirmLabel="Delete"
        onConfirm={() => {
          setConfirmingDelete(false)
          if (deleting) handleDelete(deleting.publicId)
        }}
        onCancel={() => setConfirmingDelete(false)}
      />
    </PageContainer>
  )
}
