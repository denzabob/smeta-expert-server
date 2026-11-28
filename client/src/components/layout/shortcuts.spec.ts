// @vitest-environment jsdom
import { describe, expect, it } from 'vitest'
import { SHORTCUT_GROUPS, isHelpShortcut, isMacPlatform, keyLabel } from './shortcuts'

const key = (target: EventTarget | null, extra: Partial<KeyboardEvent> = {}) =>
  ({ key: '?', ctrlKey: false, metaKey: false, altKey: false, target, ...extra }) as KeyboardEvent

describe('shortcuts', () => {
  it('«?» открывает справку со страницы, но не из полей ввода', () => {
    const div = document.createElement('div')
    const input = document.createElement('input')
    const textarea = document.createElement('textarea')
    expect(isHelpShortcut(key(div))).toBe(true)
    expect(isHelpShortcut(key(input))).toBe(false)
    expect(isHelpShortcut(key(textarea))).toBe(false)
    expect(isHelpShortcut(key(div, { ctrlKey: true }))).toBe(false)
    expect(isHelpShortcut(key(div, { key: '/' }))).toBe(false)
  })

  it('Mod — Ctrl на Windows и ⌘ на Mac', () => {
    expect(isMacPlatform('MacIntel')).toBe(true)
    expect(isMacPlatform('Win32')).toBe(false)
    expect(keyLabel('Mod', false)).toBe('Ctrl')
    expect(keyLabel('Mod', true)).toBe('⌘')
    expect(keyLabel('Shift', true)).toBe('⇧')
    expect(keyLabel('Enter', true)).toBe('Enter')
  })

  it('в справке есть поиск и сама справка; описания в группе не повторяются', () => {
    const all = SHORTCUT_GROUPS.flatMap((group) => group.items)
    expect(all.some((item) => item.combos.some((combo) => combo.join('+') === 'Mod+K'))).toBe(true)
    expect(all.some((item) => item.combos.some((combo) => combo.join('+') === '?'))).toBe(true)
    for (const group of SHORTCUT_GROUPS) {
      const descriptions = group.items.map((item) => item.description)
      expect(new Set(descriptions).size, group.id).toBe(descriptions.length)
    }
  })
})
