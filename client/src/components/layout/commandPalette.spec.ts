import { describe, expect, it } from 'vitest'
import {
  isPaletteShortcut,
  matchRank,
  projectToCommand,
  searchCommands,
  type CommandItem,
} from './commandPalette'

const section = (title: string, extra: Partial<CommandItem> = {}): CommandItem => ({
  id: `section:${title}`,
  group: 'sections',
  title,
  icon: 'mdi-circle',
  to: `/${title}`,
  ...extra,
})

describe('projectToCommand', () => {
  it('ведёт в редактор по public_id, заголовок — номер дела, подпись — адрес', () => {
    expect(projectToCommand({ id: 7, public_id: 'prj_1', number: ' 2-15/24 ', address: 'Ленина, 1' })).toMatchObject({
      id: 'project:prj_1',
      group: 'projects',
      title: '2-15/24',
      subtitle: 'Ленина, 1',
      to: '/projects/prj_1/edit',
    })
  })

  it('без public_id и номера — по id и с понятной подписью', () => {
    expect(projectToCommand({ id: 7 })).toMatchObject({ title: 'Без номера', subtitle: undefined, to: '/projects/7/edit' })
  })
})

describe('matchRank', () => {
  it('начало заголовка важнее слова внутри, а то — вхождения и подписи', () => {
    expect(matchRank(section('Материалы'), 'мат')).toBe(0)
    expect(matchRank(section('Тариф и лимиты'), 'лим')).toBe(1)
    expect(matchRank(section('Изделия'), 'дел')).toBe(2)
    expect(matchRank(section('Проекты', { subtitle: 'Работа' }), 'раб')).toBe(3)
  })

  it('требует все слова запроса, не различает регистр и ё/е', () => {
    expect(matchRank(section('Настройки проекта по умолчанию'), 'НАСТР умолч')).toBe(0)
    expect(matchRank(section('Настройки проекта'), 'настр тариф')).toBeNull()
    expect(matchRank(section('Счёт'), 'счет')).toBe(0)
  })
})

describe('searchCommands', () => {
  const projects = Array.from({ length: 12 }, (_, i) =>
    projectToCommand({ id: i + 1, number: `${i + 1}-А/26`, address: i === 3 ? 'ул. Мира, 5' : 'ул. Ленина' }),
  )
  const items = [...projects, section('Материалы', { subtitle: 'Справочники' }), section('Мир цен', { group: 'apps' })]

  it('без запроса: последние 5 проектов и все разделы, группы в фиксированном порядке', () => {
    const groups = searchCommands(items, '  ')
    expect(groups.map((g) => g.label)).toEqual(['Проекты', 'Разделы', 'Приложения'])
    expect(groups[0]?.items).toHaveLength(5)
  })

  it('находит проект по номеру дела и ставит точное начало выше', () => {
    const groups = searchCommands(items, '1')
    expect(groups[0]?.group).toBe('projects')
    expect(groups[0]?.items.map((i) => i.title).slice(0, 4)).toEqual(['1-А/26', '10-А/26', '11-А/26', '12-А/26'])
    expect(groups[0]?.items.length).toBeLessThanOrEqual(8)
  })

  it('находит проект по адресу и раздел по названию в одной выдаче', () => {
    const groups = searchCommands(items, 'мир')
    expect(groups.find((g) => g.group === 'projects')?.items.map((i) => i.title)).toEqual(['4-А/26'])
    expect(groups.find((g) => g.group === 'apps')?.items.map((i) => i.title)).toEqual(['Мир цен'])
  })

  it('пустая выдача, если ничего не подошло', () => {
    expect(searchCommands(items, 'zzz')).toEqual([])
  })
})

describe('isPaletteShortcut', () => {
  const key = (overrides: Partial<KeyboardEvent>) =>
    ({ key: 'k', code: 'KeyK', ctrlKey: false, metaKey: false, altKey: false, shiftKey: false, ...overrides }) as KeyboardEvent

  it('Ctrl+K и ⌘K, в том числе в русской раскладке', () => {
    expect(isPaletteShortcut(key({ ctrlKey: true }))).toBe(true)
    expect(isPaletteShortcut(key({ metaKey: true }))).toBe(true)
    expect(isPaletteShortcut(key({ ctrlKey: true, key: 'л' }))).toBe(true)
  })

  it('не срабатывает без модификатора и с Shift/Alt', () => {
    expect(isPaletteShortcut(key({}))).toBe(false)
    expect(isPaletteShortcut(key({ ctrlKey: true, shiftKey: true }))).toBe(false)
    expect(isPaletteShortcut(key({ ctrlKey: true, altKey: true }))).toBe(false)
  })
})
