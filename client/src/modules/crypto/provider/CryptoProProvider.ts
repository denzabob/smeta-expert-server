import { decodeBase64, encodeBase64, MAX_CMS_BYTES, MAX_DOCUMENT_BYTES } from './binary'
import {
  hasQualifiedCertificateMarkers,
  parseDistinguishedName,
  type DistinguishedName,
} from './certificateInfo'
import { CryptoError } from './CryptoError'

export { CryptoError } from './CryptoError'
export { describeKeyAlgorithm, type DistinguishedName } from './certificateInfo'
export { MAX_CMS_BYTES, MAX_DOCUMENT_BYTES } from './binary'

export type SignatureMode = 'detached' | 'attached'
export type CertificateReference = { thumbprint: string; store: 'CurrentUser/My' }

export type CertificateSummary = {
  reference: CertificateReference
  subject: string
  issuer: string
  validFrom: Date
  validTo: Date
  hasPrivateKey: boolean
  keyAlgorithm: string | null
  signingAllowed: boolean | null
}

export type VerifyInput = { signature: Blob } & (
  | { mode: 'detached'; document: Blob }
  | { mode: 'attached' }
)

/**
 * Сведения о подписанте из CMS. Все поля прочитаны из сертификата внутри подписи
 * и показываются как есть; отсутствующее значение означает, что SDK его не вернул.
 */
export type SignerSummary = {
  thumbprint: string | null
  /** Простое имя владельца (CN), как его отдаёт SDK. */
  subjectName: string | null
  subject: DistinguishedName
  issuerName: string | null
  issuer: DistinguishedName
  validFrom: Date | null
  validTo: Date | null
  keyAlgorithm: string | null
  /** Атрибут signingTime: время указал подписант, штампа времени в CAdES-BES нет. */
  signingTime: Date | null
  /** Результат Certificate.IsValid() локального CSP (цепочка и, если доступен, отзыв). */
  certificateStatus: 'valid' | 'invalid' | 'unknown'
  /** Есть расширения средств ЭП, обязательные для КЭП. Перечень УЦ не сверялся. */
  qualifiedMarkers: boolean | null
}

export type VerifyResult =
  | { status: 'verified'; content?: Blob; signers?: SignerSummary[] }
  | { status: 'invalid' | 'indeterminate'; code?: string; signers?: SignerSummary[] }

type SignInput = { mode: SignatureMode; document: Blob; certificate: CertificateReference }
type SignResult = { signature: Blob; verification: VerifyResult }

type Async<T> = PromiseLike<T>

interface NativeCertificate {
  Thumbprint: Async<string>
  SubjectName?: Async<string>
  IssuerName?: Async<string>
  IsValid?(): Async<{ Result: Async<boolean> }>
  Export?(encoding: number): Async<string>
  ValidFromDate: Async<Date | string>
  ValidToDate: Async<Date | string>
  HasPrivateKey(): Async<boolean>
  GetInfo(type: number): Async<string>
  PublicKey(): Async<{ Algorithm: Async<{ Value: Async<string> }> }>
  KeyUsage(): Async<{
    IsPresent: Async<boolean>
    IsDigitalSignatureEnabled: Async<boolean>
    IsNonRepudiationEnabled: Async<boolean>
  }>
}

interface NativeCertificates {
  Count: Async<number>
  Item(index: number): Async<NativeCertificate>
  Find(type: number, criteria: string): Async<NativeCertificates>
}

interface NativeStore {
  Open(location: number, name: string, mode: number): Async<void>
  Close(): Async<void>
  Certificates: Async<NativeCertificates>
}

interface NativeSigner {
  propset_Certificate(certificate: NativeCertificate): Async<void>
  propset_CheckCertificate(check: boolean): Async<void>
  propset_Options(options: number): Async<void>
}

interface NativeSignedData {
  propset_ContentEncoding(encoding: number): Async<void>
  propset_Content(content: string): Async<void>
  SignCades(
    signer: NativeSigner,
    profile: number,
    detached: boolean,
    encoding: number,
  ): Async<string>
  VerifyCades(signature: string, profile: number, detached: boolean): Async<void>
  Content: Async<string>
  Signers?: Async<NativeSignerInfos>
}

interface NativeSignerInfos {
  Count: Async<number>
  Item(index: number): Async<NativeSignerInfo>
}

