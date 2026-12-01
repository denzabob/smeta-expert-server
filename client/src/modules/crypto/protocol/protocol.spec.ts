// @vitest-environment jsdom
import { describe, expect, it } from 'vitest'
import type { SignerSummary } from '../provider/CryptoProProvider'
import { buildReport, buildReportFile } from './report'
import { fileExtension, formatFileSize, presentSigner } from './signer'
import { describeVerdict, formatMoscow, verdictTone, type ProtocolInput } from './verdict'

const signer: SignerSummary = {
  thumbprint: 'A1B2C3D4E5F60718',
  subjectName: 'Тестов Тест',
  subject: {
    commonName: 'Тестов Тест <b>Тестович</b>',
    title: 'Эксперт',
    organization: 'ООО Тест',
    inn: '000000000000',
    ogrnip: '000000000000000',
    country: 'RU',
  },
  issuerName: 'Тестовый УЦ',
  issuer: {
    organization: 'Тестовый удостоверяющий центр',
    innLe: '0000000000',
    ogrn: '0000000000000',
    country: 'RU',
    region: '77 Москва',
    locality: 'г. Москва',
    email: 'uc@example.invalid',
  },
  validFrom: new Date('2026-03-15T17:14:36Z'),
  validTo: new Date('2027-06-15T17:24:36Z'),
  keyAlgorithm: '1.2.643.7.1.1.1.1',
  signingTime: new Date('2026-12-01T16:34:25Z'),
  certificateStatus: 'valid',
  qualifiedMarkers: true,
}

function input(overrides: Partial<ProtocolInput> = {}): ProtocolInput {
  return {
    result: { status: 'verified', signers: [signer] },
    mode: 'detached',
    signature: new File([new Uint8Array(5459)], 'Заключение.pdf.sig'),
    document: new File([new Uint8Array(3379054)], 'Заключение.pdf'),
    checkedAt: new Date('2026-12-01T17:25:35Z'),
    ...overrides,
  }
}

describe('verdict', () => {
  it('formats dates in Moscow time regardless of the local zone', () => {
    expect(formatMoscow(new Date('2026-12-01T16:34:25Z'))).toBe('1 декабря 2026 г., 19:34:25 МСК')
  })

  it('maps verification statuses to tones and texts with native codes', () => {
    expect(verdictTone({ status: 'verified' })).toBe('success')
    expect(verdictTone({ status: 'invalid' })).toBe('error')
    expect(verdictTone({ status: 'indeterminate' })).toBe('warning')
    expect(describeVerdict({ result: { status: 'verified' }, mode: 'attached' }).text).toBe(
      'Документ внутри подписи не изменён после подписания.',
    )
    expect(
      describeVerdict({ result: { status: 'invalid', code: '0x80091007' }, mode: 'detached' }).text,
    ).toContain('Код 0x80091007.')
    expect(
      describeVerdict({ result: { status: 'indeterminate', code: '0x800B010E' }, mode: 'detached' })
        .text,
    ).toContain('статус отзыва')
  })
})

describe('presentSigner', () => {
  it('prepares owner and certificate lines', () => {
    const view = presentSigner(signer, new Date('2026-12-01T00:00:00Z'))
    expect(view).toMatchObject({
      name: 'Тестов Тест <b>Тестович</b>',
      title: 'Эксперт',
      organization: 'ООО Тест',
      ids: 'ИНН 000000000000 · ОГРНИП 000000000000000',
      qualifiedState: 'true',
      issuer: 'Тестовый удостоверяющий центр',
      validity: 'с 15.03.2026 по 15.06.2027',
      algorithm: 'ГОСТ Р 34.10-2012 (256 бит)',
      statusState: 'valid',
      thumbprint: 'A1B2 C3D4 E5F6 0718',
      signingTime: 'Подпись создана 1 декабря 2026 г., 19:34:25 МСК.',
    })
  })

  it('marks an expired certificate and missing optional fields', () => {
    const view = presentSigner(
      { ...signer, subject: {}, thumbprint: null, signingTime: null, qualifiedMarkers: null },
      new Date('2028-01-01T00:00:00Z'),
    )
    expect(view.name).toBe('Тестов Тест')
    expect(view.title).toBe('Должность не указана')
    expect(view.validity).toContain('срок истёк')
    expect(view.thumbprint).toBeNull()
    expect(view.signingTime).toBeNull()
    expect(view.qualified).toBe('Квалификация сертификата не определена')
  })

  it('formats file labels', () => {
    expect(fileExtension('Заключение.pdf')).toBe('PDF')
    expect(fileExtension('без-расширения')).toBe('FILE')
    expect(formatFileSize(3379054)).toBe('3,2 МиБ')
  })
})

describe('report', () => {
  it('builds the printable protocol as text without interpreting certificate markup', () => {
    const report = buildReport(input())
    expect(report.dataset.tone).toBe('success')
    expect(report.querySelector('b')).toBeNull()
    const text = report.textContent ?? ''
    expect(text).toContain('Протокол сформирован в Призма Крипто, 1 декабря 2026 г., 20:25:35 МСК')
    // ru-RU разделяет разряды неразрывным пробелом.
    expect(text).toMatch(/Размер 3\s379\s054 байт/)
    expect(text).toContain('Под документом поставлена 1 подпись')
    expect(text).toContain('Тестов Тест <b>Тестович</b>')
    expect(text).toContain('ИНН ЮЛ: 0000000000')
    expect(text).toContain('RU, 77 Москва, г. Москва')
    expect(text).toContain('ГОСТ Р 34.10-2012 (256 бит) (1.2.643.7.1.1.1.1)')
    expect(text).toContain('(дата не проверена)')
  })

  it('declines the signature count and handles a missing signer list', () => {
    expect(
      buildReport(input({ result: { status: 'verified', signers: [signer, signer] } })).textContent,
    ).toContain('поставлены 2 подписи')
    const report = buildReport(input({ result: { status: 'indeterminate', code: '0x800B010A' } }))
    expect(report.dataset.tone).toBe('warning')
    expect(report.textContent).toContain('Сведения о подписях недоступны')
  })

  it('exports a standalone file without scripts', async () => {
    const html = await buildReportFile(input()).text()
    expect(html).toContain("default-src 'none'")
    expect(html).toContain('@page')
    expect(html).toContain('Тестов Тест &lt;b&gt;Тестович&lt;/b&gt;')
    expect(html).not.toMatch(/<script/i)
  })
})
