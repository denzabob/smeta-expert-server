import { describe, expect, it, vi } from 'vitest'
import { CryptoProProvider, MAX_DOCUMENT_BYTES, type CryptoProSdk } from './CryptoProProvider'
import { encodeBase64 } from './binary'

const reference = { thumbprint: 'TEST-THUMBPRINT', store: 'CurrentUser/My' } as const
const cms = new Uint8Array([0x30, 0x03, 0x02, 0x01, 0x10])
const documentBytes = Uint8Array.from({ length: 60_001 }, (_, index) => index % 256)
const document = new Blob([documentBytes])

function fixture() {
  const certificate = {
    Thumbprint: 'test-thumbprint',
    ValidFromDate: new Date('2000-01-01T00:00:00Z'),
    ValidToDate: new Date('2099-12-31T23:59:59Z'),
    HasPrivateKey: vi.fn().mockResolvedValue(true),
    GetInfo: vi.fn().mockResolvedValue('Тестовый сертификат'),
    PublicKey: vi.fn().mockResolvedValue({ Algorithm: { Value: '1.2.643.7.1.1.1.1' } }),
    KeyUsage: vi.fn().mockResolvedValue({ IsPresent: false }),
  }
  const certificates = {
    Count: 1,
    Item: vi.fn().mockResolvedValue(certificate),
    Find: vi.fn().mockImplementation(async () => certificates),
  }
  const store = {
    Open: vi.fn().mockResolvedValue(undefined),
    Close: vi.fn().mockResolvedValue(undefined),
    Certificates: certificates,
  }
  const signer = {
    propset_Certificate: vi.fn().mockResolvedValue(undefined),
    propset_CheckCertificate: vi.fn().mockResolvedValue(undefined),
    propset_Options: vi.fn().mockResolvedValue(undefined),
  }
  const createSignedData = () => ({
    propset_ContentEncoding: vi.fn().mockResolvedValue(undefined),
    propset_Content: vi.fn().mockResolvedValue(undefined),
    SignCades: vi.fn().mockResolvedValue(encodeBase64(cms)),
    VerifyCades: vi.fn().mockResolvedValue(undefined),
    Content: Buffer.from(documentBytes).toString('base64'),
  })
  const signData = createSignedData()
  const verifyData = createSignedData()
  const signedDataQueue = [signData, verifyData]
  const nativeObjects = {
    'CAdESCOM.Store': store,
    'CAdESCOM.CPSigner': signer,
  }
  const sdk = {
    CAPICOM_CURRENT_USER_STORE: 2,
    CAPICOM_MY_STORE: 'My',
    CAPICOM_CERTIFICATE_FIND_SHA1_HASH: 0,
    CAPICOM_CERT_INFO_SUBJECT_SIMPLE_NAME: 0,
    CAPICOM_CERT_INFO_ISSUER_SIMPLE_NAME: 1,
    CAPICOM_CERTIFICATE_INCLUDE_CHAIN_EXCEPT_ROOT: 0,
    CADESCOM_BASE64_TO_BINARY: 1,
    CADESCOM_CADES_BES: 1,
    CADESCOM_ENCODE_BASE64: 0,
    getLastError: (error: unknown) => String(error),
    ReleasePluginObjects: vi.fn().mockResolvedValue(true),
    CreateObjectAsync: vi
      .fn()
      .mockImplementation(async (name: keyof typeof nativeObjects | 'CAdESCOM.CadesSignedData') =>
        name === 'CAdESCOM.CadesSignedData' ? signedDataQueue.shift() : nativeObjects[name],
      ),
  }
  const loadSdk = vi.fn().mockResolvedValue({ api: sdk as unknown as CryptoProSdk })
  return {
    provider: new CryptoProProvider(loadSdk),
    store,
    certificate,
    certificates,
    signer,
    sdk,
    signData,
    verifyData,
    loadSdk,
  }
}

