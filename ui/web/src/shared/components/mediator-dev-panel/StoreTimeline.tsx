import { memo, useMemo, useRef, useState, useSyncExternalStore } from 'react'
import { useVirtualizer } from '@tanstack/react-virtual'
import styled from 'styled-components'
import { ArrowLeft } from 'lucide-react'
import { storeDebugger, type createStoreDebugger, type StateCapture, type StoreCaptures, type StoreTraceEvent } from '@/shared/stores/debug'
import { Button } from '@/shared/components/ui/button'
import type { StoreTransitionVerification } from '@/shared/stores/verify-transition'
import { reconstructCaptures } from '@/shared/stores/reconstruct-captures'
import { textRole } from '@/shared/theme'

const Container = styled.div`
  flex: 1;
  min-height: 0;
  position: relative;
  overflow: auto;
  padding: 16px;
  color: var(--color-foreground);
  ${textRole('caption')}
  h2, h3, p, pre { margin: 8px 0; }
  input { width: 100%; background: var(--color-background); color: inherit; border: 1px solid var(--color-border); padding: 8px; }
  textarea { width: 100%; background: var(--color-background); color: inherit; border: 1px solid var(--color-border); }
  details { border-bottom: 1px solid var(--color-border); padding: 8px 0; }
  summary { cursor: pointer; }
  pre { white-space: pre-wrap; overflow-wrap: anywhere; ${textRole('mono-sm')} }
`

const ParentIcon = styled(ArrowLeft)`
  vertical-align: middle;
`

const EventRow = styled.div<{ $selected: boolean }>`
  border-left: 2px solid ${({ $selected }) => $selected ? 'var(--color-primary)' : 'transparent'};
  padding-left: 16px;
`

const Inspection = styled.section`
  margin: 16px 0;
  padding: 16px;
  background: var(--color-card);
  border-radius: 12px;
  h2, h3 { ${textRole('caption')} font-weight: 600; }
`

const CaptureScroll = styled.div`
  height: 320px;
  position: relative;
  overflow: auto;
`

const Capture = memo(function Capture({ label, capture }: { label: string; capture?: StateCapture }) {
  return <>
    <h3>{label}</h3>
    {capture ? <>
      <p>{capture.complete ? 'Complete capture' : 'Incomplete capture'}</p>
      <pre>{JSON.stringify(capture.value, null, 2)}</pre>
    </> : <p>Capture unavailable.</p>}
  </>
})

function HistoricalStores({ stores }: { stores: StoreCaptures }) {
  const entries = Object.entries(stores)
  const scrollRef = useRef<HTMLDivElement>(null)
  const [closed, setClosed] = useState<ReadonlySet<string>>(() => new Set())
  const virtualizer = useVirtualizer({
    count: entries.length,
    enabled: entries.length > 50,
    getScrollElement: () => scrollRef.current,
    getItemKey: index => entries[index][0],
    estimateSize: () => 240,
    overscan: 3,
  })
  const renderCapture = ([id, entry]: typeof entries[number]) => <details key={id} open={!closed.has(id)}>
    <summary onClick={event => {
      event.preventDefault()
      setClosed(previous => {
        const next = new Set(previous)
        if (next.has(id)) next.delete(id)
        else next.add(id)
        return next
      })
    }}>{entry.name} #{id}</summary>
    <p>Captured at event #{entry.sourceEventId}</p>
    <Capture label="State capture" capture={entry.capture} />
  </details>

  if (entries.length <= 50) return entries.map(renderCapture)
  return <CaptureScroll ref={scrollRef} role="region" aria-label="Recorded store instances" tabIndex={0}
    onKeyDown={event => {
      if (event.target === event.currentTarget && event.key === 'End') {
        event.preventDefault()
        virtualizer.scrollToIndex(entries.length - 1, { align: 'end' })
      }
    }}>
    <div style={{ height: virtualizer.getTotalSize(), position: 'relative' }}>
      {virtualizer.getVirtualItems().map(row => <div key={row.key} data-index={row.index} ref={virtualizer.measureElement}
        style={{ position: 'absolute', top: 0, left: 0, width: '100%', transform: `translateY(${row.start}px)` }}>
        {renderCapture(entries[row.index])}
      </div>)}
    </div>
  </CaptureScroll>
}

function EventCapture({ event }: { event: StoreTraceEvent }) {
  if (event.kind === 'update') return <>
    <Capture label="Before capture" capture={event.before} />
    <Capture label="After capture" capture={event.after} />
  </>
  if (event.kind === 'action' && event.before) return <Capture label="Before capture" capture={event.before} />
  if (event.kind === 'resolved' && event.after) return <Capture label="After capture" capture={event.after} />
  if (event.kind === 'register') return <Capture label="Registration capture" capture={event.after} />
  return <p>This event has no state capture.</p>
}

