import { capturePrincipal, isCurrentOwnership } from '@/shared/live/ownership'
import { useAddSongsToPlaylist, usePostPlaylistStore } from '@/features/playlist/hooks/use-playlist-mutations'
import { useState } from 'react'
import styled from 'styled-components'
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogDescription,
  DialogFooter,
} from '@/shared/components/ui/dialog'
import { Input } from '@/shared/components/ui/input'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import { PLAYLIST_NAME_MAX_LENGTH } from '../lib/playlist-limits'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { usePlaylistIndex } from '../hooks/use-playlist-index'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'

import { toast } from 'sonner'
import { Plus } from 'lucide-react'

const ContentWrapper = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
`

const SkeletonList = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
`

const ScrollArea = styled.div`
  max-height: 12rem;
  overflow-y: auto;
`

const PlaylistList = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.125rem;
`

const PlaylistButton = styled.button`
  width: 100%;
  border-radius: var(--radius-md);
  padding: 0.5rem 0.75rem;
  text-align: left;
  ${textRole('body')}
  background: none;
  border: none;
  cursor: pointer;
  transition: background-color 0.15s, color 0.15s;

  &:hover {
    background-color: var(--color-highlight);
    color: var(--color-highlight-foreground);
  }
`

const EmptyMessage = styled.p`
  padding: 1rem 0;
  text-align: center;
  ${textRole('body-sm')}
  color: var(--color-muted-foreground);
`

const Progress = styled.p`
  ${textRole('body-sm')}
  color: var(--color-muted-foreground);
`

const CreateRow = styled.div`
  display: flex;
  align-items: center;
  gap: 0.5rem;
  border-top: 1px solid var(--color-border);
  padding-top: 0.75rem;
`

interface AddToPlaylistDialogProps {
  open: boolean
  onOpenChange: (open: boolean) => void
  /** The songs to add, in the order the playlist gets them. */
  songIds: readonly string[]
}

function songCount(count: number): string {
  return count === 1 ? '1 song' : `${count} songs`
}

export function AddToPlaylistDialog({ open, onOpenChange, songIds }: AddToPlaylistDialogProps) {
  const [search, setSearch] = useState('')
  const [creating, setCreating] = useState(false)
  const [newName, setNewName] = useState('')
  const { data, isPending: isLoading } = usePlaylistIndex({ enabled: open })
  const [added, setAdded] = useState(0)
  const addSongs = useAddSongsToPlaylist()
  const createPlaylist = usePostPlaylistStore()

  const playlists = data?.data ?? []
  const filtered = search
    ? playlists.filter((p) => p.name.toLowerCase().includes(search.toLowerCase()))
    : playlists
  const regularPlaylists = filtered.filter((p) => !p.isSmart)

  const addTo = (publicId: string) => {
    setAdded(0)
    return addSongs.mutateAsync({
      publicId,
      songIds,
      onAdded: setAdded,
    })
  }

  const handleAdd = async (playlistPublicId: string) => {
    const owner = capturePrincipal()
    try {
      await addTo(playlistPublicId)
      if (!isCurrentOwnership(owner)) return
      toast.success(songIds.length === 1 ? 'Added to playlist' : `${songCount(songIds.length)} added to playlist`)
      onOpenChange(false)
    } catch (failure: unknown) {
      if (!isCurrentOwnership(owner)) return
      toast.error(parseApiError(failure, 'Failed to add songs to playlist').message)
    }
  }

  const busy = creating || addSongs.isPending

  const handleCreateAndAdd = async () => {
    if (!newName.trim() || busy) return
    const owner = capturePrincipal()
    let created = false
    setCreating(true)
    try {
      const result = await createPlaylist.mutateAsync({
        data: {
          name: newName.trim(),
          isPublic: false,
          isCollaborative: false,
          isSmart: false,
          smartRules: [],
        },
      })
      if (!isCurrentOwnership(owner)) return
      const newPlaylistId = result.publicId
      if (newPlaylistId) {
        created = true
        await addTo(newPlaylistId)
        if (!isCurrentOwnership(owner)) return
        toast.success(<>Created &quot;<ContentText textRole="body-sm" text={newName.trim()} />&quot; and added {songCount(songIds.length)}</>)
      }
      setNewName('')
      onOpenChange(false)
    } catch (failure: unknown) {
      if (!isCurrentOwnership(owner)) return
      if (!created) {
        toast.error(parseApiError(failure, 'Failed to create playlist').message)
        return
      }
      toast.error(<>Created &quot;<ContentText textRole="body-sm" text={newName.trim()} />&quot;, but not every song was added. Choose it in the list to try again.</>)
      setNewName('')
    } finally {
      if (isCurrentOwnership(owner)) setCreating(false)
    }
  }

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>Add to Playlist</DialogTitle>
          <DialogDescription>
            {songIds.length > 1 && `${songCount(songIds.length)}. `}
            Choose an existing playlist or create a new one.
          </DialogDescription>
        </DialogHeader>

        <ContentWrapper>
          <Input
            placeholder="Search playlists..."
            value={search}
            onChange={(e) => setSearch(e.target.value)}
          />

          {isLoading ? (
            <SkeletonList>
              {Array.from({ length: 4 }).map((_, i) => (
                <Skeleton key={i} style={{ height: '2.25rem', width: '100%', borderRadius: 'var(--radius-md)' }} />
              ))}
            </SkeletonList>
          ) : regularPlaylists.length === 0 && !creating ? (
            <EmptyMessage>No playlists yet. Create one below.</EmptyMessage>
          ) : (
            <ScrollArea>
              <PlaylistList>
                {regularPlaylists.map((playlist) => (
                  <PlaylistButton
                    key={playlist.publicId}
                    type="button"
                    disabled={busy}
                    onClick={() => handleAdd(playlist.publicId)}
                  >
                    <ContentText textRole="body" text={playlist.name} />
                  </PlaylistButton>
                ))}
              </PlaylistList>
            </ScrollArea>
          )}

          {addSongs.isPending && songIds.length > 1 && (
            <Progress role="status">Adding songs: {added} of {songIds.length}…</Progress>
          )}

          <CreateRow>
            <Input
              placeholder="New playlist name"
              maxLength={PLAYLIST_NAME_MAX_LENGTH}
              value={newName}
              onChange={(e) => setNewName(e.target.value)}
              onKeyDown={(e) => {
                if (e.key === 'Enter') handleCreateAndAdd()
              }}
              disabled={busy}
            />
            <Button
              size="sm"
              onClick={handleCreateAndAdd}
              disabled={!newName.trim() || busy}
            >
              <Plus size={14} />
              Create
            </Button>
          </CreateRow>
        </ContentWrapper>

        <DialogFooter showCloseButton />
      </DialogContent>
    </Dialog>
  )
}
