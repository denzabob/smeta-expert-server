import '@fontsource-variable/manrope/wght.css'
import './style.css'
import '../src/modules/crypto/protocol/report.css'
import { enhanceDropzones } from './dropzone'
import { renderProtocol, type ProtocolInput } from './protocol'
import { buildReport, buildReportFile } from '../src/modules/crypto/protocol/report'
import {
  CryptoError,
  CryptoProProvider,
  isSigningCertificate,
  type CertificateSummary,
  type SignatureMode,
  type VerifyInput,
  type VerifyResult,
} from '../src/modules/crypto/provider/CryptoProProvider'
import { createCryptoProSdkLoader } from '../src/modules/crypto/provider/loadSdk'

const provider = new CryptoProProvider(createCryptoProSdkLoader('/sdk/cadesplugin_api.js'))

const detectButton = element<HTMLButtonElement>('detect')
const environmentReport = element('environment')
const signFields = element<HTMLFieldSetElement>('sign-fields')
const sourceFile = element<HTMLInputElement>('document')
const loadCertificatesButton = element<HTMLButtonElement>('certificates')
const certificateList = element<HTMLSelectElement>('certificate')
const certificatesStatus = element('certificates-status')
const signButton = element<HTMLButtonElement>('sign')
const signReport = element('sign-result')
const downloadSignatureButton = element<HTMLButtonElement>('download-signature')
const verifyFields = element<HTMLFieldSetElement>('verify-fields')
const signatureFile = element<HTMLInputElement>('signature')
const verifyDocumentRow = element('verify-document-row')
const verifyDocument = element<HTMLInputElement>('verify-document')
const verifyButton = element<HTMLButtonElement>('verify')
const verifyReport = element('verify-result')
const downloadContentButton = element<HTMLButtonElement>('download-content')
const verifyForm = element('verify-form')
const verifyProtocol = element('verify-protocol')
const verifyAgainButton = element<HTMLButtonElement>('verify-again')
const downloadProtocolButton = element<HTMLButtonElement>('download-protocol')
const printProtocolButton = element<HTMLButtonElement>('print-protocol')
const printReport = element('protocol-print')

type Download = { file: Blob; name: string; requested: boolean }
let busy = false
let certificates: CertificateSummary[] = []
let signatureDownload: Download | undefined
let contentDownload: Download | undefined
let protocolName = 'Протокол проверки.html'
let lastProtocol: ProtocolInput | undefined

detectButton.addEventListener(
  'click',
  () =>
    void run(environmentReport, 'Подключение к КриптоПро…', async () => {
      const report = await provider.detect()
      setTone(environmentReport, 'success')
      environmentReport.textContent = [
        `SDK ${report.sdk}`,
        `Browser plug-in ${report.plugin}`,
        report.csp ? `CSP ${report.csp}` : 'Версию CSP определить не удалось',
      ].join(' · ')
    }),
)

loadCertificatesButton.addEventListener(
  'click',
  () =>
    void run(certificatesStatus, 'Чтение хранилища…', async () => {
      certificates = []
      certificateList.replaceChildren(new Option('Выберите сертификат', ''))
      const allCertificates = await provider.listCertificates()
      certificates = allCertificates.filter((certificate) => isSigningCertificate(certificate))
      certificates.forEach((certificate, index) => {
        const expires = certificate.validTo.toLocaleDateString('ru-RU')
        const fingerprint = certificate.reference.thumbprint.slice(-12)
        certificateList.add(
          new Option(
            `${fingerprint} · ${certificate.subject} · ${certificate.issuer} · до ${expires}`,
            String(index),
          ),
        )
      })
      setTone(certificatesStatus, certificates.length ? 'success' : 'warning')
      certificatesStatus.textContent = certificates.length
        ? `Доступно для выбора: ${certificates.length} из ${allCertificates.length}.`
        : 'В хранилище пользователя нет подходящих сертификатов с закрытым ключом.'
    }),
)

