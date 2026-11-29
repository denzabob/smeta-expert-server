import { describe, expect, it } from 'vitest'
import {
  buildPositionPayload,
  detailExceedsSheet,
  EDGE_SIDES,
  evaluateExpression,
  getEdgeLengthMeters,
  getEdgeSchemeForSides,
  getEdgeSchemeSummary,
  getEdgeSidesForScheme,
  getPositionAreaTotal,
  getPositionPricePerM2Display,
  getPositionTotalPrice,
  isEdgeSideActive,
} from './positionMath'

// Тесты фиксируют ТЕКУЩЕЕ поведение (characterization tests), включая неочевидные места.
// Если поведение меняется намеренно, обновляйте ожидания вместе с изменением.

describe('evaluateExpression — выражения в полях размеров', () => {
  it.each([
    ['600', 600],
    [' 600 ', 600],
    ['600-32', 568],
    ['2400/2', 1200],
    ['(600-32)*2', 1136],
    ['300 + 200', 500],
    ['12.5', 12.5],
    ['1000/3', 1000 / 3],
    ['100-200', -100],
  ])('%s → %s', (input, expected) => {
    expect(evaluateExpression(input)).toBe(expected)
  })

  it.each([
    ['', 'пусто'],
    ['   ', 'только пробелы'],
    ['0', 'ноль'],
    ['032', 'ведущий ноль'],
    ['0.5', 'дробь с ведущим нулём'],
    ['600мм', 'единицы измерения'],
    ['600,5', 'запятая'],
    ['1e3', 'экспонента'],
    ['600-', 'незаконченное выражение'],
    ['10/0', 'деление на ноль'],
    ['alert(1)', 'код'],
  ])('%j (%s) → null', (input) => {
    expect(evaluateExpression(input)).toBeNull()
  })

  it('не принимает не-строки', () => {
    expect(evaluateExpression(600 as unknown as string)).toBeNull()
    expect(evaluateExpression(null as unknown as string)).toBeNull()
  })
})

describe('площадь и сумма позиции', () => {
  it('площадь = ширина × длина (мм → м) × количество', () => {
    expect(getPositionAreaTotal({ width: 600, length: 2400, quantity: 2 })).toBeCloseTo(2.88)
  })

  it('пустые размеры и количество дают 0', () => {
    expect(getPositionAreaTotal({})).toBe(0)
    expect(getPositionAreaTotal({ width: 600, length: 600, quantity: 0 })).toBe(0)
  })

  it('панель: сумма = цена за единицу × количество, площадь не участвует', () => {
    expect(getPositionTotalPrice({ kind: 'panel', width: 600, length: 600, quantity: 3, unit_price: 150 })).toBe(450)
  })

  it('фасад с ценой за м²: сумма = площадь × цена за м²', () => {
    expect(getPositionTotalPrice({ kind: 'facade', width: 500, length: 700, quantity: 2, price_per_m2: 4000, unit_price: 999 }))
      .toBeCloseTo(2800)
  })

  it('фасад без цены за м² считается как панель', () => {
    expect(getPositionTotalPrice({ kind: 'facade', width: 500, length: 700, quantity: 2, price_per_m2: 0, unit_price: 100 })).toBe(200)
  })

  it('цена за м²: прямая, если задана; иначе выводится из суммы и площади', () => {
    expect(getPositionPricePerM2Display({ price_per_m2: 3500 })).toEqual({ value: 3500, kind: 'direct' })
    const derived = getPositionPricePerM2Display({ kind: 'panel', width: 1000, length: 500, quantity: 2, unit_price: 300 })
    expect(derived?.kind).toBe('derived')
    expect(derived?.value).toBeCloseTo(600)
    expect(getPositionPricePerM2Display({ kind: 'panel', width: 1000, length: 500, quantity: 2 })).toBeNull()
  })
})

describe('схема кромки', () => {
  const sides = ['top', 'right', 'bottom', 'left'] as const
  const activeSides = (scheme: string | null) => sides.filter((side) => isEdgeSideActive(scheme, side))

  it.each([
    ['O', ['top', 'right', 'bottom', 'left']],
    ['=', ['top', 'bottom']],
    ['||', ['right', 'left']],
    ['long_one', ['bottom']],
    ['short_one', ['right']],
    ['L', ['top', 'left']],
    ['П', ['top', 'right', 'left']],
    ['none', []],
    [null, []],
    ['unknown', []],
  ])('%s → %j', (scheme, expected) => {
    expect(activeSides(scheme)).toEqual(expected)
  })

  it('описание схемы', () => {
    expect(getEdgeSchemeSummary(null)).toBe('Кромка не применяется')
    expect(getEdgeSchemeSummary('O')).toBe('Кромка по периметру: верх, низ, левая и правая стороны')
    expect(getEdgeSchemeSummary('П')).toBe('Кромка по схеме П: верх, левая и правая стороны')
    expect(getEdgeSchemeSummary('???')).toBe('Схема не распознана')
  })
})

