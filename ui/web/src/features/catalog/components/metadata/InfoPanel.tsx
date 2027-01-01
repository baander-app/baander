import styled from 'styled-components'
import { useMemo, useState } from 'react'
import { isAxiosError } from 'axios'
import { Separator } from '@/shared/components/ui/separator'
import { Button } from '@/shared/components/ui/button'
import { formatBitrate } from '@/shared/utils/format-human'
import { textRole } from '@/shared/theme'
import { useIsAdmin } from '@/features/auth/hooks/use-admin-check'
import { useGetSongShow, useGetAlbumShow, useGetArtistShow } from '@/shared/api-client/gen/endpoints'
import { asSongFromData, asAlbumFromData, asArtistFromData } from '../../utils/api-adapters'
import { getFieldConfig } from './field-config'
import { MetadataField } from './MetadataField'
import { ProtectionSection } from './ProtectionSection'
import { CoverImageUpload } from './CoverImageUpload'
import { useMetadataForm } from './use-metadata-form'
import { MusicBrainzMatchDialog } from './MusicBrainzMatchDialog'
import type { EntityFieldConfig } from './field-config'
import type { ArtistCredit } from '../../types/album'

const Container = styled.div`
  display: flex;
  flex-direction: column;
`

const LoadingContainer = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
`

const LoadingField = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
`

const LoadingLabel = styled.div`
  height: 0.75rem;
  width: 4rem;
  border-radius: var(--radius-sm);
  background-color: var(--color-muted);
  animation: pulse 2s cubic-bezier(0.4, 0, 0.6, 1) infinite;
`

const LoadingInput = styled.div`
  height: 2rem;
  width: 100%;
  border-radius: var(--radius-lg);
  background-color: var(--color-muted);
  animation: pulse 2s cubic-bezier(0.4, 0, 0.6, 1) infinite;
`

const ErrorContainer = styled.div`
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.5rem;
  padding: 2rem 0;
`

const ErrorText = styled.p`
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

const Conflict = styled.div`
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;

  & > ${ErrorText} {
    flex-basis: 100%;
  }
`

const SectionLabel = styled.span`
  ${textRole('label')}
  color: color-mix(in srgb, var(--color-muted-foreground) 60%, transparent);
`

const SyncButton = styled(Button)`
  width: 100%;
  gap: 0.375rem;
  color: var(--color-muted-foreground);
