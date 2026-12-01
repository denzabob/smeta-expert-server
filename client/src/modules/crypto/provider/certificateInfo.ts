/** Поля X.500 имени, которые показываются в протоколе проверки. */
export type DistinguishedName = {
  commonName?: string
  surname?: string
  givenName?: string
  title?: string
  organization?: string
  unit?: string
  inn?: string
  innLe?: string
  ogrn?: string
  ogrnip?: string
  country?: string
  region?: string
  locality?: string
  street?: string
  email?: string
}

// КриптоПро печатает российские атрибуты по-разному в зависимости от версии CSP:
// краткими латинскими именами, кириллицей или в виде OID.
const ATTRIBUTE_KEYS: Record<string, keyof DistinguishedName> = {
  CN: 'commonName',
  SN: 'surname',
  G: 'givenName',
  GN: 'givenName',
  GIVENNAME: 'givenName',
  T: 'title',
  TITLE: 'title',
  O: 'organization',
  OU: 'unit',
  INN: 'inn',
  'ИНН': 'inn',
  'OID.1.2.643.3.131.1.1': 'inn',
  '1.2.643.3.131.1.1': 'inn',
  INNLE: 'innLe',
  'ИННЮЛ': 'innLe',
  'ИНН ЮЛ': 'innLe',
  'OID.1.2.643.100.4': 'innLe',
  '1.2.643.100.4': 'innLe',
  OGRN: 'ogrn',
  'ОГРН': 'ogrn',
  'OID.1.2.643.100.1': 'ogrn',
  '1.2.643.100.1': 'ogrn',
  OGRNIP: 'ogrnip',
  'ОГРНИП': 'ogrnip',
  'OID.1.2.643.100.5': 'ogrnip',
  '1.2.643.100.5': 'ogrnip',
  C: 'country',
  S: 'region',
  ST: 'region',
  L: 'locality',
  STREET: 'street',
  E: 'email',
  EMAIL: 'email',
  EMAILADDRESS: 'email',
}

/**
 * Разбирает строку вида `CN=Иванов Иван, O="ООО ""Ромашка""", ИНН=...`.
 * Неизвестные атрибуты, в том числе СНИЛС, отбрасываются: в протокол они не попадают.
 */
export function parseDistinguishedName(value: string): DistinguishedName {
  const result: DistinguishedName = {}
  for (const part of splitRdn(value)) {
    const separator = part.indexOf('=')
    if (separator <= 0) continue
    const key = ATTRIBUTE_KEYS[part.slice(0, separator).trim().toUpperCase()]
    const raw = part.slice(separator + 1).trim()
    if (!key || !raw) continue
    const text = unquote(raw)
    if (text && result[key] === undefined) result[key] = text
  }
  return result
}

function splitRdn(value: string): string[] {
  const parts: string[] = []
  let current = ''
  let quoted = false
  for (let index = 0; index < value.length; index++) {
    const char = value[index]!
    if (char === '"') {
      // Удвоенная кавычка внутри значения остаётся частью текста.
      if (quoted && value[index + 1] === '"') {
        current += '""'
        index++
        continue
      }
      quoted = !quoted
      current += char
    } else if (char === '\\' && index + 1 < value.length) {
      current += char + value[index + 1]
      index++
    } else if ((char === ',' || char === ';') && !quoted) {
      parts.push(current)
      current = ''
    } else {
      current += char
    }
  }
  parts.push(current)
  return parts
}

function unquote(value: string): string {
  if (value.length >= 2 && value.startsWith('"') && value.endsWith('"')) {
    return value.slice(1, -1).replace(/""/g, '"').trim()
  }
  return value.replace(/\\(.)/g, '$1').trim()
}

// DER-кодировки OID расширений subjectSignTool (1.2.643.100.111) и issuerSignTool
// (1.2.643.100.112). Оба обязательны для квалифицированного сертификата (приказ ФСБ № 795).
const SUBJECT_SIGN_TOOL = [0x06, 0x05, 0x2a, 0x85, 0x03, 0x64, 0x6f]
const ISSUER_SIGN_TOOL = [0x06, 0x05, 0x2a, 0x85, 0x03, 0x64, 0x70]

/**
 * Предварительный признак квалифицированного сертификата по составу расширений.
 * Не заменяет сверку удостоверяющего центра с перечнем аккредитованных УЦ.
 */
export function hasQualifiedCertificateMarkers(der: Uint8Array): boolean {
  return contains(der, SUBJECT_SIGN_TOOL) && contains(der, ISSUER_SIGN_TOOL)
}

function contains(haystack: Uint8Array, needle: number[]): boolean {
  outer: for (let index = 0; index <= haystack.length - needle.length; index++) {
    for (let offset = 0; offset < needle.length; offset++) {
      if (haystack[index + offset] !== needle[offset]) continue outer
    }
    return true
  }
  return false
}

const KEY_ALGORITHMS: Record<string, string> = {
  '1.2.643.7.1.1.1.1': 'ГОСТ Р 34.10-2012 (256 бит)',
  '1.2.643.7.1.1.1.2': 'ГОСТ Р 34.10-2012 (512 бит)',
  '1.2.643.2.2.19': 'ГОСТ Р 34.10-2001',
}

export function describeKeyAlgorithm(oid: string | null): string | null {
  if (!oid) return null
  return KEY_ALGORITHMS[oid] ?? oid
}
