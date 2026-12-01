import { formatSize } from './dropzone'
import {
  describeKeyAlgorithm,
  type SignatureMode,
  type SignerSummary,
  type VerifyResult,
} from '../src/modules/crypto/provider/CryptoProProvider'

export type ProtocolInput = {
  result: VerifyResult
  mode: SignatureMode
  signature: File
  /** Исходный файл для откреплённой подписи. */
  document?: File
  checkedAt: Date
}

export type Tone = 'success' | 'error' | 'warning'

const dateFormat = new Intl.DateTimeFormat('ru-RU', { dateStyle: 'short' })
const moscowDate = new Intl.DateTimeFormat('ru-RU', {
  timeZone: 'Europe/Moscow',
  day: 'numeric',
  month: 'long',
  year: 'numeric',
})
const moscowTime = new Intl.DateTimeFormat('ru-RU', {
  timeZone: 'Europe/Moscow',
  hour: '2-digit',
  minute: '2-digit',
  second: '2-digit',
})

/** Дата и время по Москве: «1 декабря 2026 г., 20:25:35 МСК». */
export function formatMoscow(date: Date): string {
  return `${moscowDate.format(date)}, ${moscowTime.format(date)} МСК`
}

/**
 * Заполняет протокол. Сведения из сертификата недоверенные, поэтому
 * пишутся только через textContent, без HTML-разметки.
 */
export function renderProtocol(root: HTMLElement, input: ProtocolInput): void {
  const { result } = input
  const tone = verdictTone(result)
  const verdict = describeVerdict(input)

  const sheet = required(root, '#protocol-sheet')
  sheet.dataset.tone = tone
  required(root, '#protocol-date').textContent =
    `Сформирован ${formatMoscow(input.checkedAt)}`

  const verdictBanner = required(root, '#protocol-verdict')
  verdictBanner.dataset.tone = tone
  setIcon(verdictBanner, tone)
  field(verdictBanner, 'text').textContent = verdict.banner

  const documentChip = required(root, '#protocol-document')
  if (input.mode === 'detached' && input.document) {
    fillChip(documentChip, input.document.name, formatSize(input.document.size))
  } else {
    const content = result.status === 'verified' ? result.content : undefined
    fillChip(
      documentChip,
      'Внутри подписи',
      content ? `Присоединённая подпись · ${formatSize(content.size)}` : 'Присоединённая подпись',
    )
  }
  fillChip(required(root, '#protocol-signature'), input.signature.name, formatSize(input.signature.size))

  const template = required<HTMLTemplateElement>(document, '#signer-template')
  const signers = result.signers?.length ? result.signers : [undefined]
  required(root, '#protocol-signers').replaceChildren(
    ...signers.map((signer) => renderSigner(template, signer, tone, verdict, input.checkedAt)),
  )
}

