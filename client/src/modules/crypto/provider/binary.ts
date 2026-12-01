import { CryptoError } from './CryptoError'

export const MAX_DOCUMENT_BYTES = 25 * 1024 * 1024
export const MAX_CMS_BYTES = MAX_DOCUMENT_BYTES + 1024 * 1024

// Each non-final chunk is base64-encoded without padding.
const BASE64_CHUNK_BYTES = 24 * 1024

export function encodeBase64(bytes: Uint8Array): string {
  const chunks: string[] = []
  for (let offset = 0; offset < bytes.length; offset += BASE64_CHUNK_BYTES) {
    chunks.push(btoa(String.fromCharCode(...bytes.subarray(offset, offset + BASE64_CHUNK_BYTES))))
  }
  return chunks.join('')
}

export function decodeBase64(value: string, limit: number): Uint8Array<ArrayBuffer> {
  const maxEncodedSize = Math.ceil(limit / 3) * 4
  // Accept whitespace inserted by the SDK, with a bound before making a copy.
  if (value.length > maxEncodedSize + Math.ceil(maxEncodedSize / 16)) {
    throw new CryptoError('SIZE_LIMIT')
  }
  const normalized = value.replace(/[\t\n\f\r ]/g, '')
  if (normalized.length > maxEncodedSize) throw new CryptoError('SIZE_LIMIT')

  let binary: string
  try {
    binary = atob(normalized)
  } catch {
    throw new CryptoError('INVALID_SDK_OUTPUT')
  }
  if (binary.length > limit) throw new CryptoError('SIZE_LIMIT')
  const bytes = new Uint8Array(binary.length)
  for (let index = 0; index < binary.length; index++) bytes[index] = binary.charCodeAt(index)
  return bytes
}
