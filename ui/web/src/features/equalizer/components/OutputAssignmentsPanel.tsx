import { useEffect, useRef, useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import styled from 'styled-components'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { Button } from '@/shared/components/ui/button'
import { Input } from '@/shared/components/ui/input'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { outputAssignmentsQueryKey } from '../hooks/use-output-assignments'
import { deleteOutputAssignment, saveOutputAssignment } from '../api/output-assignments-api'
import { chooseAvailableOutput, chooseBrowserOutput, rebindSelectedOutput, selectNamedOutput } from '../services/output-selection'
import { useEqOutputsStore } from '../stores/eq-outputs-store'
import { outputSinkId } from '../services/output-bindings'
import { useEqProfilesStore } from '../stores/eq-profiles-store'

const Section = styled.section`
  display: grid;
  gap: 1rem;
  margin-top: 1rem;
  padding-top: 1rem;
  border-top: 1px solid var(--color-border);
`
const Heading = styled.h3`${textRole('body')}`
const Text = styled.p`${textRole('caption')}`
const Field = styled.label`
  ${textRole('caption')}
  display: grid;
  gap: 1rem;
`
const Select = styled.select`
  ${textRole('body')}
  background: var(--color-background);
  color: var(--color-foreground);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  padding: 0.5rem;
  &:focus-visible { outline: 2px solid var(--color-ring); outline-offset: 2px; }
`
const Row = styled.div`
  display: flex;
  gap: 1rem;
  flex-wrap: wrap;
  align-items: center;
`

const Assignments = styled.ul`
  display: grid;
  gap: 1rem;
  padding: 0;
  list-style: none;

  li {
    display: grid;
    gap: 0.5rem;
  }
`

export function OutputAssignmentsPanel() {
  const principal = useAuthStore(state => state.principalSessionId)
  return <OutputAssignmentsForm key={principal} />
}

function OutputAssignmentsForm() {
  const client = useQueryClient()
  const principal = useAuthStore(state => state.principalSessionId)
  const devicePublicId = useEqOutputsStore(state => state.devicePublicId)
  const availableOutputs = useEqOutputsStore(state => state.availableOutputs)
  const devices = useEqOutputsStore(state => state.devices)
  const assignments = useEqOutputsStore(state => state.assignments)
  const output = useEqOutputsStore(state => state.selectedOutput)
  const status = useEqOutputsStore(state => state.status)
  const pending = useEqOutputsStore(state => state.pending)
  const profiles = useEqProfilesStore(state => state.profiles)
  const [availableSink, setAvailableSink] = useState('')
  const [name, setName] = useState('')
  const [profileId, setProfileId] = useState('')
  const [replacementId, setReplacementId] = useState('')
  const [saving, setSaving] = useState(false)
  const assignButton = useRef<HTMLButtonElement>(null)
  const [focusRequest, setFocusRequest] = useState(0)
  const focusedRequest = useRef(0)

  useEffect(() => {
    if (saving || focusRequest === focusedRequest.current) return
    focusedRequest.current = focusRequest
    assignButton.current?.focus()
  }, [focusRequest, saving])
  const selectedAssignment = assignments.find(item => item.devicePublicId === devicePublicId && item.outputKey === output?.key)
  const localAssignments = assignments.filter(item => item.devicePublicId === devicePublicId)

  const mutate = async (operation: () => Promise<void>) => {
    const generation = useEqOutputsStore.getState().generation
    const current = () => useAuthStore.getState().principalSessionId === principal
      && useEqOutputsStore.getState().devicePublicId === devicePublicId
      && useEqOutputsStore.getState().generation === generation
    setSaving(true)
    try {
      await operation()
      if (!current()) return
      await client.invalidateQueries({ queryKey: outputAssignmentsQueryKey(principal) })
      if (!current()) return
      useEqOutputsStore.getState().setStatus('Output assignment saved.')
      setFocusRequest(request => request + 1)
    } catch {
      if (current()) useEqOutputsStore.getState().setStatus('The assignment could not be saved. Your selection is still available; try again.')
    } finally {
      setSaving(false)
    }
  }

  const assign = () => {
    if (!devicePublicId || !output || !profileId) return
    const replacement = output.kind === 'browser' ? localAssignments.find(item => item.publicId === replacementId) : undefined
    if (replacement) rebindSelectedOutput(replacement.outputKey)
    mutate(() => saveOutputAssignment({
      devicePublicId,
      outputKey: replacement?.outputKey ?? output.key,
      label: name.trim() || output.label,
      profilePublicId: profileId,
    }, replacement?.publicId ?? selectedAssignment?.publicId)).catch(() => undefined)
  }

  return (
    <Section aria-label="Output profiles">
      <Heading>Output profiles</Heading>
      <Text>Choose the listening output, then assign a profile. Named outputs use the browser default audio route.</Text>
      {!devicePublicId && <Text>This browser is not registered to this account. Register it in Devices before assigning outputs.</Text>}
      <Button type="button" variant="outline" disabled={!devicePublicId || pending} onClick={() => {
        setReplacementId('')
        chooseBrowserOutput(output?.kind === 'browser' ? output.key : undefined).catch(() => undefined)
      }}>Choose audio output</Button>
      {availableOutputs.length > 0 && (
        <>
          <Field>
            Available audio outputs
            <Select aria-label="Available audio outputs" value={availableSink} onChange={event => setAvailableSink(event.target.value)}>
              <option value="">Choose an output</option>
              {availableOutputs.map(item => <option key={item.sinkId} value={item.sinkId}>{item.label}</option>)}
            </Select>
          </Field>
          <Button type="button" variant="outline" disabled={!devicePublicId || !availableSink || pending} onClick={() => {
            setReplacementId('')
            chooseAvailableOutput(availableSink).catch(() => undefined)
          }}>Use selected audio output</Button>
        </>
      )}
      <Field>
        Output name
        <Input aria-label="Output name" value={name} maxLength={255} onChange={event => setName(event.target.value)} />
      </Field>
      <Button type="button" variant="outline" disabled={!devicePublicId || !name.trim() || pending} onClick={() => {
        setReplacementId('')
        selectNamedOutput(`output:${crypto.randomUUID()}`, name.trim()).catch(() => undefined)
      }}>Use named output</Button>
      {output && <Text>Current output: <ContentText textRole="caption" text={output.label} /></Text>}
      <Field>
        Output profile
        <Select aria-label="Output profile" value={profileId} onChange={event => setProfileId(event.target.value)}>
          <option value="">Choose a profile</option>
          {profiles.map(profile => <option key={profile.publicId} value={profile.publicId}>{profile.name}{profile.deviceId ? ' (legacy device profile)' : ''}</option>)}
        </Select>
      </Field>
      {output?.kind === 'browser' && !selectedAssignment && localAssignments.length > 0 && (
        <Field>
          Replace saved output identity
          <Select aria-label="Replace saved output identity" value={replacementId} onChange={event => setReplacementId(event.target.value)}>
            <option value="">Save as a new output</option>
            {localAssignments.map(item => (
              <option key={item.publicId} value={item.publicId}>{item.label}</option>
            ))}
          </Select>
          <Text>Replace only when you know this is the same physical output. Matching names do not confirm its identity.</Text>
        </Field>
      )}
      <Button ref={assignButton} type="button" disabled={!devicePublicId || !output || !profileId || saving || pending} onClick={assign}>
        Assign profile
      </Button>
      <div role="status" aria-live="polite"><Text>{status}</Text></div>
      <Assignments aria-label="Account output assignments">
        {assignments.map(assignment => {
          const device = devices.find(item => item.publicId === assignment.devicePublicId)
          const profile = profiles.find(item => item.publicId === assignment.profilePublicId)
          return (
            <li key={assignment.publicId}>
              <Text><ContentText textRole="caption" text={device?.name ?? 'Unavailable device'} /> · <ContentText textRole="caption" text={assignment.label} /> · <ContentText textRole="caption" text={profile?.name ?? 'Unavailable profile'} /></Text>
              <Row>
                {assignment.devicePublicId === devicePublicId && (
                  <Button type="button" variant="outline" disabled={pending} onClick={() => {
                    setName(assignment.label)
                    setProfileId(assignment.profilePublicId)
                    setReplacementId('')
                    if (outputSinkId(assignment.outputKey)) {
                      chooseBrowserOutput(assignment.outputKey).catch(() => undefined)
                    } else {
                      selectNamedOutput(assignment.outputKey, assignment.label).catch(() => undefined)
                    }
                  }}>Use output</Button>
                )}
                <Button type="button" variant="outline" disabled={saving} onClick={() => {
                  mutate(() => deleteOutputAssignment(assignment.publicId)).catch(() => undefined)
                }}>Remove assignment</Button>
              </Row>
            </li>
          )
        })}
      </Assignments>
    </Section>
  )
}
