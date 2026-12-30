import { useState } from 'react'
import { Minus, Plus } from 'lucide-react'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { Slider } from '@/shared/components/ui/slider'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'

const SLOWEST = 0.5
const FASTEST = 3
const STEP = 0.05
const FAVOURITES = [1, 1.25, 1.5, 1.75, 2]

const Rows = styled.div`
  display: flex;
  flex-direction: column;
  gap: var(--space-md);
`

const SliderRow = styled.div`
  display: flex;
  align-items: center;
  gap: var(--space-sm);
`

const Value = styled.output`
  ${textRole('timecode')}
  min-width: 3.5rem;
  text-align: right;
`

const Favourites = styled.div`
  display: grid;
  grid-template-columns: repeat(${FAVOURITES.length}, 1fr);
  gap: var(--space-xs);
`

const Favourite = styled(Button)`
  ${textRole('mono-sm')}
  padding: 0;

  &[aria-pressed='true'],
  &[aria-pressed='true']:hover {
    background-color: var(--color-selected);
    color: var(--color-foreground);
  }
`

interface SpeedControlProps {
  value: number
  disabled?: boolean
  onChange: (rate: number) => void
  'aria-label'?: string
  'aria-labelledby'?: string
}

/** How fast a book plays: a slider with a button for each single step, and the speeds that are chosen most. */
export function SpeedControl({ value, disabled, onChange, ...name }: SpeedControlProps) {
  const { t } = useTranslation()
  const [draft, setDraft] = useState<number | null>(null)
  const shown = draft ?? value
  const step = (direction: 1 | -1) => {
    onChange(Math.min(FASTEST, Math.max(SLOWEST, Math.round((value + direction * STEP) * 20) / 20)))
  }

  return (
    <Rows>
      <SliderRow>
        <Button
          variant="ghost"
          size="icon"
          aria-label={t('player.spoken.speed.slower')}
          disabled={disabled || value <= SLOWEST}
          onClick={() => step(-1)}
        >
          <Minus size={16} />
        </Button>
        <Slider
          {...name}
          aria-valuetext={t('player.spoken.speed.value', { rate: shown })}
          min={SLOWEST}
          max={FASTEST}
          step={STEP}
          value={[shown]}
          disabled={disabled}
          onValueChange={([rate]) => setDraft(Math.round(rate * 20) / 20)}
          onValueCommit={([rate]) => {
            setDraft(null)
            onChange(Math.round(rate * 20) / 20)
          }}
        />
        <Button
          variant="ghost"
          size="icon"
          aria-label={t('player.spoken.speed.faster')}
          disabled={disabled || value >= FASTEST}
          onClick={() => step(1)}
        >
          <Plus size={16} />
        </Button>
        <Value>{t('player.spoken.speed.value', { rate: shown })}</Value>
      </SliderRow>
      <Favourites>
        {FAVOURITES.map(rate => (
          <Favourite
            key={rate}
            variant="secondary"
            aria-pressed={rate === value}
            disabled={disabled}
            onClick={() => onChange(rate)}
          >
            {t('player.spoken.speed.value', { rate })}
          </Favourite>
        ))}
      </Favourites>
    </Rows>
  )
}
