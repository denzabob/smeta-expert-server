import { describe, expect, it, vi } from 'vitest'
import {
  buildApplicationMenu,
  persistLastApplication,
  resolveActiveApplication,
  resolvePriceIndicesGuardDecision,
  selectSidebarConfig,
} from './application'

describe('Price Indices application helpers', () => {
  it.each([
    ['/projects', 'estimates'],
    ['/app/indices', 'price_indices'],
    ['/app/indices/calculations', 'price_indices'],
    ['/expert', 'expert'],
    ['/expert/projects/demo-commodity/chat', 'expert'],
    ['/admin/system/users', 'admin'],
    ['/parser/history', 'parser'],
  ] as const)('resolves %s as %s', (path, application) => {
    expect(resolveActiveApplication(path)).toBe(application)
  })

  it('uses estimates sidebar by default and indices sidebar only for indices routes', () => {
    const estimates = [{ id: 'estimates' }]
    const indices = [{ id: 'indices' }]

    expect(selectSidebarConfig('estimates', estimates, indices)).toBe(estimates)
    expect(selectSidebarConfig('admin', estimates, indices)).toBe(estimates)
    expect(selectSidebarConfig('price_indices', estimates, indices)).toBe(indices)
  })

  it('shows Price Indices only to an exact admin role with available capability', () => {
    const regularItems = buildApplicationMenu({ id: 2, role: 'user' }, 'available')
    const pendingAdminItems = buildApplicationMenu({ id: 3, role: 'admin' }, 'idle')
    const availableAdminItems = buildApplicationMenu({ id: 3, role: 'admin' }, 'available')

    expect(regularItems.map((item) => item.id)).toEqual(['estimates', 'expert'])
    expect(pendingAdminItems.map((item) => item.id)).toEqual(['estimates', 'expert'])
    expect(availableAdminItems.map((item) => item.id)).toEqual([
      'estimates',
      'price_indices',
      'expert',
    ])
  })

  it('preserves existing id=1 visibility for admin and parser without exposing indices', () => {
    const items = buildApplicationMenu({ id: 1, role: 'user' }, 'available')

    expect(items.map((item) => item.id)).toEqual(['estimates', 'expert', 'admin', 'parser'])
  })

  it.each([
    { id: 2, role: 'user', is_admin: true },
    { id: 2, role: 'admin', is_admin: true },
    { id: 2, role: 'superadmin', is_admin: true },
    { id: 2, user_role: 'superadmin' },
    { id: true, role: 'admin' },
  ])('hides admin and parser for %j', (user) => {
    expect(buildApplicationMenu(user, 'available').some((item) => item.id === 'admin' || item.id === 'parser'))
      .toBe(false)
  })

  it.each([
    ['available', 'allow'],
    ['forbidden', 'forbidden'],
    ['idle', 'unavailable'],
    ['loading', 'unavailable'],
    ['disabled', 'unavailable'],
    ['error', 'unavailable'],
  ] as const)('maps %s capability to %s guard decision', (status, decision) => {
    expect(resolvePriceIndicesGuardDecision(status)).toBe(decision)
  })

  it('stores the last application without affecting route resolution', () => {
    const storage = { setItem: vi.fn() }

    persistLastApplication('price_indices', storage)

    expect(storage.setItem).toHaveBeenCalledWith('prisma.lastApplication', 'price_indices')
    expect(resolveActiveApplication('/projects')).toBe('estimates')
  })
})
