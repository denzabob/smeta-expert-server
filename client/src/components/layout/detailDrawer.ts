/**
 * Правая панель записи (дорожная карта, блок 4.3): стандартные ширины и клавиши.
 */

export type DrawerSize = 'sm' | 'md' | 'lg'

/** sm — карточка и короткая форма, md — форма с секциями, lg — таблица внутри панели */
export const DRAWER_WIDTHS: Record<DrawerSize, number> = { sm: 400, md: 560, lg: 760 }

/** Ширина до появления стандарта — сохраняется для старых вызовов без size/width */
export const DRAWER_LEGACY_WIDTH = 440

export function resolveDrawerWidth(size?: DrawerSize, width?: number): number {
  if (width !== undefined) return width
  if (size) return DRAWER_WIDTHS[size]
  return DRAWER_LEGACY_WIDTH
}

/** Стрелки в полях ввода двигают курсор — переключать запись там нельзя */
export function isEditableTarget(target: EventTarget | null): boolean {
  if (!(target instanceof HTMLElement)) return false
  if (target.isContentEditable) return true
  return Boolean(target.closest('input, textarea, select, [contenteditable="true"], [role="textbox"], [role="combobox"], [role="listbox"], [role="slider"]'))
}

export type DrawerKeyAction = 'close' | 'prev' | 'next' | null

export function resolveDrawerKey(event: Pick<KeyboardEvent, 'key' | 'ctrlKey' | 'metaKey' | 'altKey' | 'shiftKey' | 'target' | 'defaultPrevented'>): DrawerKeyAction {
  if (event.defaultPrevented) return null
  if (event.key === 'Escape') return 'close'
  if (event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return null
  if (isEditableTarget(event.target)) return null
  if (event.key === 'ArrowLeft') return 'prev'
  if (event.key === 'ArrowRight') return 'next'
  return null
}
