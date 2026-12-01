type ErrorKind =
  | 'SDK_UNAVAILABLE'
  | 'NATIVE_ERROR'
  | 'CERTIFICATE_UNAVAILABLE'
  | 'CERTIFICATE_UNSUITABLE'
  | 'SIZE_LIMIT'
  | 'INVALID_SDK_OUTPUT'
  | 'INTEGRITY_ERROR'

export class CryptoError extends Error {
  constructor(
    readonly kind: ErrorKind,
    readonly code?: string,
  ) {
    super(kind)
  }
}
