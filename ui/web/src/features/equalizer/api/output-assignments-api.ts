import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { apiPath } from '@/shared/api-client/api-path'

export interface OutputAssignment {
  publicId: string
  devicePublicId: string
  outputKey: string
  label: string
  profilePublicId: string
}

export type OutputAssignmentInput = Omit<OutputAssignment, 'publicId'>

export async function listOutputAssignments(signal?: AbortSignal): Promise<OutputAssignment[]> {
  const response = await AXIOS_INSTANCE.get('/api/user/eq-output-assignments/', { signal })
  return response.data.data.assignments
}

export async function saveOutputAssignment(input: OutputAssignmentInput, publicId?: string): Promise<void> {
  if (publicId) {
    await AXIOS_INSTANCE.put(apiPath`/api/user/eq-output-assignments/${publicId}`, input)
  } else {
    await AXIOS_INSTANCE.post('/api/user/eq-output-assignments/', input)
  }
}

export async function deleteOutputAssignment(publicId: string): Promise<void> {
  await AXIOS_INSTANCE.delete(apiPath`/api/user/eq-output-assignments/${publicId}`)
}