describe('CryptoProProvider SDK contract', () => {
  it('passes exact bytes, explicitly sets detached CAdES-BES and checks the result with a different native object', async () => {
    const state = fixture()
    const result = await state.provider.sign({ document, certificate: reference, mode: 'detached' })

    expect(state.store.Open).toHaveBeenCalledWith(2, 'My', 0)
    expect(state.certificates.Find).toHaveBeenCalledWith(0, reference.thumbprint)
    expect(state.signer.propset_Certificate).toHaveBeenCalledWith(state.certificate)
    expect(state.signer.propset_CheckCertificate).toHaveBeenCalledWith(true)
    expect(state.signData.propset_ContentEncoding).toHaveBeenCalledWith(1)
    const base64Document = Buffer.from(documentBytes).toString('base64')
    expect(state.signData.propset_Content).toHaveBeenCalledWith(base64Document)
    expect(state.verifyData.propset_Content).toHaveBeenCalledWith(base64Document)
    expect(state.signData.SignCades).toHaveBeenCalledWith(state.signer, 1, true, 0)
    expect(state.verifyData.VerifyCades).toHaveBeenCalledWith(encodeBase64(cms), 1, true)
    expect(new Uint8Array(await result.signature.arrayBuffer())).toEqual(cms)
    expect(state.store.Close).toHaveBeenCalledTimes(1)
    expect(state.sdk.ReleasePluginObjects).toHaveBeenCalledTimes(1)
    expect(state.store.Close.mock.invocationCallOrder[0]).toBeLessThan(
      state.sdk.ReleasePluginObjects.mock.invocationCallOrder[0]!,
    )
    expect(state.verifyData.VerifyCades.mock.invocationCallOrder[0]).toBeLessThan(
      state.sdk.ReleasePluginObjects.mock.invocationCallOrder[0]!,
    )
  })

  it('preserves the result of successive operations when native cleanup rejects', async () => {
    const state = fixture()
    state.sdk.ReleasePluginObjects.mockRejectedValue(new Error('cleanup failed'))
    await expect(state.provider.listCertificates()).resolves.toHaveLength(1)
    const result = await state.provider.sign({ document, certificate: reference, mode: 'detached' })
    expect(new Uint8Array(await result.signature.arrayBuffer())).toEqual(cms)
    expect(result.verification).toEqual({ status: 'verified' })
    expect(state.sdk.ReleasePluginObjects).toHaveBeenCalledTimes(2)
  })

  it('uses the attached mode and returns only SDK-extracted content', async () => {
    const state = fixture()
    const result = await state.provider.sign({ document, certificate: reference, mode: 'attached' })
    expect(state.signData.SignCades).toHaveBeenCalledWith(state.signer, 1, false, 0)
    expect(state.verifyData.VerifyCades).toHaveBeenCalledWith(encodeBase64(cms), 1, false)
    expect(state.verifyData.propset_Content).not.toHaveBeenCalled()
    expect(result.verification.status).toBe('verified')
    if (result.verification.status !== 'verified' || !result.verification.content) throw new Error()
    expect(new Uint8Array(await result.verification.content.arrayBuffer())).toEqual(documentBytes)
  })

  it('rejects attached output when the extracted content differs from the original', async () => {
    const state = fixture()
    state.verifyData.Content = 'aW5jb3JyZWN0'
    await expect(
      state.provider.sign({ document, certificate: reference, mode: 'attached' }),
    ).rejects.toMatchObject({ kind: 'INTEGRITY_ERROR' })
  })

  it('preserves a created signature while reporting an unclassified verification failure', async () => {
    const state = fixture()
    state.verifyData.VerifyCades.mockRejectedValue(new Error('private data 0x800B0109'))
    const result = await state.provider.sign({ document, certificate: reference, mode: 'detached' })
    expect(result.verification).toEqual({ status: 'indeterminate', code: '0x800B0109' })
    expect(new Uint8Array(await result.signature.arrayBuffer())).toEqual(cms)
  })

  it('reports an invalid signature only for an explicit crypto mismatch', async () => {
    const state = fixture()
    state.signData.VerifyCades.mockRejectedValue(new Error('private data 0x80091007'))
    await expect(
      state.provider.verify({ signature: new Blob([cms]), document, mode: 'detached' }),
    ).resolves.toEqual({ status: 'invalid', code: '0x80091007' })
  })

  it('does not make the created signature available when post-verification proves a mismatch', async () => {
    const state = fixture()
    state.verifyData.VerifyCades.mockRejectedValue(new Error('private data 0x80091007'))
    await expect(
      state.provider.sign({ document, certificate: reference, mode: 'detached' }),
    ).rejects.toMatchObject({ kind: 'INTEGRITY_ERROR', code: '0x80091007' })
  })

  it('reads the certificate summary without retaining native handles', async () => {
    const state = fixture()
    await expect(state.provider.listCertificates()).resolves.toMatchObject([
      {
        reference,
        subject: 'Тестовый сертификат',
        issuer: 'Тестовый сертификат',
        hasPrivateKey: true,
        keyAlgorithm: '1.2.643.7.1.1.1.1',
        signingAllowed: true,
      },
    ])
    expect(state.store.Close).toHaveBeenCalledTimes(1)
  })

  it('uses freshly opened certificate handles and closes the store when signing fails', async () => {
    const state = fixture()
    state.signData.SignCades.mockRejectedValue(new Error('private data 0x80090016'))
    state.sdk.ReleasePluginObjects.mockRejectedValue(new Error('cleanup failed'))
    await expect(
      state.provider.sign({ document, certificate: reference, mode: 'detached' }),
    ).rejects.toMatchObject({ message: 'NATIVE_ERROR', code: '0x80090016' })
    expect(state.store.Close).toHaveBeenCalledTimes(1)
    expect(state.verifyData.VerifyCades).not.toHaveBeenCalled()
    expect(state.sdk.ReleasePluginObjects).toHaveBeenCalledTimes(1)
  })

  it('closes the store and does not sign when the selected certificate has lost its key', async () => {
    const state = fixture()
    state.certificate.HasPrivateKey.mockResolvedValue(false)
    await expect(
      state.provider.sign({ document, certificate: reference, mode: 'detached' }),
    ).rejects.toMatchObject({ kind: 'CERTIFICATE_UNSUITABLE' })
    expect(state.store.Close).toHaveBeenCalledTimes(1)
    expect(state.signData.SignCades).not.toHaveBeenCalled()
  })

  it('enforces input bounds before invoking the SDK', async () => {
    const state = fixture()
    const oversized = { size: MAX_DOCUMENT_BYTES + 1, arrayBuffer: vi.fn() } as unknown as Blob
    await expect(
      state.provider.sign({ document: oversized, certificate: reference, mode: 'detached' }),
    ).rejects.toMatchObject({ kind: 'SIZE_LIMIT' })
    expect(state.loadSdk).not.toHaveBeenCalled()
    expect(oversized.arrayBuffer).not.toHaveBeenCalled()
  })

  it('returns signer details read from the verified CMS without changing the verdict', async () => {
    const state = fixture()
    const der = new Uint8Array([
      0x30, 0x06, 0x05, 0x2a, 0x85, 0x03, 0x64, 0x6f, 0x06, 0x05, 0x2a, 0x85, 0x03, 0x64, 0x70,
    ])
    const signerCertificate = {
      ...state.certificate,
      SubjectName: 'T=Эксперт, O=ООО Тест, SN=Иванов, G=Иван, CN=Иванов Иван',
      IssuerName: 'O=Тестовый УЦ, CN=Тестовый УЦ',
      IsValid: vi.fn().mockResolvedValue({ Result: true }),
      Export: vi.fn().mockResolvedValue(encodeBase64(der)),
    }
    const signerInfo = {
      Certificate: signerCertificate,
      SigningTime: '2026-12-01T16:34:25Z',
    }
    Object.assign(state.signData, {
      Signers: { Count: 1, Item: vi.fn().mockResolvedValue(signerInfo) },
    })

    const result = await state.provider.verify({
      signature: new Blob([cms]),
      document,
      mode: 'detached',
    })

    expect(signerCertificate.Export).toHaveBeenCalledWith(0)
    expect(result).toEqual({
      status: 'verified',
      signers: [
        {
          thumbprint: 'TEST-THUMBPRINT',
          subjectName: 'Тестовый сертификат',
          subject: {
            title: 'Эксперт',
            organization: 'ООО Тест',
            surname: 'Иванов',
            givenName: 'Иван',
            commonName: 'Иванов Иван',
          },
          issuerName: 'Тестовый сертификат',
          issuer: { organization: 'Тестовый УЦ', commonName: 'Тестовый УЦ' },
          validFrom: new Date('2000-01-01T00:00:00Z'),
          validTo: new Date('2099-12-31T23:59:59Z'),
          keyAlgorithm: '1.2.643.7.1.1.1.1',
          signingTime: new Date('2026-12-01T16:34:25Z'),
          certificateStatus: 'valid',
          qualifiedMarkers: true,
        },
      ],
    })
    expect(state.signData.VerifyCades.mock.invocationCallOrder[0]).toBeLessThan(
      state.sdk.ReleasePluginObjects.mock.invocationCallOrder[0]!,
    )
  })

  it('keeps the verdict and reports unknown fields when signer details cannot be read', async () => {
    const state = fixture()
    state.signData.VerifyCades.mockRejectedValue(new Error('private data 0x80091007'))
    const brokenCertificate = {
      ...state.certificate,
      IsValid: vi.fn().mockRejectedValue(new Error('revocation offline')),
      Export: vi.fn().mockRejectedValue(new Error('export failed')),
    }
    Object.assign(state.signData, {
      Signers: {
        Count: 2,
        Item: vi
          .fn()
          .mockResolvedValueOnce({ Certificate: brokenCertificate })
          .mockRejectedValueOnce(new Error('broken signer')),
      },
    })

    const result = await state.provider.verify({
      signature: new Blob([cms]),
      document,
      mode: 'detached',
    })

    expect(result).toMatchObject({
      status: 'invalid',
      code: '0x80091007',
      signers: [
        {
          subject: {},
          signingTime: null,
          certificateStatus: 'unknown',
          qualifiedMarkers: null,
        },
      ],
    })
  })

  it('does not read signer details during the post-sign self-check', async () => {
    const state = fixture()
    const Item = vi.fn()
    Object.assign(state.verifyData, { Signers: { Count: 1, Item } })
    const result = await state.provider.sign({ document, certificate: reference, mode: 'detached' })
    expect(result.verification).toEqual({ status: 'verified' })
    expect(Item).not.toHaveBeenCalled()
  })

  it('passes the empty document to the SDK for both signing and detached verification', async () => {
    const state = fixture()
    await state.provider.sign({ document: new Blob([]), certificate: reference, mode: 'detached' })
    expect(state.signData.propset_Content).toHaveBeenCalledWith('')
    expect(state.verifyData.propset_Content).toHaveBeenCalledWith('')
  })
})
