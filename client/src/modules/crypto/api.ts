import { isAxiosError } from 'axios'
import api from '@/api/axios'
import type { CryptoAccounting, CryptoOutcome } from './signOperation'

export type CryptoEntitlements = {
  enabled: boolean
  can_sign: boolean
  can_verify: boolean
  limit: number | null
  used: number
  reserved: number
  remaining: number | null
  period_end: string
  timezone: string
  plan_code: string
}

function requestConfig(owner: string) {
  return {
    baseURL: '/',
    preservePageOnAuthFailure: true,
    timeout: 10000,
    headers: { 'X-Crypto-Account': owner },
  }
}
const prefix = '/api/crypto'
const operation = (id: string, method: string) =>
  `${prefix}/operations/${encodeURIComponent(id)}/${method}`

export async function fetchCryptoEntitlements(owner: string): Promise<CryptoEntitlements> {
  const { data } = await api.get<CryptoEntitlements>(`${prefix}/entitlements`, requestConfig(owner))
  return data
}

export function cryptoAccountingFor(owner: string, onAccountChanged: () => void): CryptoAccounting {
  const config = requestConfig(owner)
  function checkAccount<T>(request: Promise<T>): Promise<T> {
    return request.catch((error: unknown) => {
      if (cryptoAccountChanged(error)) onAccountChanged()
      throw error
    })
  }
  return {
    async reserve(requestId) {
      const { data } = await checkAccount(
        api.post<Awaited<ReturnType<CryptoAccounting['reserve']>>>(
          `${prefix}/operations/reserve`,
          { request_id: requestId, kind: 'document_signing', quantity: 1 },
          config,
        ),
      )
      return data
    },
    async start({ operationId, slotId }) {
      const { data } = await checkAccount(
        api.post<{ start_granted: boolean }>(
          operation(operationId, 'start'),
          { slot_id: slotId },
          config,
        ),
      )
      return data
    },
    async settle({ operationId, slotId }, outcome: CryptoOutcome) {
      const { data } = await checkAccount(
        api.post<{ charged: boolean }>(
          operation(operationId, 'settle'),
          { slot_id: slotId, outcome },
          config,
        ),
      )
      return data
    },
    async cancel(operationId) {
      await checkAccount(api.post(operation(operationId, 'cancel'), undefined, config))
    },
  }
}

export function cryptoAccountChanged(error: unknown): boolean {
  return isAxiosError<{ code?: string }>(error) && error.response?.data?.code === 'ACCOUNT_CHANGED'
}

export function cryptoApiStatus(error: unknown): number | undefined {
  return isAxiosError(error) ? error.response?.status : undefined
}

export function cryptoApiMessage(error: unknown): string | undefined {
  if (!isAxiosError<{ code?: string }>(error)) return
  const code = error.response?.data?.code
  const status = error.response?.status

  if (status === 401 || status === 419)
    return 'Сеанс завершён. Сохраните готовый результат и войдите в PrismCore заново.'
  if (code === 'ACCOUNT_CHANGED')
    return 'Аккаунт PrismCore изменился. Откройте рабочее место заново.'
  if (code === 'QUOTA_EXCEEDED') return 'Лимит подписаний исчерпан.'
  if (code === 'RESERVATION_EXPIRED') return 'Резерв истёк. Запустите подписание заново.'
  if (code === 'FEATURE_DISABLED' || status === 403)
    return 'Подписание недоступно для этого аккаунта.'
  if (status === 429) return 'Слишком много запросов. Повторите позже.'
  return 'Сервис учёта недоступен. Повторите позже.'
}
