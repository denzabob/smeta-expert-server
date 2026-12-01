import { describe, expect, it } from 'vitest'
import { buildApplicationMenu, resolveActiveApplication } from '@/modules/price-indices/application'
import { isCryptoPath, safeIntended } from './navigation'

describe('Crypto navigation', () => {
  it.each(['/app/crypto', '/app/crypto/sign', '/app/crypto/verify', '/app/crypto/setup'])(
    'accepts the exact local return path %s',
    (path) => {
      expect(isCryptoPath(path)).toBe(true)
      expect(safeIntended(path)).toBe(path)
      expect(resolveActiveApplication(path)).toBe('crypto')
    },
  )

  it.each([
    '/app/crypto/sign?token=opaque',
    '/app/crypto/verify#secret',
    '/app/%63rypto/sign',
    '/app/crypto/unknown',
    '/app/crypto/sign/',
    '/APP/CRYPTO/SIGN',
    '/app/test/../crypto/sign',
  ])('does not allow ambiguous Crypto return %s', (path) => {
    expect(safeIntended(path)).toBeUndefined()
  })

  it('rejects absolute and protocol-relative return targets', () => {
    const foreign = 'example.invalid/app/crypto/sign'
    expect(safeIntended('https:' + '/' + '/' + foreign)).toBeUndefined()
    expect(safeIntended('/' + '/' + foreign)).toBeUndefined()
    expect(safeIntended('/%2f' + foreign)).toBeUndefined()
    expect(safeIntended('/%5c' + foreign)).toBeUndefined()
  })

  it('preserves ordinary internal navigation and exposes Crypto only after authorization', () => {
    expect(safeIntended('/projects?sort=updated')).toBe('/projects?sort=updated')
    expect(buildApplicationMenu({ id: 2 }, 'forbidden').map(({ id }) => id)).toEqual([
      'estimates',
      'expert',
    ])
    expect(buildApplicationMenu({ id: 2 }, 'forbidden', true).map(({ id }) => id)).toEqual([
      'estimates',
      'expert',
      'crypto',
    ])
  })
})
