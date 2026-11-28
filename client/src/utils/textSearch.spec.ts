import { describe, expect, it } from 'vitest'
import { autocompleteWordFilter, matchesAllWords, normalizeSearchText } from './textSearch'

const plate = 'Дуб Вотан 201 Л 2750*1830 16 мм СФ'
const edge = 'Кромка Белый премиум W1000/ST9 EGGER 19х0.8 мм'

describe('matchesAllWords', () => {
  it('находит по любому слову и по нескольким словам в любом порядке', () => {
    expect(matchesAllWords(edge, 'бел')).toBe(true)
    expect(matchesAllWords(plate, 'дуб 16')).toBe(true)
    expect(matchesAllWords(plate, '16 вотан')).toBe(true)
  })

  it('не находит, если хотя бы одного слова нет', () => {
    expect(matchesAllWords(plate, 'дуб 25')).toBe(false)
    expect(matchesAllWords('Кромка Акация лэйклэнд светлая', 'бел')).toBe(false)
  })

  it('размеры: х / x / * и запятая равнозначны', () => {
    expect(matchesAllWords(plate, '2750x1830')).toBe(true)
    expect(matchesAllWords(edge, '19x0,8')).toBe(true)
    expect(matchesAllWords(edge, '19*0.8')).toBe(true)
  })

  it('регистр и ё не важны; пустой запрос пропускает всё', () => {
    expect(matchesAllWords('Ёлка ЛДСП', 'елка лдсп')).toBe(true)
    expect(matchesAllWords(plate, '   ')).toBe(true)
    expect(matchesAllWords(null, 'дуб')).toBe(false)
  })
})

describe('normalizeSearchText / autocompleteWordFilter', () => {
  it('нормализует и работает как фильтр v-autocomplete', () => {
    expect(normalizeSearchText('  Кромка  19Х0,4 ')).toBe('кромка 19x0.4')
    expect(autocompleteWordFilter(edge, 'премиум egger')).toBe(true)
    expect(autocompleteWordFilter(edge, 'акация')).toBe(false)
  })
})
