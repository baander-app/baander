import { useLiveCoordinator } from '@/shared/live/context'
import { captureOwnership, isCurrentOwnership } from '@/shared/live/ownership'
import { useCallback, useRef, useState } from 'react'
import { captureEqSettings } from '../stores/eq-settings'
import { OutputAssignmentsPanel } from './OutputAssignmentsPanel'
import { ProfileExchangeControls } from './ProfileExchangeControls'
import type { ImportedEqProfile } from '../profile-exchange'
import { useEqProfilesStore, type EqProfile, type EqProfileIcon } from '../stores/eq-profiles-store'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { apiPath } from '@/shared/api-client/api-path'
import { Input } from '@/shared/components/ui/input'
import { Button } from '@/shared/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/shared/components/ui/card'
import styled, { css } from 'styled-components'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { toast } from 'sonner'
import { parseApiError } from '@/features/auth/lib/parse-api-error'


/** The server's bound on a profile name. */
const PROFILE_NAME_MAX_LENGTH = 255

const ICON_LABEL: Record<EqProfileIcon, string> = {
  headphones: 'HP',
  speakers: 'SPK',
  'hifi-speaker': 'HiFi',
  'wireless-speaker': 'Wifi',
  car: 'Car',
  tv: 'TV',
  monitor: 'Mon',
  custom: '...',
}

async function apiCreateProfile(data: { name: string; icon: string; payload?: ImportedEqProfile['payload']; archivedLegacyPayload?: ImportedEqProfile['payload'] }) {
  const res = await AXIOS_INSTANCE.post('/api/user/eq-profiles/', data)
  return (res.data?.data ?? res.data) as EqProfile
}

async function apiUpdateProfile(id: string, data: Record<string, unknown>) {
  const res = await AXIOS_INSTANCE.put(apiPath`/api/user/eq-profiles/${id}`, data)
  return (res.data?.data ?? res.data) as EqProfile
}

async function apiDeleteProfile(id: string) {
  await AXIOS_INSTANCE.delete(apiPath`/api/user/eq-profiles/${id}`)
}

async function apiActivateProfile(id: string) {
  await AXIOS_INSTANCE.post(apiPath`/api/user/eq-profiles/${id}/activate`)
}

function captureCurrentPayload(): Record<string, unknown> {
  return { ...captureEqSettings() }
}

const HeaderRow = styled.div`
  display: flex;
  align-items: center;
  justify-content: space-between;
`

const CreateForm = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  margin-bottom: 0.75rem;
  padding-bottom: 0.75rem;
  border-bottom: 1px solid var(--color-border);
`

const NameInput = styled(Input)`
  border-radius: var(--radius-md);
  background-color: var(--color-secondary);
  padding: 0.375rem 0.75rem;
  ${textRole('body')}
  border: 1px solid var(--color-input-boundary);
  width: 100%;

  &::placeholder {
    color: var(--color-muted-foreground);
  }
`

const IconRow = styled.div`
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.375rem;
`

const IconButton = styled(Button).attrs({ variant: 'ghost', size: 'xs' })<{ $active: boolean }>`
  padding: 0.125rem 0.375rem;
  border-radius: var(--radius-md);
  ${textRole('body-sm')}
  border: none;
  cursor: pointer;
  transition: none;

  ${(p) => p.$active
    ? css`
      background-color: var(--color-primary);
      color: var(--color-primary-foreground);
      &:hover { background-color: var(--color-primary-hover); color: var(--color-primary-foreground); }
    `
    : css`background-color: transparent; &:hover { background-color: var(--color-muted); }`
  }
`

const FormActions = styled.div`
  display: flex;
  gap: 0.375rem;
`

const EmptyText = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const ProfileList = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
`

const ProfileItem = styled.div<{ $active: boolean }>`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  min-width: 0;
  gap: 0.5rem;
  padding: 0.375rem 0.5rem;
  border-radius: var(--radius-md);
  cursor: pointer;
  transition: none;

  & > button {
    order: 3;
    flex: 0 0 auto;
  }

  ${(p) => p.$active
    ? css`
      background-color: var(--color-highlight);
      color: var(--color-highlight-foreground);
      border: 1px solid var(--color-accent-text);
    `
    : css`
      border: 1px solid transparent;
      &:hover { background-color: var(--color-muted); }
    `
  }
`

const ProfileIcon = styled.span`
  flex: 0 0 auto;
  ${textRole('body-sm')}
`

const ProfileName = styled(ContentText)`
  min-width: 0;
  font-weight: 500;
  order: 1;
  flex: 1 1 12rem;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
`

