import { describe, expect, it } from 'vitest'
import {
  describeKeyAlgorithm,
  hasQualifiedCertificateMarkers,
  parseDistinguishedName,
} from './certificateInfo'

describe('parseDistinguishedName', () => {
  it('reads Russian qualified certificate attributes in Latin, Cyrillic and OID form', () => {
    expect(
      parseDistinguishedName(
        'СНИЛС=00000000000, ИНН=000000000000, OID.1.2.643.100.4=0000000000, ' +
          'OGRN=0000000000000, E=test@example.invalid, C=RU, T=Эксперт, ' +
          'O="ООО ""Ромашка, и партнёры""", SN=Иванов, G=Иван Иванович, CN=Иванов Иван Иванович',
      ),
    ).toEqual({
      inn: '000000000000',
      innLe: '0000000000',
      ogrn: '0000000000000',
      email: 'test@example.invalid',
      country: 'RU',
      title: 'Эксперт',
      organization: 'ООО "Ромашка, и партнёры"',
      surname: 'Иванов',
      givenName: 'Иван Иванович',
      commonName: 'Иванов Иван Иванович',
    })
  })

  it('accepts the spaced Cyrillic name of the legal entity INN', () => {
    expect(parseDistinguishedName('ИНН ЮЛ=7700000000, ОГРН=1000000000000')).toEqual({
      innLe: '7700000000',
      ogrn: '1000000000000',
    })
  })

  it('drops unknown and empty attributes and tolerates malformed parts', () => {
    expect(parseDistinguishedName('CN=, foo, =bar, SNILS=1, L=Москва, CN=Тест\\, ООО')).toEqual({
      commonName: 'Тест, ООО',
      locality: 'Москва',
    })
  })
})

describe('hasQualifiedCertificateMarkers', () => {
  const subjectSignTool = [0x06, 0x05, 0x2a, 0x85, 0x03, 0x64, 0x6f]
  const issuerSignTool = [0x06, 0x05, 0x2a, 0x85, 0x03, 0x64, 0x70]

  it('requires both sign tool extensions', () => {
    expect(
      hasQualifiedCertificateMarkers(new Uint8Array([0x30, ...subjectSignTool, 0, ...issuerSignTool])),
    ).toBe(true)
    expect(hasQualifiedCertificateMarkers(new Uint8Array([0x30, ...subjectSignTool]))).toBe(false)
    expect(hasQualifiedCertificateMarkers(new Uint8Array([]))).toBe(false)
  })
})

describe('describeKeyAlgorithm', () => {
  it('names GOST algorithms and keeps unknown OIDs', () => {
    expect(describeKeyAlgorithm('1.2.643.7.1.1.1.1')).toBe('ГОСТ Р 34.10-2012 (256 бит)')
    expect(describeKeyAlgorithm('1.2.840.113549.1.1.1')).toBe('1.2.840.113549.1.1.1')
    expect(describeKeyAlgorithm(null)).toBeNull()
  })
})
