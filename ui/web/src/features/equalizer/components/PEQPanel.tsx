import { useCallback, useEffect, useRef, useState } from 'react'
import { useEqBandsStore } from '../stores/eq-bands-store'
import styled, { css } from 'styled-components'
import { textRole } from '@/shared/theme'
import { Button } from '@/shared/components/ui/button'
import { Input } from '@/shared/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/shared/components/ui/select'
import { audioService } from '@/features/player/services/audio-service'
import { createResponseEvaluator, type ResponseFilter } from '../services/filter-response'

const MAX_PEQ_POINTS = 15
const FREQ_MIN = 20
const FREQ_MAX = 20000

type PEQPoint = ResponseFilter

interface PEQDraft {
  index: number
  point: PEQPoint
}

function logFreqToX(freq: number, width: number): number {
  return ((Math.log10(freq) - Math.log10(FREQ_MIN)) / (Math.log10(FREQ_MAX) - Math.log10(FREQ_MIN))) * width
}

function xToLogFreq(x: number, width: number): number {
  const ratio = x / width
  return Math.pow(10, Math.log10(FREQ_MIN) + ratio * (Math.log10(FREQ_MAX) - Math.log10(FREQ_MIN)))
}

function gainToY(gain: number, height: number): number {
  return height / 2 - (gain / 24) * height / 2
}

function yToGain(y: number, height: number): number {
  return Math.max(-24, Math.min(24, -((y - height / 2) / (height / 2)) * 24))
}

function computeResponseCurve(points: ResponseFilter[], width: number, sampleRate: number, preamp: number): string {
  const response = createResponseEvaluator(points, sampleRate, preamp)
  return Array.from({ length: 201 }, (_, index) => {
    const x = index * width / 200
    const gain = response(xToLogFreq(x, width))
    return `${index === 0 ? 'M' : 'L'} ${x},${gainToY(gain, 200)}`
  }).join(' ')
}

const Wrapper = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
`

const Canvas = styled.div`
  position: relative;
  border-radius: var(--radius-md);
  background-color: var(--color-muted);
  border: 1px solid var(--color-border);
  user-select: none;
  touch-action: none;
`

const SvgOverlay = styled.svg`
  position: absolute;
  inset: 0;
`

const DraggablePoint = styled.div<{ $selected: boolean }>`
  position: absolute;
  width: 0.75rem;
  height: 0.75rem;
  border-radius: 9999px;
  transform: translate(-50%, -50%);
  cursor: grab;
  background-color: var(--color-accent-text);
  border: 2px solid var(--color-background);
  &:focus-visible {
    outline: 2px solid var(--color-ring);
    outline-offset: 2px;
  }

  &:active { cursor: grabbing; }

  ${(p) => p.$selected && css`
    outline: 2px solid var(--color-accent-text);
    outline-offset: 2px;
  `}
`

const PointInfo = styled.div`
  display: flex;
  align-items: center;
  gap: 1rem;
  ${textRole('mono-sm')}
`

const InfoLabel = styled.span`
  color: var(--color-muted-foreground);
`

const GainLabel = styled.span<{ $positive: boolean | null }>`
  ${(p) => {
    if (p.$positive === true) return css`color: var(--color-accent-text);`
    if (p.$positive === false) return css`color: var(--color-muted-foreground);`
    return css`color: var(--color-foreground);`
  }}
`

const HelpText = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
  text-align: center;
`

