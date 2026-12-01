import { defineStore } from 'pinia'
import { computed, shallowRef } from 'vue'
import {
  cryptoAccountChanged,
  cryptoApiStatus,
  fetchCryptoEntitlements,
  type CryptoEntitlements,
} from './api'
import { CRYPTO_PILOT_ENABLED } from './navigation'

export const useCryptoEntitlementsStore = defineStore('crypto-entitlements', () => {
  const ownerId = shallowRef('')
  const entitlements = shallowRef<CryptoEntitlements>()
  const error = shallowRef<unknown>()
  const available = computed(() => entitlements.value?.enabled === true)
  let request: Promise<CryptoEntitlements | undefined> | undefined
  let revision = 0

  function clear(owner = '') {
    revision += 1
    ownerId.value = owner
    entitlements.value = undefined
    error.value = undefined
    request = undefined
  }

  function load(owner: string, force = false): Promise<CryptoEntitlements | undefined> {
    if (ownerId.value !== owner) clear(owner)
    if (!CRYPTO_PILOT_ENABLED || !owner) return Promise.resolve(undefined)
    if (request) return request
    if (!force && entitlements.value) return Promise.resolve(entitlements.value)

    const currentRevision = revision
    request = fetchCryptoEntitlements(owner)
      .then((data) => {
        if (revision !== currentRevision) return
        entitlements.value = data
        error.value = undefined
        return data
      })
      .catch((cause: unknown) => {
        if (revision === currentRevision) {
          error.value = cause
          if (cryptoAccountChanged(cause) || [401, 403, 419].includes(cryptoApiStatus(cause) ?? 0))
            entitlements.value = undefined
        }
        return undefined
      })
      .finally(() => {
        if (revision === currentRevision) request = undefined
      })
    return request
  }

  return { ownerId, entitlements, error, available, clear, load }
})
