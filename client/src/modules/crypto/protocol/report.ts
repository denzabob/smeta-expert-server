import reportCss from './report.css?inline'
import {
  describeKeyAlgorithm,
  type DistinguishedName,
  type SignerSummary,
} from '../provider/CryptoProProvider'
import { describeVerdict, formatMoscow, verdictTone, type ProtocolInput } from './verdict'

const signatureCount = new Intl.PluralRules('ru-RU')

/**
 * Документ протокола для печати и скачивания. Строится только через DOM API:
 * значения из сертификата и имена файлов попадают в разметку как текст.
 */
export function buildReport(input: ProtocolInput): HTMLElement {
  const { result } = input
  const tone = verdictTone(result)
  const verdict = describeVerdict(input)
  const signers = result.signers ?? []

  const report = el('article', 'crypto-report')
  report.dataset.tone = tone

  const brand = el('div', 'crypto-report__brand')
  brand.append(
    brandMark(),
    el('span', 'crypto-report__brand-name', 'Призма'),
    el('span', 'crypto-report__brand-accent', 'Крипто'),
  )
  report.append(
    brand,
    el('h1', 'crypto-report__title', 'Протокол проверки электронной подписи'),
    el(
      'p',
      'crypto-report__meta',
      `Протокол сформирован в Призма Крипто, ${formatMoscow(input.checkedAt)}`,
    ),
    el('p', 'crypto-report__verdict', verdict.banner),
  )

  report.append(el('h2', 'crypto-report__section', 'Проверяемые файлы'))
  const files = el('div', 'crypto-report__box crypto-report__grid')
  files.append(
    input.mode === 'detached' && input.document
      ? fileBlock('Исходный документ', input.document.name, input.document.size)
      : attachedBlock(result.status === 'verified' ? result.content?.size : undefined),
    fileBlock('Файл подписи', input.signature.name, input.signature.size),
  )
  report.append(files)

  report.append(
    el(
      'h2',
      'crypto-report__section',
      signers.length
        ? `Под документом ${countSignatures(signers.length)}`
        : 'Сведения о подписях недоступны',
    ),
  )
  if (signers.length) {
    for (const signer of signers) report.append(signerBlock(signer, verdict, input.checkedAt))
  } else {
    const box = el('div', 'crypto-report__box')
    box.append(
      el('p', 'crypto-report__text', 'КриптоПро не вернул сертификат из подписи.'),
      verdictBlock(verdict, null),
    )
    report.append(box)
  }

  report.append(
    el(
      'p',
      'crypto-report__disclaimer',
      'Техническая проверка электронной подписи CAdES-BES выполнена на устройстве пользователя ' +
        'средствами КриптоПро. Файлы на сервер не передавались. Юридическая сила документа, ' +
        'полномочия подписанта и аккредитация удостоверяющего центра не оценивались.',
    ),
    el(
      'p',
      'crypto-report__footer',
      'Протокол сформирован в Призма Крипто. Проверка выполнена локально',
    ),
  )
  return report
}

function signerBlock(
  signer: SignerSummary,
  verdict: ReturnType<typeof describeVerdict>,
  now: Date,
): HTMLElement {
  const box = el('section', 'crypto-report__box crypto-report__grid crypto-report__signer')
  const main = el('div', 'crypto-report__column')
  const side = el('div', 'crypto-report__column')

  const subject = signer.subject
  const name =
    subject.commonName ??
    ([subject.surname, subject.givenName].filter(Boolean).join(' ') || signer.subjectName)
  main.append(
    group(
      signer.qualifiedMarkers === true
        ? 'Сертификат с признаками квалифицированного'
        : signer.qualifiedMarkers === false
          ? 'Сертификат без признаков квалифицированного'
          : 'Сертификат',
      [
        name || 'Владелец не указан',
        subject.title && `Должность: ${subject.title}`,
        subject.organization !== name && subject.organization,
        ...requisites(subject),
        subject.country,
      ],
      signer.qualifiedMarkers === true ? 'Аккредитация УЦ не сверялась' : undefined,
    ),
    group('Выдан', [
      signer.issuer.organization ?? signer.issuer.commonName ?? signer.issuerName ?? 'Не указан',
      ...requisites(signer.issuer),
      address(signer.issuer),
      signer.issuer.email,
    ]),
    group('Срок действия', [
      signer.validFrom && `Действителен с: ${formatMoscow(signer.validFrom)}`,
      signer.validTo && `Действителен по: ${formatMoscow(signer.validTo)}`,
      signer.validTo && now > signer.validTo && 'Срок действия истёк',
      !signer.validFrom && !signer.validTo && 'Не указан',
    ]),
    group('Статус сертификата', [
      signer.certificateStatus === 'valid'
        ? 'Действителен по данным КриптоПро'
        : signer.certificateStatus === 'invalid'
          ? 'Не действителен по данным КриптоПро: цепочка или отзыв'
          : 'Не удалось проверить цепочку и отзыв',
    ]),
    verdictBlock(verdict, signer.signingTime),
  )

  const algorithm = describeKeyAlgorithm(signer.keyAlgorithm)
  side.append(
    group('Алгоритм подписания', [
      algorithm
        ? algorithm === signer.keyAlgorithm
          ? algorithm
          : `${algorithm} (${signer.keyAlgorithm})`
        : 'Не определён',
    ]),
    group('Отпечаток сертификата', [signer.thumbprint], undefined, 'crypto-report__mono'),
  )
  box.append(main, side)
  return box
}