const PEQWrapper = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
`

export function PEQGraph() {
  const canvasRef = useRef<HTMLDivElement>(null)
  const filters = useEqBandsStore((s) => s.filters)
  const setFilters = useEqBandsStore((s) => s.setFilters)
  const preampDb = useEqBandsStore((s) => s.preampDb)
  const enabled = useEqBandsStore((s) => s.enabled)
  const [draft, setDraft] = useState<PEQDraft | null>(null)
  const [selectedPoint, setSelectedPoint] = useState<number | null>(null)
  const [width, setWidth] = useState(600)
  const points = filters.map((filter, index) => draft?.index === index ? draft.point : filter)

  useEffect(() => {
    const canvas = canvasRef.current
    if (!canvas) return

    const observer = new ResizeObserver(entries => {
      const measured = entries[0]?.contentRect.width
      if (measured > 0) setWidth(measured)
    })

    observer.observe(canvas)
    return () => observer.disconnect()
  }, [])

  const handlePointerDown = useCallback((e: React.PointerEvent, index: number) => {
    e.preventDefault()
    e.stopPropagation()
    setDraft({ index, point: points[index] })
    setSelectedPoint(index)
    e.currentTarget.setPointerCapture(e.pointerId)
  }, [points])

  const handlePointerMove = useCallback((e: React.PointerEvent) => {
    if (draft === null || !canvasRef.current) return
    const rect = canvasRef.current.getBoundingClientRect()
    const x = e.clientX - rect.left
    const y = e.clientY - rect.top
    const freq = Math.max(FREQ_MIN, Math.min(FREQ_MAX, xToLogFreq(x, rect.width)))
    const gain = yToGain(y, rect.height)
    setDraft(current => current && ({
      ...current,
      point: { ...current.point, frequency: freq, gain },
    }))
  }, [draft])

  const handlePointerUp = useCallback(() => {
    if (!draft) return
    setFilters(filters.map((filter, index) => index === draft.index ? draft.point : filter))
    setDraft(null)
  }, [draft, filters, setFilters])

  const height = 200
  const curvePath = computeResponseCurve(enabled ? points : [], width, audioService.getProcessor()?.context?.sampleRate ?? 48000, enabled ? preampDb : 0)

  return (
    <Wrapper>
      <Canvas
        ref={canvasRef}
        style={{ height }}
        onPointerMove={handlePointerMove}
        onPointerUp={handlePointerUp}
        onPointerCancel={() => setDraft(null)}
      >
        {/* Grid lines */}
        <SvgOverlay viewBox={`0 0 ${width} ${height}`} preserveAspectRatio="none">
          {/* 0 dB line */}
          <line x1="0" y1={height / 2} x2={width} y2={height / 2} stroke="currentColor" strokeWidth="0.5" opacity={0.15} />
          {/* Frequency markers */}
          {[100, 1000, 10000].map((f) => {
            const x = logFreqToX(f, width)
            return <line key={f} x1={x} y1="0" x2={x} y2={height} stroke="currentColor" strokeWidth="0.5" opacity={0.1} />
          })}
          {/* Response curve */}
          <path d={curvePath} stroke="var(--color-accent-text)" strokeWidth="2" fill="none" opacity={0.7} vectorEffect="non-scaling-stroke" />
          {/* Fill under curve */}
          <path
            d={`${curvePath} L ${width},${height / 2} L 0,${height / 2} Z`}
            fill="var(--color-accent-text)"
            opacity={0.08}
          />
        </SvgOverlay>

        {/* Draggable points */}
        {points.map((point, i) => {
          const x = logFreqToX(point.frequency, width)
          const y = gainToY(point.gain, height)
          return (
            <DraggablePoint
              key={i}
              $selected={selectedPoint === i}
              style={{ left: x, top: y }}
              onPointerDown={(e) => handlePointerDown(e, i)}
              role="slider"
              aria-label={`Band ${i + 1}: ${point.frequency.toFixed(0)}Hz ${point.gain >= 0 ? '+' : ''}${point.gain.toFixed(1)}dB`}
              aria-valuenow={point.gain}
              aria-valuemin={-24}
              aria-valuemax={24}
              tabIndex={0}
              onFocus={() => setSelectedPoint(i)}
              onKeyDown={(event) => {
                const step = event.shiftKey ? 1 : 0.5
                let next: ResponseFilter | undefined
                if (event.key === 'ArrowUp' || event.key === 'ArrowDown') {
                  next = { ...point, gain: Math.max(-24, Math.min(24, point.gain + (event.key === 'ArrowUp' ? step : -step))) }
                } else if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
                  next = { ...point, frequency: Math.max(FREQ_MIN, Math.min(FREQ_MAX, point.frequency * (event.key === 'ArrowRight' ? 1.05 : 1 / 1.05))) }
                }
                if (next) {
                  event.preventDefault()
                  const updated = next
                  setFilters(filters.map((filter, index) => index === i ? updated : filter))
                }
              }}
            />
          )
        })}
      </Canvas>

      {/* Selected point info */}
      {selectedPoint !== null && points[selectedPoint] && (
        <PointInfo>
          <InfoLabel>
            {points[selectedPoint].frequency >= 1000
              ? `${(points[selectedPoint].frequency / 1000).toFixed(1)}K`
              : points[selectedPoint].frequency.toFixed(0)}Hz
          </InfoLabel>
          <GainLabel $positive={points[selectedPoint].gain > 0 ? true : points[selectedPoint].gain < 0 ? false : null}>
            {points[selectedPoint].gain >= 0 ? '+' : ''}{points[selectedPoint].gain.toFixed(1)}dB
          </GainLabel>
          <InfoLabel>
            Q: {points[selectedPoint].q.toFixed(2)}
          </InfoLabel>
        </PointInfo>
      )}
    </Wrapper>
  )
}

const FilterRow = styled.fieldset`
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(7rem, 1fr));
  gap: 0.5rem;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  padding: 0.75rem;
  min-width: 0;
  ${textRole('body-sm')}