signButton.addEventListener('click', () => {
  const document = sourceFile.files?.[0]
  const certificate = selectedCertificate()
  if (!document || !certificate || !mayReplace(signatureDownload)) return

  const mode = readMode('sign-mode')
  void run(signReport, 'Ожидание результата КриптоПро…', async () => {
    const result = await provider.sign({ mode, document, certificate: certificate.reference })
    signatureDownload = {
      file: result.signature,
      name: `${safeFileName(document.name)}.sig`,
      requested: false,
    }
    signReport.textContent = `Подпись создана для «${document.name}». ${describeVerification(result.verification)}`
  })
})

verifyButton.addEventListener('click', () => {
  const signature = signatureFile.files?.[0]
  const document = verifyDocument.files?.[0]
  const mode = readMode('verify-mode')
  if (!signature) return

  const input: VerifyInput | undefined =
    mode === 'attached' ? { mode, signature } : document && { mode, signature, document }
  if (!input || !mayReplace(contentDownload)) return

  void run(verifyReport, 'КриптоПро проверяет подпись…', async () => {
    const result = await provider.verify(input)
    contentDownload =
      result.status === 'verified' && result.content
        ? { file: result.content, name: 'извлечённый-документ.bin', requested: false }
        : undefined
    lastProtocol = {
      result,
      mode,
      signature,
      document: mode === 'detached' ? document : undefined,
      checkedAt: new Date(),
    }
    renderProtocol(verifyProtocol, lastProtocol)
    printReport.replaceChildren(buildReport(lastProtocol))
    protocolName = `Протокол проверки — ${safeFileName(signature.name)}.html`
    verifyReport.textContent = ''
    showProtocol(true)
  })
})

verifyAgainButton.addEventListener('click', () => {
  if (busy || !mayReplace(contentDownload)) return
  contentDownload = undefined
  lastProtocol = undefined
  printReport.replaceChildren()
  for (const input of [signatureFile, verifyDocument]) {
    input.value = ''
    input.dispatchEvent(new Event('change', { bubbles: true }))
  }
  showProtocol(false)
  signatureFile.focus()
})

downloadProtocolButton.addEventListener('click', () => {
  if (!lastProtocol) return
  download({ file: buildReportFile(lastProtocol), name: protocolName, requested: false })
})
printProtocolButton.addEventListener('click', () => window.print())

function showProtocol(visible: boolean): void {
  verifyForm.hidden = visible
  verifyProtocol.hidden = !visible
  window.scrollTo({ top: 0 })
  if (visible) element('protocol-heading').focus({ preventScroll: true })
  updateControls()
}

downloadSignatureButton.addEventListener('click', () => download(signatureDownload))
downloadContentButton.addEventListener('click', () => download(contentDownload))
for (const input of [
  sourceFile,
  certificateList,
  signatureFile,
  verifyDocument,
  ...document.querySelectorAll<HTMLInputElement>('input[name="verify-mode"]'),
]) {
  input.addEventListener('change', updateControls)
}

function beforeUnload(event: BeforeUnloadEvent): void {
  event.preventDefault()
  event.returnValue = true
}

function updateControls(): void {
  const detached = readMode('verify-mode') === 'detached'
  detectButton.disabled = busy
  signFields.disabled = busy
  verifyFields.disabled = busy
  verifyAgainButton.disabled = busy
  signButton.disabled = !sourceFile.files?.length || !selectedCertificate()
  verifyDocumentRow.hidden = !detached
  verifyButton.disabled =
    !signatureFile.files?.length || (detached && !verifyDocument.files?.length)
  downloadSignatureButton.hidden = !signatureDownload
  downloadContentButton.hidden = !contentDownload
  const unsaved = [signatureDownload, contentDownload].some((item) => item && !item.requested)
  if (busy || unsaved) window.addEventListener('beforeunload', beforeUnload)
  else window.removeEventListener('beforeunload', beforeUnload)
}

async function run(
  status: HTMLElement,
  pending: string,
  operation: () => Promise<void>,
): Promise<void> {
  if (busy) return
  busy = true
  setTone(status, 'pending')
  status.textContent = pending
  updateControls()
  try {
    await operation()
    if (status.dataset.tone === 'pending') setTone(status, 'success')
  } catch (error) {
    setTone(status, 'error')
    status.textContent = describeError(error)
  } finally {
    busy = false
    updateControls()
  }
}

