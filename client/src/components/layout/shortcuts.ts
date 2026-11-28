/**
 * Реестр горячих клавиш (дорожная карта, блок 4.4).
 *
 * Единственный источник для окна «?». Сюда добавляется каждое новое сочетание —
 * только то, что действительно работает в приложении.
 */

/** Одно сочетание: клавиши, нажимаемые вместе. «Mod» — Ctrl, на Mac — ⌘ */
export type KeyCombo = string[]

export interface ShortcutItem {
  /** Варианты сочетаний (любой из них) */
  combos: KeyCombo[]
  description: string
}

export interface ShortcutGroup {
  id: string
  title: string
  items: ShortcutItem[]
}

export const SHORTCUT_GROUPS: ShortcutGroup[] = [
  {
    id: 'global',
    title: 'Везде',
    items: [
      { combos: [['Mod', 'K']], description: 'Поиск проектов и разделов' },
      { combos: [['?']], description: 'Эта справка' },
      { combos: [['Mod', 'Клик']], description: 'Открыть ссылку, проект или раздел в новой вкладке' },
    ],
  },
  {
    id: 'palette',
    title: 'Поиск',
    items: [
      { combos: [['↑'], ['↓']], description: 'Выбрать результат' },
      { combos: [['Enter']], description: 'Открыть' },
      { combos: [['Mod', 'Enter']], description: 'Открыть в новой вкладке' },
      { combos: [['Esc']], description: 'Закрыть' },
    ],
  },
  {
    id: 'drawer',
    title: 'Правая панель записи',
    items: [
      { combos: [['←'], ['→']], description: 'Предыдущая / следующая запись' },
      { combos: [['Esc']], description: 'Закрыть (спросит, если есть несохранённые изменения)' },
    ],
  },
  {
    id: 'forms',
    title: 'Формы',
    items: [
      { combos: [['Mod', 'Enter']], description: 'Сохранить шаблон в справочнике «Объекты»' },
    ],
  },
  {
    id: 'expert-files',
    title: 'Эксперт · файлы',
    items: [
      { combos: [['Mod', 'A']], description: 'Выделить все файлы' },
      { combos: [['Mod', 'Клик']], description: 'Добавить файл к выделению или убрать из него' },
      { combos: [['Shift', 'Клик']], description: 'Выделить диапазон файлов' },
      { combos: [['Esc']], description: 'Снять выделение' },
    ],
  },
]

export function isMacPlatform(platform = typeof navigator !== 'undefined' ? navigator.platform : ''): boolean {
  return /Mac|iPhone|iPad|iPod/.test(platform)
}

/** Подпись клавиши для текущей платформы */
export function keyLabel(key: string, mac = isMacPlatform()): string {
  if (key === 'Mod') return mac ? '⌘' : 'Ctrl'
  if (key === 'Shift') return mac ? '⇧' : 'Shift'
  return key
}

/** Открывать справку по «?» — но не когда человек печатает знак вопроса в поле */
export function isHelpShortcut(event: Pick<KeyboardEvent, 'key' | 'ctrlKey' | 'metaKey' | 'altKey' | 'target'>): boolean {
  if (event.key !== '?' || event.ctrlKey || event.metaKey || event.altKey) return false
  const target = event.target
  if (!(target instanceof HTMLElement)) return true
  if (target.isContentEditable) return false
  return !target.closest('input, textarea, select, [contenteditable="true"], [role="textbox"], [role="combobox"]')
}
