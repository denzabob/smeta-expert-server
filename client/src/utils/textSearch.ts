/**
 * Поиск по названиям справочников (материалы, кромка): все слова запроса должны встретиться
 * в названии, в любом порядке. «дуб 16» находит «Дуб Вотан 201 Л 2750*1830 16 мм».
 *
 * Нормализация под то, как пишут размеры и как их вводят:
 * регистр, ё → е; кириллическая «х», латинская «x» и «*» — один знак размера (2750*1830, 19х0.4);
 * запятая и точка в дробях равнозначны (0,4 = 0.4).
 */
export function normalizeSearchText(value: string): string {
  return value
    .toLowerCase()
    .replace(/ё/g, 'е')
    .replace(/[х*×]/g, 'x')
    .replace(/(\d),(\d)/g, '$1.$2')
    .replace(/\s+/g, ' ')
    .trim()
}

export function matchesAllWords(text: string | null | undefined, query: string | null | undefined): boolean {
  const normalizedQuery = normalizeSearchText(query ?? '')
  if (!normalizedQuery) return true
  const haystack = normalizeSearchText(text ?? '')
  return normalizedQuery.split(' ').every((word) => haystack.includes(word))
}

/** Фильтр для `v-autocomplete :custom-filter` — ищет по подписи пункта (item-title) */
export function autocompleteWordFilter(value: string, query: string): boolean {
  return matchesAllWords(value, query)
}