function renderSigner(
  template: HTMLTemplateElement,
  signer: SignerSummary | undefined,
  tone: Tone,
  verdict: Verdict,
  now: Date,
): HTMLElement {
  const card = template.content.firstElementChild!.cloneNode(true) as HTMLElement
  card.dataset.tone = tone
  const set = (name: string, value: string | null | undefined): void => {
    const target = field(card, name)
    target.textContent = value ?? ''
    target.hidden = !value
  }

  set('verdict-title', verdict.title)
  set('verdict-text', verdict.text)
  setIcon(required(card, '.signer__verdict-icon'), tone)
  required(card, '.stamp').toggleAttribute('hidden', tone !== 'success')

  if (!signer) {
    set('name', 'Сведения о подписанте недоступны')
    set('title', 'КриптоПро не вернул сертификат из подписи.')
    for (const name of ['organization', 'ids', 'qualified']) set(name, null)
    required(card, '.signer__facts').hidden = true
    required(card, '.signer__heading--spaced').hidden = true
    required(card, '.signer__time').hidden = true
    return card
  }

  const subject = signer.subject
  const fullName =
    subject.commonName ??
    ([subject.surname, subject.givenName].filter(Boolean).join(' ') || signer.subjectName)
  set('name', fullName || 'Владелец не указан')
  set('title', subject.title ?? 'Должность не указана')
  set('organization', subject.organization !== fullName ? subject.organization : null)
  set(
    'ids',
    [
      subject.inn && `ИНН ${subject.inn}`,
      subject.innLe && `ИНН ЮЛ ${subject.innLe}`,
      subject.ogrn && `ОГРН ${subject.ogrn}`,
      subject.ogrnip && `ОГРНИП ${subject.ogrnip}`,
    ]
      .filter(Boolean)
      .join(' · ') || null,
  )

  const qualified = field(card, 'qualified')
  qualified.dataset.state = String(signer.qualifiedMarkers)
  set(
    'qualified',
    signer.qualifiedMarkers === true
      ? 'Есть признаки квалифицированного сертификата · аккредитация УЦ не сверялась'
      : signer.qualifiedMarkers === false
        ? 'Признаков квалифицированного сертификата нет'
        : 'Квалификация сертификата не определена',
  )

  set('issuer', signer.issuer.organization ?? signer.issuer.commonName ?? signer.issuerName ?? 'Не указан')
  set('validity', describeValidity(signer, now))
  set('algorithm', describeKeyAlgorithm(signer.keyAlgorithm) ?? 'Не определён')
  const status = field(card, 'certificate-status')
  status.dataset.state = signer.certificateStatus
  set(
    'certificate-status',
    signer.certificateStatus === 'valid'
      ? 'Действителен по данным КриптоПро'
      : signer.certificateStatus === 'invalid'
        ? 'Не действителен по данным КриптоПро: цепочка или отзыв'
        : 'Не удалось проверить цепочку и отзыв',
  )
  set('thumbprint', signer.thumbprint ? groupThumbprint(signer.thumbprint) : null)
  required(card, '.signer__mono').closest('div')!.hidden = !signer.thumbprint

  if (signer.signingTime) {
    set('signing-time', `Подпись создана ${formatMoscow(signer.signingTime)}.`)
  } else {
    required(card, '.signer__time').hidden = true
  }
  return card
}

export type Verdict = { banner: string; title: string; text: string }

export function describeVerdict({ result, mode }: ProtocolInput): Verdict {
  const code = result.status !== 'verified' && result.code ? ` Код ${result.code}.` : ''
  if (result.status === 'verified') {
    return {
      banner: 'Подпись подтверждена',
      title: 'Подпись подтверждена.',
      text:
        mode === 'detached'
          ? 'Подпись создана для проверяемого документа, и он после этого не изменён.'
          : 'Документ внутри подписи не изменён после подписания.',
    }
  }
  if (result.status === 'invalid') {
    return {
      banner: 'Подпись не подтверждена',
      title: 'Подпись не соответствует документу.',
      text: `Документ изменён после подписания или подпись создана для другого файла.${code}`,
    }
  }
  return {
    banner: 'Проверка не завершена',
    title: 'Проверка не завершена.',
    text: `Причина может относиться к формату подписи, доверию к сертификату или окружению.${code}`,
  }
}

export function verdictTone(result: VerifyResult): Tone {
  if (result.status === 'verified') return 'success'
  return result.status === 'invalid' ? 'error' : 'warning'
}

function describeValidity(signer: SignerSummary, now: Date): string {
  if (!signer.validFrom || !signer.validTo) return 'Не указан'
  const period = `с ${dateFormat.format(signer.validFrom)} по ${dateFormat.format(signer.validTo)}`
  if (now > signer.validTo) return `${period} · срок истёк`
  if (now < signer.validFrom) return `${period} · ещё не начал действовать`
  return period
}

function groupThumbprint(value: string): string {
  return value.replace(/(.{4})(?=.)/g, '$1 ')
}

function fillChip(chip: HTMLElement, name: string, meta: string): void {
  field(chip, 'name').textContent = name
  field(chip, 'name').title = name
  field(chip, 'meta').textContent = meta
  const ext = chip.querySelector<HTMLElement>('[data-field="ext"]')
  if (ext) {
    const match = /\.([\p{L}\d]{1,4})$/u.exec(name)
    ext.textContent = match ? match[1]!.toUpperCase() : 'FILE'
  }
}

function setIcon(container: HTMLElement, tone: Tone): void {
  const use = container.querySelector('use')
  use?.setAttribute('href', tone === 'success' ? '#i-check' : tone === 'error' ? '#i-cross' : '#i-alert')
}

function field(root: ParentNode, name: string): HTMLElement {
  return required(root, `[data-field="${name}"]`)
}

function required<T extends Element = HTMLElement>(root: ParentNode, selector: string): T {
  const item = root.querySelector<T>(selector)
  if (!item) throw new Error(`Отсутствует элемент протокола ${selector}.`)
  return item
}
