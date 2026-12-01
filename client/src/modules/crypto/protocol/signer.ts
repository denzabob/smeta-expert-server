import { describeKeyAlgorithm, type SignerSummary } from '../provider/CryptoProProvider'
import { formatMoscow } from './verdict'

/** Подготовленные к показу строки карточки подписанта. Пустое значение — строку не показывать. */
export type SignerView = {
  name: string
  title: string
  organization: string | null
  ids: string | null
  qualified: string
  qualifiedState: 'true' | 'false' | 'null'
  issuer: string
  validity: string
  algorithm: string
  status: string
  statusState: SignerSummary['certificateStatus']
  thumbprint: string | null
  signingTime: string | null
}

const shortDate = new Intl.DateTimeFormat('ru-RU', {
  dateStyle: 'short',
  timeZone: 'Europe/Moscow',
})

export function presentSigner(signer: SignerSummary, now: Date): SignerView {
  const subject = signer.subject
  const name =
    subject.commonName ??
    ([subject.surname, subject.givenName].filter(Boolean).join(' ') || signer.subjectName) ??
    ''
  return {
    name: name || 'Владелец не указан',
    title: subject.title ?? 'Должность не указана',
    organization:
      subject.organization && subject.organization !== name ? subject.organization : null,
    ids:
      [
        subject.inn && `ИНН ${subject.inn}`,
        subject.innLe && `ИНН ЮЛ ${subject.innLe}`,
        subject.ogrn && `ОГРН ${subject.ogrn}`,
        subject.ogrnip && `ОГРНИП ${subject.ogrnip}`,
      ]
        .filter(Boolean)
        .join(' · ') || null,
    qualified:
      signer.qualifiedMarkers === true
        ? 'Есть признаки квалифицированного сертификата · аккредитация УЦ не сверялась'
        : signer.qualifiedMarkers === false
          ? 'Признаков квалифицированного сертификата нет'
          : 'Квалификация сертификата не определена',
    qualifiedState: String(signer.qualifiedMarkers) as SignerView['qualifiedState'],
    issuer:
      signer.issuer.organization ?? signer.issuer.commonName ?? signer.issuerName ?? 'Не указан',
    validity: describeValidity(signer, now),
    algorithm: describeKeyAlgorithm(signer.keyAlgorithm) ?? 'Не определён',
    status:
      signer.certificateStatus === 'valid'
        ? 'Действителен по данным КриптоПро'
        : signer.certificateStatus === 'invalid'
          ? 'Не действителен по данным КриптоПро: цепочка или отзыв'
          : 'Не удалось проверить цепочку и отзыв',
    statusState: signer.certificateStatus,
    thumbprint: signer.thumbprint ? signer.thumbprint.replace(/(.{4})(?=.)/g, '$1 ') : null,
    signingTime: signer.signingTime ? `Подпись создана ${formatMoscow(signer.signingTime)}.` : null,
  }
}

function describeValidity(signer: SignerSummary, now: Date): string {
  if (!signer.validFrom || !signer.validTo) return 'Не указан'
  const period = `с ${shortDate.format(signer.validFrom)} по ${shortDate.format(signer.validTo)}`
  if (now > signer.validTo) return `${period} · срок истёк`
  if (now < signer.validFrom) return `${period} · ещё не начал действовать`
  return period
}

/** Метка формата для иконки файла: «PDF», «DOCX» или «FILE». */
export function fileExtension(name: string): string {
  const match = /\.([\p{L}\d]{1,4})$/u.exec(name)
  return match ? match[1]!.toUpperCase() : 'FILE'
}

export function formatFileSize(bytes: number): string {
  if (bytes < 1024) return `${bytes} Б`
  const units = ['КиБ', 'МиБ', 'ГиБ']
  let value = bytes / 1024
  let unit = 0
  while (value >= 1024 && unit < units.length - 1) {
    value /= 1024
    unit += 1
  }
  return `${value.toLocaleString('ru-RU', { maximumFractionDigits: value < 10 ? 1 : 0 })} ${units[unit]}`
}
