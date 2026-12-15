import { useLiveCoordinator } from '@/shared/live/context';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance';
import { deletePasskeyDelete } from '@/shared/api-client/gen/endpoints';
import type { StepUpCredentials } from '../components/StepUpDialog';

export interface PasskeyInfo {
  publicId: string;
  name: string;
  createdAt: string;
  lastUsedAt: string | null;
}

/** The passkey to delete and the step-up that confirms it. */
interface PasskeyDeletion {
  publicId: string;
  stepUp: StepUpCredentials;
}

async function fetchPasskeys(signal: AbortSignal): Promise<PasskeyInfo[]> {
  const response = await AXIOS_INSTANCE.get('/api/auth/passkey', { signal });
  return response.data.data;
}

const PASSKEYS_QUERY_KEY = ['passkeys'] as const;

/** The signed-in user's passkeys; `enabled: false` holds the request back. */
export function usePasskeyList({ enabled = true }: { enabled?: boolean } = {}) {
  return useQuery({
    queryKey: PASSKEYS_QUERY_KEY,
    queryFn: ({ signal }) => fetchPasskeys(signal),
    staleTime: 30_000,
    enabled,
  });
}

export function useDeletePasskey() {
  const queryClient = useQueryClient();
  const coordinator = useLiveCoordinator();

  return useMutation({
    mutationFn: async ({ publicId, stepUp }: PasskeyDeletion) => {
      const release = coordinator?.beginMutation(['account']);
      try { return await deletePasskeyDelete(publicId, stepUp); }
      finally { release?.(); }
    },
    onSuccess: () => {
      if (!coordinator) return queryClient.invalidateQueries({ queryKey: PASSKEYS_QUERY_KEY });
    },
  });
}
