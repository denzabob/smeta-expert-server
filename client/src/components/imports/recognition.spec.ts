import { describe, expect, it } from 'vitest'

import type { ExtractionRow } from '@/api/priceExtractions'
import {
  apiErrorRowIds,
  apiErrorText,
  balanceText,
  bulkAcceptable,
  changeFor,
  draftOf,
  draftProblem,
  filesProblem,
  formatDateTime,
  isDraftChanged,
  needsVouching,
  pageUrlProblem,
  verificationLabel,
  withPasted,
} from './recognition'

function row(overrides: Partial<ExtractionRow> = {}): ExtractionRow {
  return {
    id: 1, part: 1, source_id: 1, name: 'Раскрой', price: 140, unit: 'м²', price_text: '140,00', note: null,
    source_line: 2, source_excerpt: 'Раскрой | м² | 140,00', verification: 'confirmed', decision: 'pending',
    final: { name: 'Раскрой', price: 140, unit: 'м²' }, needs_confirmation: false, confirmed_unverified: false,
    correction_note: null, price_import_item_id: null, ...overrides,
  }
}

const file = (name: string, size = 100) => ({ name, size })
const spaces = (text: string) => text.replace(/\s/g, ' ')

describe('price recognition rules', () => {
  it('accepts one table or up to five screenshots', () => {
    expect(filesProblem([file('Прайс.XLSX')])).toBeNull()
    expect(filesProblem([file('1.png'), file('2.jpg'), file('3.webp')])).toBeNull()
    expect(filesProblem([])).toContain('Выберите')
    expect(filesProblem(Array.from({ length: 6 }, (_, i) => file(`${i}.png`)))).toContain('не более 5')
    expect(filesProblem([file('a.csv'), file('b.csv')])).toContain('один файл таблицы')
    expect(filesProblem([file('a.csv'), file('b.png')])).toContain('один файл таблицы')
    expect(filesProblem([file('price.pdf')])).toContain('один файл таблицы')
    expect(filesProblem([file('big.png', 11 * 1024 * 1024)])).toContain('10 МБ')
  })

  it('adds pasted screenshots to the selected ones under distinct names', () => {
    const image = (name: string, type = 'image/png') => new File(['x'], name, { type })

    const first = withPasted([], [image('image.png')])
    const second = withPasted(first.files, [new Blob(['x'], { type: 'image/jpeg' }), image('Прайс цеха.png')])

    expect(second.problem).toBeNull()
    expect(second.files.map((item) => item.name))
      .toEqual(['Из буфера 1.png', 'Из буфера 2.jpg', 'Прайс цеха.png'])
    expect(filesProblem(second.files)).toBeNull()
  })

  it('keeps the selection when pasted images cannot be added', () => {
    const png = new Blob(['x'], { type: 'image/png' })
    const table = [new File(['a;1'], 'price.csv')]
    const five = withPasted([], [png, png, png, png, png]).files

    expect(withPasted(table, [png])).toEqual({ files: table, problem: expect.stringContaining('выбрана таблица') })
    expect(withPasted(five, [png])).toEqual({ files: five, problem: expect.stringContaining('не более 5') })
    expect(withPasted([], [new Blob(['x'], { type: 'image/gif' })]).problem).toContain('PNG, JPG или WebP')
  })

  it('accepts together only undecided rows that need no confirmation', () => {
    const rows = [
      row({ id: 1 }),
      row({ id: 2, verification: 'unverifiable' }),
      row({ id: 3, verification: 'not_found', needs_confirmation: true }),
      row({ id: 4, decision: 'rejected' }),
      row({ id: 5, decision: 'accepted' }),
    ]

    expect(bulkAcceptable(rows).map((item) => item.id)).toEqual([1, 2])
  })

  it('asks the user to vouch only for an unchanged unconfirmed price', () => {
    const suspicious = row({ verification: 'mismatch' })

    expect(needsVouching(suspicious, draftOf(suspicious))).toBe(true)
    expect(needsVouching(suspicious, { ...draftOf(suspicious), price: 150 })).toBe(false)
    expect(needsVouching(row({ verification: 'unverifiable' }), draftOf(row()))).toBe(false)
    expect(needsVouching({ ...suspicious, confirmed_unverified: true }, draftOf(suspicious))).toBe(false)
  })

  it('compares fields with the saved values and sends what the user sees', () => {
    const saved = row({ final: { name: 'Раскрой ЛДСП', price: 150, unit: null } })

    expect(draftOf(saved)).toEqual({ name: 'Раскрой ЛДСП', price: 150, unit: '' })
    expect(isDraftChanged(saved, draftOf(saved))).toBe(false)
    expect(isDraftChanged(saved, { ...draftOf(saved), unit: 'шт.' })).toBe(true)
    expect(changeFor(saved, draftOf(saved), 'accepted')).toEqual({ id: 1, decision: 'accepted', name: 'Раскрой ЛДСП', price: 150 })
    expect(changeFor(saved, { name: ' Раскрой ', price: 140, unit: ' м² ' }, 'accepted', true)).toEqual({
      id: 1, decision: 'accepted', name: 'Раскрой', price: 140, unit: 'м²', confirm_unverified: true,
    })
    expect(draftProblem({ name: ' ', price: 1, unit: '' })).toContain('название')
    expect(draftProblem({ name: 'a', price: null, unit: '' })).toContain('цену')
    expect(draftProblem({ name: 'a', price: 0, unit: '' })).toContain('цену')
  })

  it('words the token balance', () => {
    const balance = { unlimited: false, limit: 300000, used: 60000, reserved: 0, available: 240000, period_start: '', period_end: '' }

    expect(spaces(balanceText(balance))).toBe('AI-токены в этом месяце: осталось 240 000 из 300 000.')
    expect(spaces(balanceText({ ...balance, unlimited: true, limit: null, available: null })))
      .toBe('AI-токены без ограничения; в этом месяце использовано 60 000.')
  })

  it('words a web page source', () => {
    expect(pageUrlProblem('https://shop.example.ru/price?x=1')).toBeNull()
    expect(pageUrlProblem(' цех.рф/прайс ')).toBeNull()
    expect(pageUrlProblem('shop')).toContain('Введите ссылку')
    expect(pageUrlProblem('file:///etc/passwd')).toContain('Введите ссылку')
    expect(pageUrlProblem('раскрой ldsp.pdf цена')).toContain('Введите ссылку')
    expect(formatDateTime('2026-12-01 09:05:33')).toBe('01.12.2026 09:05')
    expect(verificationLabel('confirmed', 'url')).toBe('Совпадает с текстом страницы')
    expect(verificationLabel('not_found', 'url')).toBe('Цены нет на странице')
    expect(verificationLabel('confirmed')).toBe('Совпадает с файлом')
  })

  it('shows the server explanation', () => {
    const fail = (data: unknown) => ({ response: { status: 422, data } })

    expect(apiErrorText(fail({ message: 'Распознавание цен пока не настроено.' }), 'x')).toBe('Распознавание цен пока не настроено.')
    expect(apiErrorText(fail({ message: 'The given data was invalid.', errors: { files: ['Выберите файл.'] } }), 'x')).toBe('Выберите файл.')
    expect(apiErrorText(new Error('boom'), 'Не вышло.')).toBe('Не вышло.')
    expect(spaces(apiErrorText(fail({
      code: 'ai_tokens_exceeded', message: 'Недостаточно AI-токенов.', required: 63000, balance: { available: 8000 },
    }), 'x'))).toBe('Недостаточно AI-токенов. Нужно около 63 000, доступно 8 000.')
    expect(apiErrorRowIds(fail({ row_ids: [3, 4] }))).toEqual([3, 4])
    expect(apiErrorRowIds(new Error('boom'))).toEqual([])
  })
})
