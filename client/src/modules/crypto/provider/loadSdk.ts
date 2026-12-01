import { CryptoError } from './CryptoError'
import type { CryptoProSdk } from './CryptoProProvider'

declare global {
  interface Window {
    cadesplugin?: CryptoProSdk
  }
}

export function createCryptoProSdkLoader(sdkPath: string, integrity?: string): () => Promise<{ api: CryptoProSdk }> {
  let loading: Promise<{ api: CryptoProSdk }> | undefined

  return () => {
    loading ??= load()
    return loading
  }

  async function load(): Promise<{ api: CryptoProSdk }> {
    try {
      if (integrity && window.cadesplugin) throw new Error()

      if (!window.cadesplugin) {
        await new Promise<void>((resolve, reject) => {
          const script = document.createElement('script')
          script.src = sdkPath
          if (integrity) script.integrity = integrity
          script.onload = () => resolve()
          script.onerror = reject
          document.head.append(script)
        })
      }
      const api = window.cadesplugin
      if (!api || typeof api.CreateObjectAsync !== 'function') throw new Error()
      // The SDK exposes its methods on the Promise object, not on its fulfillment value.
      await api
      return { api }
    } catch {
      throw new CryptoError('SDK_UNAVAILABLE')
    }
  }
}