const ProfileStatus = styled.span`
  order: 2;
  flex: 1 0 100%;
  min-width: 0;
  overflow-wrap: anywhere;
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const DefaultLabel = styled.span`
  order: 1;
  flex: 0 0 auto;
  ${textRole('label')}
  color: var(--color-muted-foreground);
`

export function ProfileSelector() {
  const profiles = useEqProfilesStore((s) => s.profiles)
  const activeProfileId = useEqProfilesStore((s) => s.activeProfileId)
  const coordinator = useLiveCoordinator()
  const addProfile = useEqProfilesStore((s) => s.addProfile)
  const removeProfile = useEqProfilesStore((s) => s.removeProfile)
  const updateProfile = useEqProfilesStore((s) => s.updateProfile)
  const selectProfile = useEqProfilesStore((s) => s.selectProfile)
  const drafts = useEqProfilesStore((s) => s.drafts)
  const draftsNeedingResume = useEqProfilesStore((s) => s.draftsNeedingResume)

  const activationIntent = useRef(0)

  const [exportProfileId, setExportProfileId] = useState<string | null>(null)
  const [showCreate, setShowCreate] = useState(false)
  const [newName, setNewName] = useState('')
  const [newIcon, setNewIcon] = useState<EqProfileIcon>('custom')

  const handleImport = useCallback(async (input: ImportedEqProfile) => {
    const owner = captureOwnership()
    const release = coordinator?.beginMutation(['preferences'])
    try {
      const payloadField = Object.hasOwn(input.payload, 'schemaVersion')
        ? { payload: input.payload }
        : { archivedLegacyPayload: input.payload }
      const profile = await apiCreateProfile({ name: input.name, icon: input.icon, ...payloadField })
      if (isCurrentOwnership(owner)) addProfile(profile)
    } finally {
      release?.()
    }
  }, [addProfile, coordinator])

  const handleCreate = useCallback(async () => {
    if (!newName.trim()) return
    const owner = captureOwnership()
    const release = coordinator?.beginMutation(['preferences'])
    try {
      const profile = await apiCreateProfile({
        name: newName.trim(),
        icon: newIcon,
        payload: captureCurrentPayload(),
      })
      if (!isCurrentOwnership(owner)) return
      addProfile(profile)
      setShowCreate(false)
      setNewName('')
    } catch (error) {
      if (!isCurrentOwnership(owner)) return
      toast.error(parseApiError(error, 'The profile could not be created. Your form is kept for retry.').message)
    } finally {
      release?.()
    }
  }, [newName, newIcon, addProfile, coordinator])

  const handleSave = useCallback(async (id: string) => {
    const state = useEqProfilesStore.getState()
    const profile = state.profiles.find(p => p.publicId === id)
    if (!profile) return
    const payload = state.drafts[id]?.payload ?? captureCurrentPayload()
    const baselineRevision = state.drafts[id]?.baselineRevision ?? profile.version
    state.editDraft(id, payload)
    const owner = captureOwnership()
    const release = coordinator?.beginMutation(['preferences'])
    try {
      const updated = await apiUpdateProfile(id, { payload, baselineRevision })
      if (!isCurrentOwnership(owner)) return
      updateProfile(id, updated)
      const latest = useEqProfilesStore.getState()
      if (latest.profiles.find(profile => profile.publicId === id)?.version === updated.version
        && latest.drafts[id]?.payload === payload) latest.clearDraft(id)
    } catch (error) {
      if (!isCurrentOwnership(owner)) return
      toast.error(parseApiError(error, 'The profile could not be saved. Your draft is kept for retry.').message)
    } finally {
      release?.()
    }
  }, [updateProfile, coordinator])

  const handleActivate = useCallback(async (id: string) => {
    const intent = ++activationIntent.current
    const generation = useEqProfilesStore.getState().selectionGeneration
    const owner = captureOwnership()
    const release = coordinator?.beginMutation(['preferences'])
    try {
      await apiActivateProfile(id)
      if (!isCurrentOwnership(owner) || activationIntent.current !== intent
        || useEqProfilesStore.getState().selectionGeneration !== generation) return
      if (!selectProfile(id)) {
        toast.error('This profile cannot be played by this version. You can still export it.')
      }
    } catch (error) {
      if (!isCurrentOwnership(owner)) return
      toast.error(parseApiError(error, 'The profile could not be activated.').message)
    } finally {
      release?.()
    }
  }, [selectProfile, coordinator])

  const handleDelete = useCallback(async (id: string) => {
    const owner = captureOwnership()
    const release = coordinator?.beginMutation(['preferences'])
    try {
      await apiDeleteProfile(id)
      if (!isCurrentOwnership(owner)) return
      removeProfile(id)
    } catch (error) {
      if (!isCurrentOwnership(owner)) return
      toast.error(parseApiError(error, 'The profile could not be deleted.').message)
    } finally {
      release?.()
    }
  }, [removeProfile, coordinator])

  return (
    <Card>
      <CardHeader>
        <HeaderRow>
          <CardTitle>EQ Profiles</CardTitle>
          <Button variant="ghost" size="xs" onClick={() => setShowCreate(!showCreate)}>
            + New
          </Button>
        </HeaderRow>
      </CardHeader>
      <CardContent>
        <Button variant="outline" disabled={activeProfileId === null} onClick={() => selectProfile(null)}>
          Use account settings
        </Button>
        <OutputAssignmentsPanel />
        <ProfileExchangeControls
          profile={profiles.find(profile => profile.publicId === (exportProfileId ?? activeProfileId)) ?? null}
          onImport={handleImport}
        />
        {/* Create form */}
        {showCreate && (
          <CreateForm>
            <NameInput
              type="text"
              maxLength={PROFILE_NAME_MAX_LENGTH}
              value={newName}
              onChange={(e) => setNewName(e.target.value)}
              placeholder="Profile name"
              autoFocus
              onKeyDown={(e) => { if (e.key === 'Enter') handleCreate() }}
            />
            <IconRow>
              {(Object.keys(ICON_LABEL) as EqProfileIcon[]).map((icon) => (
                <IconButton
                  key={icon}
                  $active={newIcon === icon}
                  onClick={() => setNewIcon(icon)}
                  title={icon}
                >
                  {ICON_LABEL[icon]}
                </IconButton>
              ))}
            </IconRow>
            <FormActions>
              <Button size="xs" onClick={handleCreate}>Create</Button>
              <Button size="xs" variant="ghost" onClick={() => setShowCreate(false)}>Cancel</Button>
            </FormActions>
          </CreateForm>
        )}

        {/* Profile list */}
        {profiles.length === 0 && !showCreate && (
          <EmptyText>
            No profiles yet. Create one to save EQ settings per device.
          </EmptyText>
        )}
        <ProfileList>
          {profiles.map((profile) => (
            <ProfileItem
              key={profile.publicId}
              role="group"
              aria-label={profile.name}
              $active={activeProfileId === profile.publicId}
              onClick={() => { setExportProfileId(profile.publicId); handleActivate(profile.publicId) }}
            >
              <ProfileIcon>{ICON_LABEL[profile.icon]}</ProfileIcon>
              <ProfileName textRole="body-sm" text={profile.name} />
              <Button
                variant="ghost"
                size="xs"
                aria-label={`Use ${profile.name}`}
                onClick={(event) => { event.stopPropagation(); setExportProfileId(profile.publicId); handleActivate(profile.publicId) }}
              >
                Use
              </Button>
              <ProfileStatus>Revision {profile.version}{profile.updatedAt ? ` · Saved ${profile.updatedAt}` : ''}</ProfileStatus>
              {drafts[profile.publicId] && (
                <ProfileStatus>
                  {draftsNeedingResume.includes(profile.publicId)
                    ? 'Draft retained. Resume it to edit.'
                    : 'Unsaved draft'}
                </ProfileStatus>
              )}
              {profile.isDefault && (
                <DefaultLabel>Default</DefaultLabel>
              )}
              {drafts[profile.publicId] && (
                <Button
                  variant="ghost"
                  size="xs"
                  onClick={(event) => {
                    event.stopPropagation()
                    useEqProfilesStore.getState().auditionDraft(profile.publicId)
                  }}
                >
                  {draftsNeedingResume.includes(profile.publicId) ? 'Resume draft' : 'Audition draft'}
                </Button>
              )}
              <Button
                variant="ghost"
                size="xs"
                onClick={(e) => { e.stopPropagation(); handleSave(profile.publicId) }}
                title="Save current settings to this profile"
              >
                Save
              </Button>
              {!profile.isDefault && (
                <Button
                  variant="ghost"
                  size="xs"
                  onClick={(e) => { e.stopPropagation(); handleDelete(profile.publicId) }}
                  title="Delete profile"
                >
                  Del
                </Button>
              )}
            </ProfileItem>
          ))}
        </ProfileList>
      </CardContent>
    </Card>
  )
}
