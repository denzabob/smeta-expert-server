import { describe, expect, it } from 'vitest'
import { formatForEditing, formatMoney, formatNumber, formatQty, parseDecimal, roundHalfAwayFromZero, toNumber } from './numberFormat'

// Intl в русской локали разделяет тысячи неразрывным пробелом — сравниваем без него
const plain = (s: string) => s.replace(/[  ]/g, ' ')

describe('parseDecimal', () => {
  it('принимает запятую, точку, пробелы между разрядами, валюту и минус', () => {
    expect(parseDecimal('1 234,5')).toBe(1234.5)
    expect(parseDecimal('1234.5')).toBe(1234.5)
    expect(parseDecimal('1 234,50 ₽')).toBe(1234.5)
    expect(parseDecimal('-0,25')).toBe(-0.25)
    expect(parseDecimal('−3')).toBe(-3)
    expect(parseDecimal(',5')).toBe(0.5)
    expect(parseDecimal('12,')).toBe(12)
  })

  it('возвращает null для пустого и нечислового ввода', () => {
    for (const input of ['', '  ', '-', ',', 'abc', '1,2,3', '1.2.3', '12a', '1e5']) {
      expect(parseDecimal(input), input).toBeNull()
    }
  })
})

describe('toNumber', () => {
  it('берёт числа и строки-decimal из API, отбрасывает пустое и NaN', () => {
    expect(toNumber(5)).toBe(5)
    expect(toNumber('12.50')).toBe(12.5)
    expect(toNumber(null)).toBeNull()
    expect(toNumber(undefined)).toBeNull()
    expect(toNumber(Number.NaN)).toBeNull()
  })
})

describe('formatMoney', () => {
  it('всегда два знака и разделитель тысяч', () => {
    expect(plain(formatMoney(1234.5))).toBe('1 234,50')
    expect(plain(formatMoney('98765.432'))).toBe('98 765,43')
    expect(formatMoney(0)).toBe('0,00')
  })

  it('знак рубля по запросу и «—», если значения нет', () => {
    expect(plain(formatMoney(10, { currency: true }))).toBe('10,00 ₽')
    expect(formatMoney(null)).toBe('—')
    expect(formatMoney('')).toBe('—')
    expect(formatMoney('не число')).toBe('—')
    expect(formatMoney(undefined, { empty: '' })).toBe('')
  })

  it('не показывает «-0,00» для отрицательного нуля после округления', () => {
    expect(formatMoney(-0.001)).toBe('0,00')
  })
})

describe('formatQty', () => {
  it('без лишних нулей, до трёх знаков, с единицей', () => {
    expect(formatQty(12)).toBe('12')
    expect(formatQty(0.5)).toBe('0,5')
    expect(plain(formatQty(1234.1256, { unit: 'м²' }))).toBe('1 234,126 м²')
    expect(formatQty(2.5, { maxFraction: 0 })).toBe('3')
  })
})

describe('formatNumber', () => {
  it('по умолчанию до двух знаков', () => {
    expect(formatNumber(3.14159)).toBe('3,14')
    expect(formatNumber(7)).toBe('7')
  })
})

describe('formatForEditing', () => {
  it('без разделителя тысяч, с запятой', () => {
    expect(formatForEditing(1234.5)).toBe('1234,5')
    expect(formatForEditing(null)).toBe('')
    expect(formatForEditing(Number.NaN)).toBe('')
  })
})

describe('roundHalfAwayFromZero', () => {
  it('округляет половину от нуля без двоичной погрешности', () => {
    expect(roundHalfAwayFromZero(1.005, 2)).toBe(1.01)
    expect(roundHalfAwayFromZero(2.675, 2)).toBe(2.68)
    expect(roundHalfAwayFromZero(-2.5, 0)).toBe(-3)
    expect(roundHalfAwayFromZero(-0.001, 2)).toBe(0)
    expect(roundHalfAwayFromZero(1234.5678, 1)).toBe(1234.6)
  })
})
