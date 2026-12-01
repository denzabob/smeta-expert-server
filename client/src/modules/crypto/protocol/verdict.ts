import type { SignatureMode, VerifyResult } from '../provider/CryptoProProvider'

export type ProtocolInput = {
  result: VerifyResult
  mode: SignatureMode
  signature: File
  /** Исходный файл для откреплённой подписи. */
  document?: File
  checkedAt: Date
}

export type Tone = 'success' | 'error' | 'warning'
export type Verdict = { banner: string; title: string; text: string }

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

export function verdictTone(result: VerifyResult): Tone {
  if (result.status === 'verified') return 'success'
  return result.status === 'invalid' ? 'error' : 'warning'
}

export function describeVerdict({ result, mode }: Pick<ProtocolInput, 'result' | 'mode'>): Verdict {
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
    text:
      result.code === '0x800B010E'
        ? `КриптоПро не смог проверить статус отзыва сертификата.${code}`
        : `Причина может относиться к формату подписи, доверию к сертификату или окружению.${code}`,
  }
}
