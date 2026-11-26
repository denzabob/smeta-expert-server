import api from './axios'

export async function downloadProjectPositionsExcel(projectId: number): Promise<Blob> {
  const { data } = await api.get(`/api/projects/${projectId}/positions/export`, {
    responseType: 'blob',
  })

  return data as Blob
}