function selectedCertificate(): CertificateSummary | undefined {
  return certificateList.value ? certificates[Number(certificateList.value)] : undefined
}

function readMode(name: 'sign-mode' | 'verify-mode'): SignatureMode {
  const checked = document.querySelector<HTMLInputElement>(`input[name="${name}"]:checked`)
  return checked?.value === 'attached' ? 'attached' : 'detached'
}

type Tone = 'idle' | 'pending' | 'success' | 'warning' | 'error'

function setTone(status: HTMLElement, tone: Tone): void {
  status.dataset.tone = tone
}


function describeVerification(result: VerifyResult): string {
  if (result.status === 'verified') {
    return 'КриптоПро подтвердил техническую проверку CAdES-BES. Юридический статус и полномочия не оценивались.'
  }
  const detail = result.code ? ` (код ${result.code})` : ''
  if (result.status === 'invalid') return `КриптоПро сообщил о несоответствии подписи${detail}.`
  return `Техническая проверка не завершена${detail}. Причина может относиться к формату, доверию или окружению.`
}

function describeError(error: unknown): string {
  if (!(error instanceof CryptoError)) return 'Не удалось прочитать файл или завершить операцию.'
  const messages = {
    SDK_UNAVAILABLE:
      'КриптоПро недоступен. Проверьте расширение и Browser plug-in в Chrome или Edge и обновите страницу.',
    NATIVE_ERROR: 'КриптоПро не завершил операцию.',
    CERTIFICATE_UNAVAILABLE: 'Выбранный сертификат сейчас недоступен. Прочитайте список повторно.',
    CERTIFICATE_UNSUITABLE:
      'У выбранного сертификата изменился срок, наличие ключа или назначение.',
    SIZE_LIMIT: 'Файл превышает лимит локального прототипа.',
    INVALID_SDK_OUTPUT: 'КриптоПро вернул неожиданное содержимое подписи.',
    INTEGRITY_ERROR:
      'Обратная проверка не подтвердила соответствие подписи исходному файлу. Скачивание недоступно.',
  }
  return error.code ? `${messages[error.kind]} Код ${error.code}.` : messages[error.kind]
}

function mayReplace(item: Download | undefined): boolean {
  return (
    !item ||
    item.requested ||
    window.confirm('Заменить предыдущий результат? Скачивание ещё не началось.')
  )
}

function download(item: Download | undefined): void {
  if (!item) return
  const url = URL.createObjectURL(item.file)
  const link = document.createElement('a')
  link.href = url
  link.download = item.name
  link.click()
  window.setTimeout(() => URL.revokeObjectURL(url), 10_000)
  item.requested = true
  updateControls()
}

function safeFileName(name: string): string {
  const cleaned = name
    .replace(/[/\\:*?"<>|\p{Cc}]/gu, '_')
    .slice(0, 180)
    .replace(/^[. ]+|[. ]+$/g, '')
  if (!cleaned) return 'документ'
  return /^(con|prn|aux|nul|com[1-9¹²³]|lpt[1-9¹²³])(?:\.|$)/i.test(cleaned)
    ? `_${cleaned}`
    : cleaned
}

function element<T extends HTMLElement = HTMLElement>(id: string): T {
  const item = document.querySelector<T>(`#${id}`)
  if (!item) throw new Error(`Отсутствует элемент интерфейса ${id}.`)
  return item
}

function setupViews(): void {
  const views = Array.from(document.querySelectorAll<HTMLElement>('[data-view]'))
  const links = Array.from(document.querySelectorAll<HTMLAnchorElement>('[data-view-link]'))
  const show = (): void => {
    const requested = location.hash.slice(1)
    const current = views.some((view) => view.dataset.view === requested) ? requested : 'sign'
    for (const view of views) view.hidden = view.dataset.view !== current
    for (const link of links) {
      if (link.dataset.viewLink === current) link.setAttribute('aria-current', 'page')
      else link.removeAttribute('aria-current')
    }
  }
  window.addEventListener('hashchange', () => {
    show()
    window.scrollTo({ top: 0 })
  })
  show()
}

setTone(environmentReport, 'idle')
enhanceDropzones()
setupViews()
updateControls()
