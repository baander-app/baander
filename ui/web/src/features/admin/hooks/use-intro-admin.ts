import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { introAdminApi, introAdminKeys, type IntroCorrection } from '../api/intro-admin-api'
import { useAdminMutationTools } from './use-admin-mutation'

export function useIntroSettings(library: string) {
  const client = useQueryClient()
  const { run, invalidate } = useAdminMutationTools(['libraries', 'catalog', 'admin-jobs'])
  const settings = useQuery({
    queryKey: introAdminKeys.settings(library),
    queryFn: ({ signal }) => introAdminApi.settings(library, signal),
  })
  const save = useMutation({
    mutationFn: (enabled: boolean) => run(() => introAdminApi.setEnabled(library, enabled)),
    onSuccess: async data => {
      client.setQueryData(introAdminKeys.settings(library), data)
      await invalidate(introAdminKeys.all)
    },
  })
  return { settings, save }
}

export function useIntroSeason(library: string, season: string) {
  const client = useQueryClient()
  const { run, invalidate } = useAdminMutationTools(['catalog', 'admin-jobs'])
  const key = introAdminKeys.season(library, season)
  const placements = useQuery({
    queryKey: key,
    queryFn: ({ signal }) => introAdminApi.season(library, season, signal),
  })
  const rerun = useMutation({
    mutationFn: () => run(() => introAdminApi.analyze(library, season)),
    onSuccess: () => invalidate(key),
  })
  const correct = useMutation({
    mutationFn: ({ episode, placement, correction }: { episode: string; placement: string; correction: IntroCorrection }) =>
      run(() => introAdminApi.correct(library, season, episode, placement, correction)),
    onSuccess: async () => {
      await client.invalidateQueries({ queryKey: key })
      await invalidate(['catalog'])
    },
  })
  return { placements, rerun, correct }
}