`

type EntityType = 'song' | 'album' | 'artist'

interface InfoPanelProps {
  entityType: EntityType
  publicId: string
}

export function InfoPanel(props: InfoPanelProps) {
  return <InfoPanelContent key={`${props.entityType}:${props.publicId}`} {...props} />
}

function InfoPanelContent({ entityType, publicId }: InfoPanelProps) {
  const config = useMemo(() => getFieldConfig(entityType), [entityType])
  const isAdmin = useIsAdmin()
  const [matching, setMatching] = useState(false)

  // Fetch entity data
  const songQuery = useGetSongShow(publicId, {
    query: { enabled: entityType === 'song' },
  })
  const albumQuery = useGetAlbumShow(publicId, {
    query: { enabled: entityType === 'album' },
  })
  const artistQuery = useGetArtistShow(publicId, {
    query: { enabled: entityType === 'artist' },
  })

  const isLoading =
    (entityType === 'song' && songQuery.isPending) ||
    (entityType === 'album' && albumQuery.isPending) ||
    (entityType === 'artist' && artistQuery.isPending)

  const isError =
    (entityType === 'song' && songQuery.isError) ||
    (entityType === 'album' && albumQuery.isError) ||
    (entityType === 'artist' && artistQuery.isError)

  const queryError = entityType === 'song' ? songQuery.error : entityType === 'album' ? albumQuery.error : artistQuery.error
  const errorStatus = isAxiosError(queryError) ? queryError.response?.status : undefined

  const rawData =
    entityType === 'song' ? songQuery.data :
    entityType === 'album' ? albumQuery.data :
    artistQuery.data

  // Extract entity data and locked fields
  const entity = useMemo(() => {
    if (!rawData) return null

    if (entityType === 'song') {
      const song = asSongFromData(rawData)
      if (!song) return null
      return {
        data: {
          title: song.title,
          track: song.track,
          disc: song.disc,
          year: song.year,
          comment: song.comment ?? null,
          lyrics: song.lyrics,
          explicit: song.explicit,
          path: song.path,
          bitrate: song.bitrate ? formatBitrate(song.bitrate) : null,
          mimeType: song.mimeType ?? null,
          mbid: song.mbid ?? null,
          discogsId: song.discogsId ?? null,
          spotifyId: song.spotifyId ?? null,
        },
        lockedFields: song.lockedFields ?? [],
        coverImage: null,
        match: { title: song.title, artist: song.artistName, language: song.albumLanguage },
      }
    }

    if (entityType === 'album') {
      const album = asAlbumFromData(rawData)
      if (!album) return null
      return {
        data: {
          title: album.title,
          type: album.type,
          year: album.year,
          label: album.label,
          catalogNumber: album.catalogNumber,
          barcode: album.barcode,
          country: album.country,
          language: album.language,
          disambiguation: album.disambiguation,
          annotation: album.annotation,
          mbid: album.mbid,
          discogsId: album.discogsId,
          spotifyId: album.spotifyId,
        },
        lockedFields: album.lockedFields,
        coverImage: album.coverImage,
        match: { title: album.title, artist: primaryArtistName(album.artists), language: album.language },
      }
    }

    // Artist
    const artist = asArtistFromData(rawData)
    if (!artist) return null
    return {
      data: {
        name: artist.name,
        type: artist.type,
        country: artist.country,
        gender: artist.gender ?? null,
        sortName: artist.sortName,
        disambiguation: artist.disambiguation,
        biography: artist.biography ?? null,
        mbid: artist.mbid ?? null,
        discogsId: artist.discogsId ?? null,
        spotifyId: artist.spotifyId ?? null,
      },
      lockedFields: artist.lockedFields,
      coverImage: artist.coverImage ?? null,
      match: { title: artist.name, artist: null, language: null },
    }
  }, [rawData, entityType])

  const {
    formState,
    lockedFields,
    dirty,
    isSaving,
    updateField,
    toggleLock,
    status,
    resolveConflict,
  } = useMetadataForm({
    entityType,
    publicId,
    initialData: entity?.data ?? {},
    lockedFields: entity?.lockedFields ?? [],
    unavailable: !entity || (isError && errorStatus === 404),
    unauthorized: isError && (errorStatus === 401 || errorStatus === 403),
  })

  if (isLoading && !Object.keys(formState).some(key => key !== 'lockedFields')) {
    return (
      <LoadingContainer>
        {Array.from({ length: 4 }).map((_, i) => (
          <LoadingField key={i}>
            <LoadingLabel />
            <LoadingInput />
          </LoadingField>
        ))}
      </LoadingContainer>
    )
  }

  if ((!entity || isError) && !Object.keys(formState).some(key => key !== 'lockedFields')) {
    return (
      <ErrorContainer>
        <ErrorText>Failed to load {entityType}</ErrorText>
      </ErrorContainer>
    )
  }

  return (
    <Container>
      {status === 'conflict' && (
        <Conflict role="alert">
          <ErrorText>This {entityType} changed elsewhere. Your edits are kept. Choose which version to use before saving.</ErrorText>
          <Button variant="outline" size="sm" disabled={isSaving} onClick={() => resolveConflict('local')}>Keep my edits</Button>
          <Button variant="ghost" size="sm" disabled={isSaving} onClick={() => resolveConflict('server')}>Use server version</Button>
        </Conflict>
      )}
      {status === 'unavailable' && (
        <ErrorText role="alert">This {entityType} is unavailable. Your edits are kept; saving is disabled.</ErrorText>
      )}
      {/* Cover image upload for albums and artists */}
      {entity && status !== 'unavailable' && (entityType === 'album' || entityType === 'artist') && (
        <>
          <CoverImageUpload
            entityType={entityType}
            publicId={publicId}
            coverImage={entity.coverImage}
          />
          <Separator style={{ margin: '0.5rem 0' }} />
        </>
      )}

      {config.sections.map((section, sectionIndex) => {
        const hasEditableFields = section.fields.some((f) => !f.readOnly)
        const hasData = section.fields.some((f) => {
          const val = formState[f.key]
          return val !== null && val !== undefined && val !== ''
        })

        // Show all sections that have editable fields, or read-only sections that have data
        if (!hasEditableFields && !hasData) return null

        return (
          <div key={section.label}>
            {sectionIndex > 0 && <Separator style={{ margin: '0.5rem 0' }} />}
            <div style={{ marginBottom: '0.25rem' }}>
              <SectionLabel>{section.label}</SectionLabel>
            </div>
            {section.fields.map((field) => {
              const value = formState[field.key]

              // Skip empty read-only fields
              if (field.readOnly && (value === null || value === undefined || value === '')) {
                return null
              }

              return (
                <MetadataField
                  key={field.key}
                  field={field}
                  value={value}
                  isLocked={lockedFields.includes(field.key)}
                  isDirty={dirty.has(field.key)}
                  isSaving={status === 'unavailable'}
                  onChange={(v) => updateField(field.key, v)}
                  onToggleLock={() => toggleLock(field.key)}
                />
              )
            })}
          </div>
        )
      })}

      {/* Protection section — only if there are lockable fields */}
      <Separator style={{ margin: '0.5rem 0' }} />
      <ProtectionSection
        fields={getAllLockableFields(config)}
        lockedFields={lockedFields}
        onToggleLock={toggleLock}
        disabled={status === 'unavailable' || status === 'conflict' || isSaving}
      />

      {isAdmin && entity && (
        <>
          <Separator style={{ margin: '0.5rem 0' }} />
          <SyncButton variant="ghost" size="sm" onClick={() => setMatching(true)}>
            Sync from MusicBrainz
          </SyncButton>
          <MusicBrainzMatchDialog
            open={matching}
            onOpenChange={setMatching}
            type={entityType}
            publicId={publicId}
            title={entity.match.title}
            artist={entity.match.artist}
            language={entity.match.language}
          />
        </>
      )}
    </Container>
  )
}

/** The name the album's first primary credit shows, else its first credit's. */
function primaryArtistName(artists: readonly ArtistCredit[]): string | null {
  return (artists.find((artist) => artist.role === 'primary') ?? artists[0])?.name ?? null
}

function getAllLockableFields(config: EntityFieldConfig) {
  return config.sections.flatMap((s) => s.fields.filter((f) => f.lockable))
}