describe('выбор кромки по сторонам', () => {
  it('все 16 наборов сторон имеют собственный сохраняемый код', () => {
    const seen = new Set<string>()
    for (let mask = 0; mask < 16; mask++) {
      const sides = EDGE_SIDES.filter((_, index) => (mask & (1 << index)) !== 0)
      const scheme = getEdgeSchemeForSides(sides)
      seen.add(scheme)
      expect(getEdgeSidesForScheme(scheme)).toEqual(sides)
    }
    expect(seen.size).toBe(16)
  })

  it('сохранённые коды продолжают обозначать прежние стороны', () => {
    expect(getEdgeSchemeForSides(['bottom'])).toBe('long_one')
    expect(getEdgeSchemeForSides(['right'])).toBe('short_one')
    expect(getEdgeSchemeForSides(['top', 'left'])).toBe('L')
    expect(getEdgeSchemeForSides(['left', 'top', 'right'])).toBe('П')
  })

  it('метраж трёх сторон учитывает число торцов по ширине и длине', () => {
    expect(getEdgeLengthMeters('right_bottom_left', 500, 800)).toBeCloseTo(1.8)
    expect(getEdgeLengthMeters('top_right_bottom', 500, 800)).toBeCloseTo(2.1)
    expect(getEdgeLengthMeters('top_bottom_left', 500, 800)).toBeCloseTo(2.1)
  })

  it('неизвестная схема — без сторон', () => {
    expect(getEdgeSidesForScheme('???')).toEqual([])
    expect(getEdgeSidesForScheme(null)).toEqual([])
  })
})

describe('detailExceedsSheet — деталь больше листа', () => {
  // Лист 2750×1830
  it.each([
    [600, 400, false],
    [1830, 2750, false],
    [2750, 1830, false],
    [2751, 100, true],
    [100, 2751, true],
    // Известное упущение (UI_UX_POSITION_DIALOGS.md, блок D): 1900 > 1830, деталь не помещается
    // ни в одной ориентации, но проверка срабатывает, только если превышена и бо́льшая сторона листа.
    [1900, 2700, false],
  ])('%s×%s на листе 2750×1830 → %s', (w, l, expected) => {
    expect(detailExceedsSheet(w, l, 2750, 1830)).toBe(expected)
  })

  it('не зависит от ориентации листа', () => {
    expect(detailExceedsSheet(2751, 100, 1830, 2750)).toBe(true)
    expect(detailExceedsSheet(600, 400, 1830, 2750)).toBe(false)
  })
})

describe('buildPositionPayload — данные позиции перед отправкой', () => {
  const panel = {
    id: null,
    project_id: '55',
    kind: 'panel',
    detail_type_id: 3,
    material_id: 10,
    facade_material_id: null,
    finished_product_specification_id: null,
    material_price_id: null,
    edge_material_id: 20,
    edge_scheme: 'O',
    width: 600,
    length: 400,
    quantity: 2,
    custom_name: 'Полка',
  }

  it('панель с кромкой отправляется как есть', () => {
    expect(buildPositionPayload(panel)).toEqual(panel)
  })

  it('не меняет исходную модель формы', () => {
    const model = { ...panel, edge_scheme: 'none', material: { id: 10 } }
    buildPositionPayload(model)
    expect(model.edge_scheme).toBe('none')
    expect(model.edge_material_id).toBe(20)
    expect(model.material).toEqual({ id: 10 })
  })

  it('панель без кромки: схема none и материал кромки сбрасывается', () => {
    expect(buildPositionPayload({ ...panel, edge_scheme: '' })).toMatchObject({ edge_scheme: 'none', edge_material_id: null })
    expect(buildPositionPayload({ ...panel, edge_scheme: 'none' })).toMatchObject({ edge_scheme: 'none', edge_material_id: null })
  })

  it('объекты материалов заменяются их id', () => {
    const payload = buildPositionPayload({ ...panel, material_id: { id: 11, name: 'ЛДСП' }, edge_material_id: { id: 21 } })
    expect(payload.material_id).toBe(11)
    expect(payload.edge_material_id).toBe(21)
  })

  it('удаляет связанные данные, пришедшие при редактировании', () => {
    const payload = buildPositionPayload({
      ...panel,
      price_quotes: [1],
      facade_material: {},
      finished_product_specification: {},
      material_price: {},
      material: {},
    })
    for (const key of ['price_quotes', 'facade_material', 'finished_product_specification', 'material_price', 'material']) {
      expect(payload).not.toHaveProperty(key)
    }
  })

  const facade = {
    ...panel,
    kind: 'facade',
    material_id: null,
    edge_material_id: null,
    edge_scheme: 'none',
    detail_type_id: null,
    facade_material_id: 7,
    material_price_id: 8,
    finished_product_specification_id: 5,
    price_per_m2: 4200,
    thickness_mm: '19',
    finish_type: 'enamel',
    finish_name: null,
  }

  it('фасад: сбрасывает facade_material_id и material_price_id, толщина → число', () => {
    expect(buildPositionPayload(facade)).toMatchObject({
      facade_material_id: null,
      material_price_id: null,
      finished_product_specification_id: 5,
      thickness_mm: 19,
      finish_type: 'enamel',
    })
  })

  it('фасад: схема кромки не трогается (сбрасывается только у панели)', () => {
    expect(buildPositionPayload({ ...facade, edge_scheme: '' }).edge_scheme).toBe('')
  })

  it('свободный текст отделки переносится в finish_name', () => {
    expect(buildPositionPayload({ ...facade, finish_type: 'Эмаль' })).toMatchObject({ finish_type: null, finish_name: 'Эмаль' })
    expect(buildPositionPayload({ ...facade, finish_type: 'Эмаль', finish_name: 'Матовая' }))
      .toMatchObject({ finish_type: null, finish_name: 'Матовая' })
  })

  it('нечисловая или нулевая толщина → null', () => {
    expect(buildPositionPayload({ ...facade, thickness_mm: 'abc' }).thickness_mm).toBeNull()
    expect(buildPositionPayload({ ...facade, thickness_mm: 0 }).thickness_mm).toBeNull()
  })
})