function ActionVerification({ recorder, event }: {
  recorder: ReturnType<typeof createStoreDebugger>
  event: StoreTraceEvent
}) {
  const [result, setResult] = useState<StoreTransitionVerification | null>(null)
  return <section aria-label="Action verification">
    <Button size="sm" onClick={() => setResult(recorder.verifyAction(event.id))}>Verify action</Button>
    {result && <>
      <p role="status">{result.status === 'unavailable'
        ? `Unavailable: ${result.reason}`
        : result.status === 'match' ? 'Match: the current transition produces the recorded result.'
          : 'Mismatch: the current transition differs from the recorded result.'}</p>
      {result.status === 'mismatch' && <>
        <h3>Expected result</h3><pre>{JSON.stringify(result.expected, null, 2)}</pre>
        <h3>Recorded result</h3><pre>{JSON.stringify(result.recorded, null, 2)}</pre>
      </>}
    </>}
  </section>
}

const EventDetails = memo(function EventDetails({ event }: { event: StoreTraceEvent }) {
  return <details>
    <summary>
      #{event.id} {event.store} · {event.action} · {event.kind}
      {event.parentId !== null && <> <ParentIcon size={12} role="img" aria-label="caused by" /> #{event.parentId}</>}
    </summary>
    {event.changedKeys && <p>Changed: {event.changedKeys.join(', ')}</p>}
    {event.args && <><strong>Arguments</strong><pre>{JSON.stringify(event.args, null, 2)}</pre></>}
    {event.before && <><strong>Before</strong><pre>{JSON.stringify(event.before, null, 2)}</pre></>}
    {event.after && <><strong>After</strong><pre>{JSON.stringify(event.after, null, 2)}</pre></>}
    {event.stack && <><strong>Call stack</strong><pre>{event.stack}</pre></>}
  </details>
})

export function StoreTimeline({ debugger: recorder = storeDebugger }: { debugger?: ReturnType<typeof createStoreDebugger> }) {
  const state = useSyncExternalStore(recorder.subscribe, recorder.getSnapshot, recorder.getSnapshot)
  const [filter, setFilter] = useState('')
  const [exported, setExported] = useState<string | null>(null)
  const [selectedId, setSelectedId] = useState<number | null>(null)
  const events = state.events.filter(event => `${event.store} ${event.action} ${event.kind}`.toLowerCase().includes(filter.toLowerCase()))
  const selectedIndex = events.findIndex(event => event.id === selectedId)
  const selectedEvent = events[selectedIndex]
  if (selectedId !== null && selectedIndex === -1) setSelectedId(null)
  const history = useMemo(() => selectedId === null ? null : reconstructCaptures(state, selectedId), [state, selectedId])

  return <Container>
    <label>Filter store actions<input value={filter} onChange={event => setFilter(event.target.value)} /></label>
    <Button size="sm" onClick={() => recorder.clear()}>Clear timeline</Button>
    <Button size="sm" onClick={() => setExported(recorder.exportTrace())}>Export trace</Button>
    <p>{state.events.length} recorded events · {state.droppedEvents} older events discarded</p>
    {state.omittedRegistrations > 0 && <p>Omitted registrations: {state.omittedRegistrations} (100 active instance limit).</p>}
    <p>Parent IDs link synchronous calls. Async completions retain their action ID; updates after await are shown separately, without guessed parentage.</p>
    {exported && <label>Trace JSON<textarea readOnly aria-label="Trace JSON" value={exported} rows={8} /></label>}
    <Button size="sm" disabled={selectedIndex <= 0} onClick={() => setSelectedId(events[selectedIndex - 1].id)}>Previous event</Button>
    <Button size="sm" disabled={selectedIndex === -1 || selectedIndex === events.length - 1} onClick={() => setSelectedId(events[selectedIndex + 1].id)}>Next event</Button>
    <Inspection aria-label="Captured state">
      <h2>Captured state</h2>
      {selectedEvent ? <>
        <p>#{selectedEvent.id} {selectedEvent.store} · {selectedEvent.action} · {selectedEvent.kind}</p>
        <EventCapture event={selectedEvent} />
        <ActionVerification
          key={`${state.baseline.epoch}:${selectedEvent.instanceId}:${selectedEvent.id}:${Object.hasOwn(state.stores, selectedEvent.instanceId)}`}
          recorder={recorder}
          event={selectedEvent}
        />
      </> : <p>Select an event to inspect its captured state.</p>}
    </Inspection>
    <Inspection aria-label="Historical store captures">
      <h2>Historical store captures</h2>
      {!history ? <p>Select an event to inspect recorded stores.</p>
        : history.status === 'unavailable' ? <p>Historical captures are unavailable.</p>
          : <>
            <p>Through event #{selectedId} · history epoch {state.baseline.epoch}</p>
            <p>{history.partial ? 'Partial diagnostic captures' : 'Complete diagnostic captures'}; inspection does not restore executable state.</p>
            {Object.keys(history.stores).length === 0 && <p>No recorded stores at this event.</p>}
            <HistoricalStores key={selectedId} stores={history.stores} />
          </>}
    </Inspection>
    {events.length === 0 && <p>No matching store events.</p>}
    {events.map(event => <EventRow key={event.id} $selected={event.id === selectedId}>
      <Button size="sm" variant="ghost" aria-label={`Inspect event #${event.id}`} aria-pressed={event.id === selectedId} onClick={() => setSelectedId(event.id)}>Inspect event #{event.id}</Button>
      <EventDetails event={event} />
    </EventRow>)}
  </Container>
}
