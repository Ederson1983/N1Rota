import { apiDownload, apiRequest } from '../../lib/api/http'
import type { MonthlyReport, Resource } from '../../lib/api/contracts'
import { profileUrl } from '../profileUrl'

export async function fetchMonthlyReport(profileId: string, month: string, signal?: AbortSignal) {
  const response = await apiRequest<Resource<MonthlyReport>>(
    profileUrl(profileId, 'reports/monthly'),
    {
      query: { month },
      signal,
    },
  )
  return response.data
}

export function downloadMonthlyCsv(profileId: string, month: string) {
  return apiDownload(
    profileUrl(profileId, 'reports/monthly.csv'),
    { month },
    `n1rota-relatorio-${month}.csv`,
  )
}

/** PDF gerado no servidor (marca, período, totais e observações). */
export function downloadMonthlyPdf(profileId: string, month: string) {
  return apiDownload(
    profileUrl(profileId, 'reports/monthly.pdf'),
    { month },
    `n1rota-relatorio-${month}.pdf`,
  )
}
