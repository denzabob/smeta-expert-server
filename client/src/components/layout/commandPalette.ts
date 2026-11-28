/**
 * Командная палитра Ctrl+K (дорожная карта, блок 3.4): данные и поиск.
 *
 * Палитра только переходит по адресам — ничего не создаёт и не удаляет.
 * Источники: пункты сайдбара, меню приложений, меню аккаунта и список проектов
 * (`GET /api/projects`, тот же, что у реестра проектов).
 */

export type CommandGroup = 'projects' | 'sections' | 'apps' | 'account'

export interface CommandItem {
  id: string
  group: CommandGroup
  title: string
  subtitle?: string
  icon: string
  /** Путь внутри приложения (router) или внешняя/статическая ссылка */
  to: string
  /** true — ссылка вне Vue Router (например, /docs) */
  external?: boolean
  /** Дополнительные слова для поиска */
  keywords?: string[]
}

export const COMMAND_GROUP_LABELS: Record<CommandGroup, string> = {
  projects: 'Проекты',
  sections: 'Разделы',
  apps: 'Приложения',
  account: 'Аккаунт',
}

/** Порядок групп в выдаче */
export const COMMAND_GROUP_ORDER: CommandGroup[] = ['projects', 'sections', 'apps', 'account']

/** Сколько проектов показывать: без запроса — последние, с запросом — лучшие совпадения */
export const PROJECTS_LIMIT_EMPTY = 5
export const PROJECTS_LIMIT_QUERY = 8

export interface ProjectLike {
  id: number | string
  public_id?: string | null
  number?: string | null
  address?: string | null
}

export function projectToCommand(project: ProjectLike): CommandItem {
  const key = project.public_id || String(project.id)
  return {
    id: `project:${key}`,
    group: 'projects',
    title: project.number?.trim() || 'Без номера',
    subtitle: project.address?.trim() || undefined,
    icon: 'mdi-folder-outline',
    to: `/projects/${key}/edit`,
  }
}

export function normalizeSearch(value: string): string {
  return value.toLowerCase().replace(/ё/g, 'е').replace(/\s+/g, ' ').trim()
}

/**
 * Ранг совпадения: 0 — заголовок начинается с запроса, 1 — слово заголовка
 * начинается с запроса, 2 — запрос внутри заголовка, 3 — совпало по подписи
 * или ключевым словам. null — не подходит (все слова запроса должны найтись).
 */
export function matchRank(item: CommandItem, query: string): number | null {
  const q = normalizeSearch(query)
  if (!q) return 0

  const title = normalizeSearch(item.title)
  const haystack = normalizeSearch([item.title, item.subtitle ?? '', ...(item.keywords ?? [])].join(' '))
  const tokens = q.split(' ')
  if (!tokens.every((token) => haystack.includes(token))) return null

  // Совпало не только по заголовку — ниже любых совпадений по заголовку
  if (!tokens.every((token) => title.includes(token))) return 3
  // Ранг по первому слову запроса: так «настр умолч» стоит как «настр»
  const first = tokens[0] ?? q
  if (title.startsWith(first)) return 0
  if (title.split(/[\s/\-–—.,]+/).some((word) => word.startsWith(first))) return 1
  return 2
}

export interface CommandResultGroup {
  group: CommandGroup
  label: string
  items: CommandItem[]
}

/** Отфильтровать, отсортировать по рангу (стабильно) и разложить по группам */
export function searchCommands(items: CommandItem[], query: string): CommandResultGroup[] {
  const hasQuery = normalizeSearch(query) !== ''
  const ranked = items
    .map((item, index) => ({ item, index, rank: matchRank(item, query) }))
    .filter((entry): entry is { item: CommandItem; index: number; rank: number } => entry.rank !== null)
    .sort((a, b) => a.rank - b.rank || a.index - b.index)

  return COMMAND_GROUP_ORDER.map((group) => {
    let groupItems = ranked.filter((entry) => entry.item.group === group).map((entry) => entry.item)
    if (group === 'projects') {
      groupItems = groupItems.slice(0, hasQuery ? PROJECTS_LIMIT_QUERY : PROJECTS_LIMIT_EMPTY)
    }
    return { group, label: COMMAND_GROUP_LABELS[group], items: groupItems }
  }).filter((entry) => entry.items.length > 0)
}

/** Сочетание открытия палитры: Ctrl+K (Windows/Linux) или ⌘K (macOS) */
export function isPaletteShortcut(event: Pick<KeyboardEvent, 'key' | 'code' | 'ctrlKey' | 'metaKey' | 'altKey' | 'shiftKey'>): boolean {
  if (!(event.ctrlKey || event.metaKey) || event.altKey || event.shiftKey) return false
  // code — чтобы сочетание работало и в русской раскладке (Ctrl+Л)
  return event.code === 'KeyK' || event.key.toLowerCase() === 'k'
}
