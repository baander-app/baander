import { useId, useState } from 'react'
import styled from 'styled-components'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import {
  deleteDownloadPresetDelete,
  patchDownloadPresetUpdate,
  postDownloadPresetCreate,
  type DownloadPresetChoicesRequest,
  type DownloadPresetResource,
} from '@/shared/api-client/gen/endpoints'
import { Badge } from '@/shared/components/ui/badge'
import { Button } from '@/shared/components/ui/button'
import { Checkbox } from '@/shared/components/ui/checkbox'
import { Input } from '@/shared/components/ui/input'
import { textRole } from '@/shared/theme'
import { useDownloadPresets } from '../hooks/use-download-presets'
import { getDownloadBridge } from '../services/download-bridge'
import { apiErrorReason, parseApiError } from '@/features/auth/lib/parse-api-error'

const Picker = styled.section`
  display: grid;
  gap: var(--space-sm);
  border-top: 1px solid var(--color-border);
  padding-top: var(--space-md);
`

const Heading = styled.h3`
  ${textRole('label')}
  color: var(--color-muted-foreground);
`

const List = styled.ul`
  display: grid;
  gap: var(--space-xs);
  margin: 0;
  padding: 0;
  list-style: none;
`

const Row = styled.li`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-xs);
`

const PresetName = styled.span`
  flex: 1;
  min-width: 8rem;
  ${textRole('body-sm')}
`

const RowActions = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-xs);
`

const SaveForm = styled.div`
  display: grid;
  gap: var(--space-xs);
`

const SaveRow = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-sm);
`

const CheckRow = styled.label`
  display: inline-flex;
  align-items: center;
  gap: var(--space-xs);
  ${textRole('body-sm')}
`

const Muted = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const ErrorText = styled.p`
  ${textRole('caption')}
  color: var(--color-destructive);
`

