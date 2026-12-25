import { useState } from 'react'
import { useQuery, useMutation } from '@tanstack/react-query'
import { useSubscriptions, useRadioOperation } from '../hooks/use-radio-stations'
import styled, { css } from 'styled-components'
import { Globe, Check } from 'lucide-react'
import { getAvailableCountries, subscribeCountry, unsubscribeCountry } from '@/features/radio/api/radio-api'
import { Input } from '@/shared/components/ui/input'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { LoadFailure } from '@/shared/components/LoadFailure'
import { toast } from 'sonner'
import { textRole } from '@/shared/theme'

const CountryGrid = styled.div`
  display: grid;
  grid-template-columns: repeat(2, 1fr);
  gap: 0.5rem;

  @media (min-width: 640px) {
    grid-template-columns: repeat(3, 1fr);
  }

  @media (min-width: 768px) {
    grid-template-columns: repeat(4, 1fr);
  }

  @media (min-width: 1024px) {
    grid-template-columns: repeat(5, 1fr);
  }
`

const Container = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
`

const FilterInput = styled(Input)`
  max-width: 20rem;
`

const CountryButton = styled.button<{ $subscribed: boolean }>`
  display: flex;
  align-items: center;
  gap: 0.5rem;
  border-radius: var(--radius-md);
  border: 1px solid;
  padding: 0.75rem;
  text-align: left;
  cursor: pointer;
  transition: background-color 0.15s, border-color 0.15s;

  ${({ $subscribed }) =>
    $subscribed
      ? css`
          border-color: color-mix(in srgb, var(--color-primary) 30%, transparent);
          background-color: color-mix(in srgb, var(--color-primary) 5%, transparent);

          &:hover {
            background-color: color-mix(in srgb, var(--color-primary) 10%, transparent);
          }
        `
      : css`
          border-color: var(--color-border);

          &:hover {
            background-color: var(--color-muted);
          }
        `}
`

const CountryInfo = styled.div`
  min-width: 0;
  flex: 1;
`

const CountryName = styled.p`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  ${textRole('body-sm')}
  font-weight: 500;
`

const StationCount = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const EmptyMessage = styled.p`
  padding: 2rem 0;
  text-align: center;
  ${textRole('body-sm')}
  color: var(--color-muted-foreground);
`

export function CountryPicker() {
  const run = useRadioOperation()
  const countriesQuery = useQuery({
    queryKey: ['radio', 'countries'],
    queryFn: ({ signal }) => getAvailableCountries(signal),
    retry: false,
  })
  const subscriptionsQuery = useSubscriptions()
  const countries = countriesQuery.data ?? []
  const subscriptions = subscriptionsQuery.data ?? []
  const loading = countriesQuery.isPending || subscriptionsQuery.isPending
  const [filter, setFilter] = useState('')
  const subscribedCodes = new Set(
    subscriptions.filter(Boolean).map((s) => s.countryCode.toUpperCase()),
  )

  const toggle = useMutation({
    mutationFn: (code: string) => run(async () => {
      const sub = subscriptions.find(
        (item) => item.countryCode.toUpperCase() === code.toUpperCase(),
      )
      if (sub) await unsubscribeCountry(sub.sourceId, code)
      else await subscribeCountry(null, code)
    }),
    onError: () => toast.error('Failed to update subscription'),
  })

  const filtered = filter
    ? countries.filter((c) =>
        c.name.toLowerCase().includes(filter.toLowerCase()) ||
        c.code.toLowerCase().includes(filter.toLowerCase())
      )
    : countries

  const sorted = [...filtered].sort((a, b) => {
    const aSub = subscribedCodes.has(a.code.toUpperCase()) ? 0 : 1
    const bSub = subscribedCodes.has(b.code.toUpperCase()) ? 0 : 1
    if (aSub !== bSub) return aSub - bSub
    return b.station_count - a.station_count
  })

  if (loading) {
    return (
      <CountryGrid>
        {Array.from({ length: 12 }).map((_, i) => (
          <Skeleton key={i} style={{ height: '5rem', borderRadius: 'var(--radius-md)' }} />
        ))}
      </CountryGrid>
    )
  }

  if (countriesQuery.isLoadingError || subscriptionsQuery.isLoadingError) {
    return (
      <LoadFailure
        message="Failed to load the countries"
        onRetry={() => {
          countriesQuery.refetch()
          subscriptionsQuery.refetch()
        }}
      />
    )
  }

  return (
    <Container>
      <FilterInput
        aria-label="Filter countries"
        placeholder="Filter countries..."
        value={filter}
        onChange={(e) => setFilter(e.target.value)}
      />

      <CountryGrid>
        {sorted.map((country) => {
          const isSubscribed = subscribedCodes.has(country.code.toUpperCase())
          const isToggling = toggle.isPending

          return (
            <CountryButton
              key={country.code}
              onClick={() => toggle.mutate(country.code)}
              disabled={isToggling}
              aria-pressed={isSubscribed}
              $subscribed={isSubscribed}
            >
              <Globe size={16} style={{ color: isSubscribed ? 'var(--color-accent-text)' : 'var(--color-muted-foreground)' }} />
              <CountryInfo>
                <CountryName>{country.name}</CountryName>
                <StationCount>
                  {country.station_count} station{country.station_count !== 1 ? 's' : ''}
                </StationCount>
              </CountryInfo>
              {isSubscribed && <Check size={14} style={{ flexShrink: 0, color: 'var(--color-accent-text)' }} />}
            </CountryButton>
          )
        })}
      </CountryGrid>

      {sorted.length === 0 && (
        <EmptyMessage>
          {filter ? 'No countries match your filter.' : 'No countries available.'}
        </EmptyMessage>
      )}
    </Container>
  )
}