function verdictBlock(
  verdict: ReturnType<typeof describeVerdict>,
  signingTime: Date | null,
): HTMLElement {
  const block = el('div', 'crypto-report__group')
  block.append(el('h3', 'crypto-report__heading crypto-report__heading--tone', verdict.title))
  block.append(el('p', 'crypto-report__text', verdict.text))
  if (signingTime) {
    const time = el('p', 'crypto-report__text', `Подпись создана ${formatMoscow(signingTime)} `)
    time.append(el('span', 'crypto-report__muted', '(дата не проверена)'))
    block.append(time)
  }
  return block
}

function group(
  title: string,
  lines: Array<string | null | undefined | false>,
  note?: string,
  lineClass = '',
): HTMLElement {
  const block = el('div', 'crypto-report__group')
  block.append(el('h3', 'crypto-report__heading', title))
  for (const line of lines) {
    if (line) block.append(el('p', `report__text ${lineClass}`.trim(), line))
  }
  if (note) block.append(el('p', 'crypto-report__text crypto-report__muted', note))
  return block
}

function fileBlock(title: string, name: string, size: number): HTMLElement {
  const block = el('div', 'crypto-report__group')
  block.append(
    el('h3', 'crypto-report__label', title),
    el('p', 'crypto-report__file', name),
    el('p', 'crypto-report__text', `Размер ${size.toLocaleString('ru-RU')} байт`),
  )
  return block
}

function attachedBlock(size: number | undefined): HTMLElement {
  const block = el('div', 'crypto-report__group')
  block.append(
    el('h3', 'crypto-report__label', 'Исходный документ'),
    el('p', 'crypto-report__file', 'Внутри присоединённой подписи'),
  )
  if (size !== undefined) {
    block.append(el('p', 'crypto-report__text', `Размер ${size.toLocaleString('ru-RU')} байт`))
  }
  return block
}

function requisites(name: DistinguishedName): string[] {
  return [
    name.inn && `ИНН: ${name.inn}`,
    name.innLe && `ИНН ЮЛ: ${name.innLe}`,
    name.ogrn && `ОГРН: ${name.ogrn}`,
    name.ogrnip && `ОГРН ИП: ${name.ogrnip}`,
  ].filter((line): line is string => Boolean(line))
}

function address(name: DistinguishedName): string | null {
  const parts = [name.country, name.region, name.locality, name.street].filter(Boolean)
  return parts.length ? parts.join(', ') : null
}

function countSignatures(count: number): string {
  const rule = signatureCount.select(count)
  if (rule === 'one') return `поставлена ${count} подпись`
  if (rule === 'few') return `поставлены ${count} подписи`
  return `поставлено ${count} подписей`
}

function brandMark(): SVGSVGElement {
  const ns = 'http://www.w3.org/2000/svg'
  const svg = document.createElementNS(ns, 'svg')
  svg.setAttribute('viewBox', '0 0 24 24')
  svg.setAttribute('class', 'crypto-report__mark')
  svg.setAttribute('aria-hidden', 'true')
  const rect = document.createElementNS(ns, 'rect')
  for (const [key, value] of Object.entries({ width: '24', height: '24', rx: '6' })) {
    rect.setAttribute(key, value)
  }
  const path = document.createElementNS(ns, 'path')
  path.setAttribute('d', 'M12 5.5 6 17h12z M12 5.5V17')
  svg.append(rect, path)
  return svg
}

function el(tag: string, className: string, text?: string): HTMLElement {
  const node = document.createElement(tag)
  node.className = className
  if (text !== undefined) node.textContent = text
  return node
}

/** Самостоятельный HTML-файл протокола: стили встроены, скриптов нет. */
export function buildReportFile(input: ProtocolInput): Blob {
  const html = `<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'">
<title>Протокол проверки электронной подписи</title>
<style>@page { size: A4; margin: 14mm 14mm 16mm; }
${reportCss}</style>
</head>
<body class="crypto-report-page">
${buildReport(input).outerHTML}
</body>
</html>
`
  return new Blob([html], { type: 'text/html;charset=utf-8' })
}
