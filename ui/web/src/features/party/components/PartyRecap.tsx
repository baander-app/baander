import { useId, useState, type FormEvent } from 'react'
import styled from 'styled-components'
import {
  postPartyRecapPlaylist,
  useGetPartyRecapShow,
  type PartyRecapPlaylistResource,
  type PartyRecapResource,
  type PartyRecapResourceItemsItem,
} from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import { Input } from '@/shared/components/ui/input'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { useInterfaceLanguage, useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { closePartyView } from '../services/party-view'
import { usePartyViewStore, type PartyRecapView } from '../stores/party-view-store'
import {
  Actions,
  ErrorText,
  ItemDetail,
  ItemList,
  ItemName,
  ItemRow,
  ItemText,
  Muted,
  PanelSection,
  SectionLabel,
} from './party-styles'

const Heading = styled.h2`
  margin: 0;
  ${textRole('subtitle')}
  color: var(--color-foreground);
`

const SaveForm = styled.form`
  display: flex;
  align-items: center;
  gap: var(--space-sm);
  min-width: 0;
`

const NameField = styled(Input)`
  flex: 1;
  min-width: 0;
`

const SkeletonRows = styled.div`
  display: flex;
  flex-direction: column;
  gap: 2px;
`

const RowSkeleton = styled(Skeleton)`
  height: 3rem;
  border-radius: var(--radius-md);
`

const FieldLabel = styled.label`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

type ItemMark = 'skipped' | 'unavailable'

function RecapItem({ item, mark }: { item: PartyRecapResourceItemsItem; mark: ItemMark | null }) {
  const { t } = useTranslation()
  const interfaceLanguage = useInterfaceLanguage()
  return (
    <ItemRow>
      <ItemText>
        <ItemName element="span" textRole="body-sm" text={item.title} />
        {item.subtitle !== null && <ItemDetail element="span" textRole="caption" text={item.subtitle} />}
        {item.addedByName !== null && (
          <ItemDetail
            element="span"
            textRole="caption"
            language={interfaceLanguage}
            text={t(item.addedBy === null ? 'party.queue.addedByFormer' : 'party.queue.addedBy', { name: item.addedByName })}
          />
        )}
      </ItemText>
      {mark !== null && <Muted>{t(`party.recap.${mark}`)}</Muted>}
    </ItemRow>
  )
}

/** Saves a jam's songs as the saver's own playlist; the songs they cannot see are left out. */
function SaveAsPlaylist({ recap, onSaved }: { recap: PartyRecapResource; onSaved: (saved: PartyRecapPlaylistResource) => void }) {
  const { t } = useTranslation()
  const interfaceLanguage = useInterfaceLanguage()
  const nameId = useId()
  const [name, setName] = useState(() => t('party.recap.defaultName', {
    date: new Intl.DateTimeFormat(interfaceLanguage, { dateStyle: 'medium' }).format(new Date(recap.endedAt)),
  }))
  const [pending, setPending] = useState(false)
  const [failed, setFailed] = useState(false)

  const save = async (event: FormEvent) => {
    event.preventDefault()
    setPending(true)
    setFailed(false)
    try {
      const saved = (await postPartyRecapPlaylist(recap.publicId, { name: name.trim() })).data
      if (saved !== undefined) {
        onSaved(saved)
      }
    } catch {
      setFailed(true)
    } finally {
      setPending(false)
    }
  }

  return (
    <>
      <FieldLabel htmlFor={nameId}>{t('party.recap.playlistName')}</FieldLabel>
      <SaveForm onSubmit={save}>
        <NameField id={nameId} value={name} maxLength={255} onChange={event => setName(event.target.value)} />
        <Button type="submit" size="sm" disabled={pending || name.trim() === ''}>
          {pending ? t('party.recap.saving') : t('party.recap.save')}
        </Button>
      </SaveForm>
      {failed && <ErrorText role="alert">{t('party.recap.saveFailed')}</ErrorText>}
    </>
  )
}

function mark(item: PartyRecapResourceItemsItem, unavailable: ReadonlySet<string>): ItemMark | null {
  if (item.mediaId === null || unavailable.has(item.publicId)) {
    return 'unavailable'
  }
  return item.state === 'skipped' ? 'skipped' : null
}

/**
 * What an ended party played and who added each item, in queue order. A jam's recap saves as a
 * playlist, after which the songs the playlist left out are marked unavailable.
 */
export function PartyRecap({ recap: view }: { recap: PartyRecapView }) {
  const { t } = useTranslation()
  const labelId = useId()
  const [saved, setSaved] = useState<PartyRecapPlaylistResource | null>(null)
  const recap = useGetPartyRecapShow(view.sessionId)
  const data = recap.data?.data
  const unavailable = new Set(saved?.unavailable ?? [])

  const close = () => {
    usePartyViewStore.getState().dismissRecap()
    closePartyView()
  }

  return (
    <PanelSection aria-labelledby={labelId}>
      <Heading id={labelId}>{view.endedByAdministrator ? t('party.recap.endedByAdministrator') : t('party.recap.ended')}</Heading>
      <SectionLabel>{t('party.recap.title')}</SectionLabel>

      {recap.isPending && (
        <SkeletonRows role="status" aria-busy="true" aria-label={t('party.recap.loading')}>
          <RowSkeleton />
          <RowSkeleton />
          <RowSkeleton />
        </SkeletonRows>
      )}

      {recap.isError && (
        <Actions>
          <ErrorText role="alert">{t('party.recap.failed')}</ErrorText>
          <Button size="sm" variant="ghost" onClick={() => recap.refetch()}>{t('party.recap.retry')}</Button>
        </Actions>
      )}

      {data !== undefined && data.items.length === 0 && <Muted>{t('party.recap.empty')}</Muted>}

      {data !== undefined && data.items.length > 0 && (
        <ItemList>
          {data.items.map(item => <RecapItem key={item.publicId} item={item} mark={mark(item, unavailable)} />)}
        </ItemList>
      )}

      {data !== undefined && saved !== null && (
        <Muted role="status">
          {t('party.recap.saved', { count: saved.saved.length })}
          {saved.unavailable.length > 0 && ` ${t('party.recap.leftOut', { count: saved.unavailable.length })}`}
        </Muted>
      )}

      {data !== undefined && data.kind === 'jam' && data.items.length > 0 && saved === null && (
        <SaveAsPlaylist recap={data} onSaved={setSaved} />
      )}

      <Actions>
        <Button size="sm" variant="ghost" onClick={close}>{t('party.recap.close')}</Button>
      </Actions>
    </PanelSection>
  )
}