const FieldLabel = styled.label`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

function conflictOrMessage(error: unknown, fallback: string): string {
  const status = (error as { response?: { status?: number } })?.response?.status
  const reason = apiErrorReason(error)
  if (status === 409 || reason === 'name_taken') {
    return 'A preset with that name already exists.'
  }
  return parseApiError(error, fallback).message
}

interface PresetPickerProps {
  deviceId: string | null
  choicesForPreset: DownloadPresetChoicesRequest | null
  onApplyPreset: (preset: DownloadPresetResource) => void
  onSaved: (preset: DownloadPresetResource) => void
  onDeleted: (presetId: string) => void
}

export function PresetPicker(props: PresetPickerProps) {
  if (!getDownloadBridge()) return null
  return <PresetPickerContent {...props} />
}

function PresetPickerContent({
  deviceId,
  choicesForPreset,
  onApplyPreset,
  onSaved,
  onDeleted,
}: PresetPickerProps) {
  const inputId = useId()
  const client = useQueryClient()
  const presets = useDownloadPresets(deviceId)
  const [name, setName] = useState('')
  const [makeDefault, setMakeDefault] = useState(false)
  const [createError, setCreateError] = useState<string | null>(null)
  const [renameError, setRenameError] = useState<string | null>(null)
  const [editingId, setEditingId] = useState<string | null>(null)
  const [editingName, setEditingName] = useState('')

  const invalidate = () => {
    if (!deviceId) return Promise.resolve()
    return client.invalidateQueries({ queryKey: [`/api/devices/${encodeURIComponent(deviceId)}/download-presets`] })
  }

  const createPreset = useMutation({
    mutationFn: (request: { deviceId: string; choices: DownloadPresetChoicesRequest; name: string; isDefault: boolean }) =>
      postDownloadPresetCreate(request.deviceId, {
        name: request.name,
        isDefault: request.isDefault,
        choices: request.choices,
      }),
    onSuccess: async (response) => {
      setCreateError(null)
      setName('')
      setMakeDefault(false)
      await invalidate()
      if (response.data) onSaved(response.data)
    },
    onError: (error) => {
      setCreateError(conflictOrMessage(error, 'Could not save the preset. Try again.'))
    },
  })

  const updatePreset = useMutation({
    mutationFn: (request: { deviceId: string; presetId: string; name?: string; isDefault?: boolean }) =>
      patchDownloadPresetUpdate(request.deviceId, request.presetId, {
        ...(request.name === undefined ? {} : { name: request.name }),
        ...(request.isDefault === undefined ? {} : { isDefault: request.isDefault }),
      }),
    onSuccess: async () => {
      setRenameError(null)
      setEditingId(null)
      setEditingName('')
      await invalidate()
    },
    onError: (error) => {
      setRenameError(conflictOrMessage(error, 'Could not rename the preset. Try again.'))
    },
  })

  const removePreset = useMutation({
    mutationFn: (request: { deviceId: string; presetId: string }) =>
      deleteDownloadPresetDelete(request.deviceId, request.presetId),
    onSuccess: async (_response, request) => {
      await invalidate()
      onDeleted(request.presetId)
    },
  })

  const rows = presets.data?.data ?? []

  function savePreset() {
    if (!deviceId || !choicesForPreset || name.trim() === '' || createPreset.isPending) return
    createPreset.mutate({
      deviceId,
      choices: choicesForPreset,
      name: name.trim(),
      isDefault: makeDefault,
    })
  }

  function startRename(preset: DownloadPresetResource) {
    setEditingId(preset.id)
    setEditingName(preset.name)
    setRenameError(null)
  }

  function saveRename(preset: DownloadPresetResource) {
    if (!deviceId || editingName.trim() === '' || updatePreset.isPending) return
    updatePreset.mutate({
      deviceId,
      presetId: preset.id,
      name: editingName.trim(),
    })
  }

  function toggleDefault(preset: DownloadPresetResource) {
    if (!deviceId || updatePreset.isPending) return
    updatePreset.mutate({
      deviceId,
      presetId: preset.id,
      isDefault: !preset.isDefault,
    })
  }

  function deletePreset(preset: DownloadPresetResource) {
    if (!deviceId || removePreset.isPending) return
    removePreset.mutate({ deviceId, presetId: preset.id })
  }

  return (
    <Picker aria-label="Download presets">
      <Heading>Presets for this device</Heading>
      {presets.isPending && deviceId ? (
        <Muted>Loading presets…</Muted>
      ) : presets.isError ? (
        <ErrorText role="alert">Could not load presets.</ErrorText>
      ) : rows.length === 0 ? (
        <Muted>No presets saved yet.</Muted>
      ) : (
        <List>
          {rows.map(preset => (
            <Row key={preset.id}>
              {editingId === preset.id ? (
                <>
                  <Input
                    aria-label={`Rename ${preset.name}`}
                    value={editingName}
                    onChange={event => setEditingName(event.target.value)}
                  />
                  <RowActions>
                    <Button
                      size="xs"
                      variant="secondary"
                      disabled={editingName.trim() === '' || updatePreset.isPending}
                      onClick={() => saveRename(preset)}
                    >
                      Save name
                    </Button>
                    <Button
                      size="xs"
                      variant="ghost"
                      onClick={() => {
                        setEditingId(null)
                        setRenameError(null)
                      }}
                    >
                      Cancel
                    </Button>
                  </RowActions>
                </>
              ) : (
                <>
                  <Button
                    size="sm"
                    variant="ghost"
                    aria-label={`Use preset ${preset.name}`}
                    onClick={() => onApplyPreset(preset)}
                  >
                    <PresetName>{preset.name}</PresetName>
                  </Button>
                  {preset.isDefault ? <Badge variant="secondary">Default</Badge> : null}
                  <RowActions>
                    <Button
                      size="xs"
                      variant="ghost"
                      aria-label={`Rename ${preset.name}`}
                      onClick={() => startRename(preset)}
                    >
                      Rename
                    </Button>
                    <Button
                      size="xs"
                      variant="ghost"
                      aria-label={`${preset.isDefault ? 'Remove default' : 'Make default'} ${preset.name}`}
                      onClick={() => toggleDefault(preset)}
                    >
                      {preset.isDefault ? 'Remove default' : 'Make default'}
                    </Button>
                    <Button
                      size="xs"
                      variant="ghost"
                      aria-label={`Delete ${preset.name}`}
                      onClick={() => deletePreset(preset)}
                    >
                      Delete
                    </Button>
                  </RowActions>
                </>
              )}
              {editingId === preset.id && renameError ? (
                <ErrorText role="alert">{renameError}</ErrorText>
              ) : null}
            </Row>
          ))}
        </List>
      )}
      <SaveForm>
        <FieldLabel htmlFor={inputId}>Preset name</FieldLabel>
        <Input
          id={inputId}
          aria-label="Preset name"
          placeholder="Preset name"
          value={name}
          onChange={event => {
            setName(event.target.value)
            setCreateError(null)
          }}
        />
        <SaveRow>
          <CheckRow>
            <Checkbox
              checked={makeDefault}
              onCheckedChange={checked => setMakeDefault(checked === true)}
              aria-label="Make this the default preset"
            />
            Make this the default preset
          </CheckRow>
          <Button
            size="sm"
            variant="secondary"
            disabled={!deviceId || !choicesForPreset || name.trim() === '' || createPreset.isPending}
            onClick={savePreset}
          >
            Save preset
          </Button>
        </SaveRow>
        {createError ? <ErrorText role="alert">{createError}</ErrorText> : null}
      </SaveForm>
    </Picker>
  )
}
