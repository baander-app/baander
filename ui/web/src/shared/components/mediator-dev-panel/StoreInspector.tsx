import { useState, useSyncExternalStore } from 'react'
import styled from 'styled-components'
import { storeDebugger, captureState } from '@/shared/stores/debug'
import { Select, SelectTrigger, SelectValue, SelectContent, SelectItem } from '@/shared/components/ui/select'
import { textRole } from '@/shared/theme'

interface StoreInspectorProps {
  /** Override store snapshot sources. Keyed by display name. */
  stores?: Record<string, () => Record<string, unknown>>
}

const Container = styled.div`
  display: flex;
  flex-direction: column;
  flex: 1;
  min-height: 0;
`

const SelectBar = styled.div`
  padding: 0.5rem;
  border-bottom: 1px solid var(--color-border);
`

const Content = styled.div`
  flex: 1;
  position: relative;
  overflow-y: auto;
  padding: 0.5rem;
`

const JsonPre = styled.pre`
  ${textRole('mono-sm')}
  white-space: pre-wrap;
  word-break: break-word;
`

const EmptyState = styled.div`
  padding: 1rem;
  ${textRole('body')}
  color: var(--color-muted-foreground);
  text-align: center;
`

/**
 * Displays current state of any registered store as a JSON tree.
 * Updates from recorded store changes without polling or importing feature stores.
 */
export function StoreInspector({ stores: externalRegistry }: StoreInspectorProps) {
  const [selected, setSelected] = useState('')
  const debug = useSyncExternalStore(storeDebugger.subscribe, storeDebugger.getSnapshot, storeDebugger.getSnapshot)
  const entries = externalRegistry
    ? Object.keys(externalRegistry).sort().map(name => ({ id: name, label: name }))
    : Object.entries(debug.stores).map(([id, entry]) => ({ id, label: `${entry.name} #${id}` }))
  if (selected && !entries.some(entry => entry.id === selected)) setSelected('')
  const capture = externalRegistry
    ? externalRegistry[selected] ? captureState(externalRegistry[selected]()) : undefined
    : debug.stores[selected]?.capture
  const snapshot = capture?.value

  return (
    <Container>
      <SelectBar>
        <Select value={selected} onValueChange={setSelected}>
          <SelectTrigger aria-label="Select store">
            <SelectValue placeholder="Select store..." />
          </SelectTrigger>
          <SelectContent>
            {entries.map(({ id, label }) => (
              <SelectItem key={id} value={id}>
                {label}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      </SelectBar>
      {!externalRegistry && debug.omittedRegistrations > 0 && <p>Omitted registrations: {debug.omittedRegistrations} (100 active instance limit).</p>}
      <Content>
        {capture ? (
          <><JsonPre>{JSON.stringify(snapshot, null, 2)}</JsonPre>{!capture.complete && <p>Some captured values are redacted or unavailable.</p>}</>
        ) : (
          <EmptyState>Select a store to inspect its state.</EmptyState>
        )}
      </Content>
    </Container>
  )
}