`

function FilterNumber({ value, min, max, step = 1, onCommit }: {
  value: number
  min: number
  max: number
  step?: number
  onCommit: (value: number) => void
}) {
  const [draft, setDraft] = useState(String(value))
  return (
    <Input type="number" min={min} max={max} step={step} value={draft}
      onChange={event => setDraft(event.target.value)}
      onKeyDown={event => {
        if (event.key === 'Enter') event.currentTarget.blur()
      }}
      onBlur={() => {
        const number = Number(draft)
        if (draft.trim() && Number.isFinite(number) && number >= min && number <= max) onCommit(number)
        else setDraft(String(value))
      }} />
  )
}

export function PEQPanel() {
  const filters = useEqBandsStore((s) => s.filters)
  const update = useEqBandsStore((s) => s.setFilter)
  const addFilter = useEqBandsStore((s) => s.addFilter)
  const removeFilter = useEqBandsStore((s) => s.removeFilter)
  return (
    <PEQWrapper>
      <PEQGraph />
      <HelpText>Drag points or use arrow keys to adjust gain and frequency.</HelpText>
      {filters.map((filter, index) => (
        <FilterRow key={index}>
          <legend>Filter {index + 1}</legend>
          <label>
            <input type="checkbox" checked={filter.enabled} onChange={event => update(index, { enabled: event.target.checked })} />
            Enabled
          </label>
          <label>
            Type
            <Select value={filter.type} onValueChange={type => update(index, { type: type as ResponseFilter['type'] })}>
              <SelectTrigger aria-label={`Filter ${index + 1} type`}><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="peaking">Peaking</SelectItem>
                <SelectItem value="lowshelf">Low shelf</SelectItem>
                <SelectItem value="highshelf">High shelf</SelectItem>
              </SelectContent>
            </Select>
          </label>
          <label>Frequency (Hz)
            <FilterNumber key={filter.frequency} min={20} max={20000} value={filter.frequency} onCommit={frequency => update(index, { frequency })} />
          </label>
          <label>Gain (dB)
            <FilterNumber key={filter.gain} min={-24} max={24} step={0.1} value={filter.gain} onCommit={gain => update(index, { gain })} />
          </label>
          <label>Q
            <FilterNumber key={filter.q} min={0.1} max={20} step={0.1} value={filter.q} onCommit={q => update(index, { q })} />
          </label>
          <Button variant="ghost" size="xs" onClick={() => removeFilter(index)}>Remove filter {index + 1}</Button>
        </FilterRow>
      ))}
      <Button disabled={filters.length >= MAX_PEQ_POINTS} onClick={addFilter}>Add filter</Button>
    </PEQWrapper>
  )
}
