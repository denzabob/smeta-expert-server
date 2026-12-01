import { formatSize } from './dropzone'
import type { SignerSummary } from '../src/modules/crypto/provider/CryptoProProvider'
import { presentSigner } from '../src/modules/crypto/protocol/signer'
import {
  describeVerdict,
  formatMoscow,
  verdictTone,
  type ProtocolInput,
  type Tone,
  type Verdict,
} from '../src/modules/crypto/protocol/verdict'

export type { ProtocolInput } from '../src/modules/crypto/protocol/verdict'

/**
 * Заполняет экранный протокол прототипа. Сведения из сертификата недоверенные, поэтому
 * пишутся только через textContent, без HTML-разметки.
 */
export function renderProtocol(root: HTMLElement, input: ProtocolInput): void {
  const { result } = input
  const tone = verdictTone(result)
  const verdict = describeVerdict(input)

  const sheet = required(root, '#protocol-sheet')
  sheet.dataset.tone = tone
  required(root, '#protocol-date').textContent = `Сформирован ${formatMoscow(input.checkedAt)}`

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
  fillChip(
    required(root, '#protocol-signature'),
    input.signature.name,
    formatSize(input.signature.size),
  )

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

  const view = presentSigner(signer, now)
  set('name', view.name)
  set('title', view.title)
  set('organization', view.organization)
  set('ids', view.ids)
  field(card, 'qualified').dataset.state = view.qualifiedState
  set('qualified', view.qualified)
  set('issuer', view.issuer)
  set('validity', view.validity)
  set('algorithm', view.algorithm)
  field(card, 'certificate-status').dataset.state = view.statusState
  set('certificate-status', view.status)
  set('thumbprint', view.thumbprint)
  required(card, '.signer__mono').closest('div')!.hidden = !view.thumbprint
  if (view.signingTime) set('signing-time', view.signingTime)
  else required(card, '.signer__time').hidden = true
  return card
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
  use?.setAttribute(
    'href',
    tone === 'success' ? '#i-check' : tone === 'error' ? '#i-cross' : '#i-alert',
  )
}

function field(root: ParentNode, name: string): HTMLElement {
  return required(root, `[data-field="${name}"]`)
}

function required<T extends Element = HTMLElement>(root: ParentNode, selector: string): T {
  const item = root.querySelector<T>(selector)
  if (!item) throw new Error(`Отсутствует элемент протокола ${selector}.`)
  return item
}