interface NativeSignerInfo {
  Certificate: Async<NativeCertificate>
  SigningTime?: Async<Date | string>
}

interface NativeAbout {
  Version: Async<string>
  CSPVersion(name?: string, type?: number): Async<{ toString(): Async<string> }>
}

type NativeObjects = {
  'CAdESCOM.About': NativeAbout
  'CAdESCOM.Store': NativeStore
  'CAdESCOM.CPSigner': NativeSigner
  'CAdESCOM.CadesSignedData': NativeSignedData
}

export interface CryptoProSdk extends PromiseLike<void> {
  JSModuleVersion: string
  CAPICOM_CURRENT_USER_STORE: number
  CAPICOM_MY_STORE: string
  CAPICOM_CERTIFICATE_FIND_SHA1_HASH: number
  CAPICOM_CERT_INFO_SUBJECT_SIMPLE_NAME: number
  CAPICOM_CERT_INFO_ISSUER_SIMPLE_NAME: number
  CAPICOM_CERTIFICATE_INCLUDE_CHAIN_EXCEPT_ROOT: number
  CADESCOM_BASE64_TO_BINARY: number
  CADESCOM_CADES_BES: number
  CADESCOM_ENCODE_BASE64: number
  CreateObjectAsync<T extends keyof NativeObjects>(name: T): Async<NativeObjects[T]>
  ReleasePluginObjects?(): Async<boolean>
  getLastError(error: unknown): string
}

type SdkLoader = () => Promise<{ api: CryptoProSdk }>

const MAX_SIGNERS = 10
const MAX_CERTIFICATE_BYTES = 64 * 1024

const GOST_PUBLIC_KEY_OIDS = new Set(['1.2.643.2.2.19', '1.2.643.7.1.1.1.1', '1.2.643.7.1.1.1.2'])

export function isSigningCertificate(certificate: CertificateSummary, now = new Date()): boolean {
  return (
    certificate.hasPrivateKey &&
    certificate.validFrom <= now &&
    now <= certificate.validTo &&
    certificate.signingAllowed !== false &&
    (certificate.keyAlgorithm === null || GOST_PUBLIC_KEY_OIDS.has(certificate.keyAlgorithm))
  )
}

export class CryptoProProvider {
  constructor(private readonly loadSdk: SdkLoader) {}

  async detect(): Promise<{ sdk: string; plugin: string; csp: string | null }> {
    return this.withSdk(async (api) => {
      const about = await api.CreateObjectAsync('CAdESCOM.About')
      return {
        sdk: api.JSModuleVersion,
        plugin: await about.Version,
        csp: await optionalNativeRead(async () => (await about.CSPVersion('', 80)).toString()),
      }
    })
  }

  async listCertificates(): Promise<CertificateSummary[]> {
    return this.withSdk((api) =>
      withStore(api, async (store) => {
        const certificates = await store.Certificates
        const count = await certificates.Count
        const summaries: CertificateSummary[] = []
        for (let index = 1; index <= count; index++) {
          summaries.push(await readCertificate(await certificates.Item(index), api))
        }
        return summaries
      }),
    )
  }

