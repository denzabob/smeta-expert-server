import './style.css'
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
const signMode = element<HTMLSelectElement>('sign-mode')
const signButton = element<HTMLButtonElement>('sign')
const signReport = element('sign-result')
const downloadSignatureButton = element<HTMLButtonElement>('download-signature')
const verifyFields = element<HTMLFieldSetElement>('verify-fields')
const verifyMode = element<HTMLSelectElement>('verify-mode')
const signatureFile = element<HTMLInputElement>('signature')
const verifyDocumentRow = element('verify-document-row')
const verifyDocument = element<HTMLInputElement>('verify-document')
const verifyButton = element<HTMLButtonElement>('verify')
const verifyReport = element('verify-result')
const downloadContentButton = element<HTMLButtonElement>('download-content')

type Download = { file: Blob; name: string; requested: boolean }
let busy = false
let certificates: CertificateSummary[] = []
let signatureDownload: Download | undefined
let contentDownload: Download | undefined

detectButton.addEventListener(
  'click',
  () =>
    void run(environmentReport, 'Подключение к КриптоПро…', async () => {
      const report = await provider.detect()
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
      certificatesStatus.textContent = certificates.length
        ? `Доступно для выбора: ${certificates.length} из ${allCertificates.length}.`
        : 'В хранилище пользователя нет подходящих сертификатов с закрытым ключом.'
    }),
)

signButton.addEventListener('click', () => {
  const document = sourceFile.files?.[0]
  const certificate = selectedCertificate()
  if (!document || !certificate || !mayReplace(signatureDownload)) return

  const mode = readMode(signMode)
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
  const mode = readMode(verifyMode)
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
    verifyReport.textContent = `«${signature.name}». ${describeVerification(result)}`
  })
})

downloadSignatureButton.addEventListener('click', () => download(signatureDownload))
downloadContentButton.addEventListener('click', () => download(contentDownload))
for (const input of [sourceFile, certificateList, verifyMode, signatureFile, verifyDocument]) {
  input.addEventListener('change', updateControls)
}

function beforeUnload(event: BeforeUnloadEvent): void {
  event.preventDefault()
  event.returnValue = true
}

function updateControls(): void {
  const detached = readMode(verifyMode) === 'detached'
  detectButton.disabled = busy
  signFields.disabled = busy
  verifyFields.disabled = busy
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
  status.textContent = pending
  updateControls()
  try {
    await operation()
  } catch (error) {
    status.textContent = describeError(error)
  } finally {
    busy = false
    updateControls()
  }
}

function selectedCertificate(): CertificateSummary | undefined {
  return certificateList.value ? certificates[Number(certificateList.value)] : undefined
}

function readMode(select: HTMLSelectElement): SignatureMode {
  return select.value === 'attached' ? 'attached' : 'detached'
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

updateControls()