  async sign(input: SignInput): Promise<SignResult> {
    const document = await readBase64(input.document, MAX_DOCUMENT_BYTES)
    return this.withSdk(async (api) => {
      const rawSignature = await withStore(api, async (store) => {
        const certificates = await store.Certificates
        const selected = await certificates.Find(
          api.CAPICOM_CERTIFICATE_FIND_SHA1_HASH,
          input.certificate.thumbprint,
        )
        if ((await selected.Count) !== 1) {
          throw new CryptoError('CERTIFICATE_UNAVAILABLE')
        }

        const certificate = await selected.Item(1)
        const summary = await readCertificate(certificate, api)
        if (summary.reference.thumbprint !== input.certificate.thumbprint) {
          throw new CryptoError('CERTIFICATE_UNAVAILABLE')
        }
        if (!isSigningCertificate(summary)) {
          throw new CryptoError('CERTIFICATE_UNSUITABLE')
        }

        const signer = await api.CreateObjectAsync('CAdESCOM.CPSigner')
        await signer.propset_Certificate(certificate)
        await signer.propset_CheckCertificate(true)
        await signer.propset_Options(api.CAPICOM_CERTIFICATE_INCLUDE_CHAIN_EXCEPT_ROOT)

        const data = await api.CreateObjectAsync('CAdESCOM.CadesSignedData')
        await data.propset_ContentEncoding(api.CADESCOM_BASE64_TO_BINARY)
        await data.propset_Content(document)
        return data.SignCades(
          signer,
          api.CADESCOM_CADES_BES,
          input.mode === 'detached',
          api.CADESCOM_ENCODE_BASE64,
        )
      })

      const bytes = decodeBase64(rawSignature, MAX_CMS_BYTES)
      if (bytes[0] !== 0x30) {
        throw new CryptoError('INVALID_SDK_OUTPUT')
      }
      const verification = await verifySignature(
        api,
        rawSignature,
        input.mode,
        input.mode === 'detached' ? document : undefined,
      )
      if (verification.status === 'invalid') {
        throw new CryptoError('INTEGRITY_ERROR', verification.code)
      }
      if (verification.status === 'verified' && input.mode === 'attached') {
        const extracted =
          verification.content && (await readBase64(verification.content, MAX_DOCUMENT_BYTES))
        if (extracted !== document) {
          throw new CryptoError('INTEGRITY_ERROR')
        }
      }
      return { signature: new Blob([bytes], { type: 'application/pkcs7-mime' }), verification }
    })
  }

  async verify(input: VerifyInput): Promise<VerifyResult> {
    const signature = await readBase64(input.signature, MAX_CMS_BYTES)
    const document =
      input.mode === 'detached' ? await readBase64(input.document, MAX_DOCUMENT_BYTES) : undefined
    return this.withSdk((api) =>
      verifySignature(api, signature, input.mode, document, { readSigners: true }),
    )
  }

  private async withSdk<T>(operation: (api: CryptoProSdk) => Promise<T>): Promise<T> {
    const { api } = await this.loadSdk()
    try {
      return await operation(api)
    } catch (error) {
      if (error instanceof CryptoError) throw error
      throw new CryptoError('NATIVE_ERROR', hresult(api, error))
    } finally {
      // The SDK release applies to the whole tab. The PoC serializes native operations.
      const release = api.ReleasePluginObjects
      if (typeof release === 'function') {
        await optionalNativeRead(() => release.call(api))
      }
    }
  }
}

async function optionalNativeRead<T>(read: () => Async<T>): Promise<T | null> {
  try {
    return await read()
  } catch {
    return null
  }
}

async function withStore<T>(
  api: CryptoProSdk,
  action: (store: NativeStore) => Promise<T>,
): Promise<T> {
  const store = await api.CreateObjectAsync('CAdESCOM.Store')
  // CAPICOM_STORE_OPEN_READ_ONLY = 0. SDK 2.4.5 does not export this constant.
  await store.Open(api.CAPICOM_CURRENT_USER_STORE, api.CAPICOM_MY_STORE, 0)
  try {
    return await action(store)
  } finally {
    // Closing must not hide a prior error or drop a signature already created.
    await optionalNativeRead(() => store.Close())
  }
}

async function readCertificate(
  certificate: NativeCertificate,
  api: CryptoProSdk,
): Promise<CertificateSummary> {
  return {
    reference: {
      thumbprint: (await certificate.Thumbprint).toUpperCase(),
      store: 'CurrentUser/My',
    },
    subject: await certificate.GetInfo(api.CAPICOM_CERT_INFO_SUBJECT_SIMPLE_NAME),
    issuer: await certificate.GetInfo(api.CAPICOM_CERT_INFO_ISSUER_SIMPLE_NAME),
    validFrom: new Date(await certificate.ValidFromDate),
    validTo: new Date(await certificate.ValidToDate),
    hasPrivateKey: await certificate.HasPrivateKey(),
    keyAlgorithm: await optionalNativeRead(
      async () => (await (await certificate.PublicKey()).Algorithm).Value,
    ),
    signingAllowed: await optionalNativeRead(async () => {
      const usage = await certificate.KeyUsage()
      return (
        !(await usage.IsPresent) ||
        (await usage.IsDigitalSignatureEnabled) ||
        (await usage.IsNonRepudiationEnabled)
      )
    }),
  }
}

async function readBase64(blob: Blob, limit: number): Promise<string> {
  if (blob.size > limit) throw new CryptoError('SIZE_LIMIT')
  return encodeBase64(new Uint8Array(await blob.arrayBuffer()))
}

async function verifySignature(
  api: CryptoProSdk,
  signature: string,
  mode: SignatureMode,
  document: string | undefined,
  options: { readSigners?: boolean } = {},
): Promise<VerifyResult> {
  let data: NativeSignedData | undefined
  let result: VerifyResult
  try {
    data = await api.CreateObjectAsync('CAdESCOM.CadesSignedData')
    await data.propset_ContentEncoding(api.CADESCOM_BASE64_TO_BINARY)
    if (document !== undefined) await data.propset_Content(document)
    await data.VerifyCades(signature, api.CADESCOM_CADES_BES, mode === 'detached')
    result =
      mode === 'detached'
        ? { status: 'verified' }
        : {
            status: 'verified',
            content: new Blob([decodeBase64(await data.Content, MAX_DOCUMENT_BYTES)]),
          }
  } catch (error) {
    const code = hresult(api, error)
    result =
      code === '0x80091007' || code === '0x80090006'
        ? { status: 'invalid', code }
        : { status: 'indeterminate', code }
  }
  if (options.readSigners && data) {
    // Сведения о подписантах дополняют итог и никогда не меняют его.
    const signers = await readSigners(api, data)
    if (signers.length) result.signers = signers
  }
  return result
}

async function readSigners(api: CryptoProSdk, data: NativeSignedData): Promise<SignerSummary[]> {
  const collection = await optionalNativeRead(async () => {
    const signers = data.Signers && (await data.Signers)
    if (!signers) return null
    return { signers, count: Number(await signers.Count) }
  })
  if (!collection || !Number.isFinite(collection.count)) return []
  const summaries: SignerSummary[] = []
  for (let index = 1; index <= Math.min(collection.count, MAX_SIGNERS); index++) {
    const summary = await optionalNativeRead(async () =>
      readSigner(api, await collection.signers.Item(index)),
    )
    if (summary) summaries.push(summary)
  }
  return summaries
}

async function readSigner(api: CryptoProSdk, info: NativeSignerInfo): Promise<SignerSummary> {
  const certificate = await info.Certificate
  const read = <T>(value: () => Async<T | null | undefined> | undefined) =>
    optionalNativeRead(async () => (await value()) ?? null)
  const subjectDn = await read(() => certificate.SubjectName)
  const issuerDn = await read(() => certificate.IssuerName)
  const valid = await read(async () => {
    if (typeof certificate.IsValid !== 'function') return null
    return Boolean(await (await certificate.IsValid()).Result)
  })
  const der = await read(async () => {
    if (typeof certificate.Export !== 'function') return null
    return decodeBase64(await certificate.Export(api.CADESCOM_ENCODE_BASE64), MAX_CERTIFICATE_BYTES)
  })
  return {
    thumbprint: (await read(() => certificate.Thumbprint))?.toUpperCase() ?? null,
    subjectName: await read(() => certificate.GetInfo(api.CAPICOM_CERT_INFO_SUBJECT_SIMPLE_NAME)),
    subject: subjectDn ? parseDistinguishedName(subjectDn) : {},
    issuerName: await read(() => certificate.GetInfo(api.CAPICOM_CERT_INFO_ISSUER_SIMPLE_NAME)),
    issuer: issuerDn ? parseDistinguishedName(issuerDn) : {},
    validFrom: toDate(await read(() => certificate.ValidFromDate)),
    validTo: toDate(await read(() => certificate.ValidToDate)),
    keyAlgorithm: await read(async () => (await (await certificate.PublicKey()).Algorithm).Value),
    signingTime: toDate(await read(() => info.SigningTime)),
    certificateStatus: valid === null ? 'unknown' : valid ? 'valid' : 'invalid',
    qualifiedMarkers: der ? hasQualifiedCertificateMarkers(der) : null,
  }
}

function toDate(value: Date | string | null): Date | null {
  if (value === null || value === '') return null
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? null : date
}

function hresult(api: CryptoProSdk, error: unknown): string | undefined {
  try {
    const value = api.getLastError(error).match(/\b0x([\da-f]{8})\b/i)?.[1]
    return value && `0x${value.toUpperCase()}`
  } catch {
    return undefined
  }
}
