import type { MenuSection } from '@/layouts/shell/sidebarConfig'

const cryptoPaths = [
  '/app/crypto',
  '/app/crypto/sign',
  '/app/crypto/verify',
  '/app/crypto/setup',
] as const

export const CRYPTO_PILOT_ENABLED = import.meta.env.VITE_CRYPTO_PILOT_ENABLED === 'true'

export function isCryptoPath(path: string): boolean {
  return cryptoPaths.some((allowed) => allowed === path)
}

export function safeIntended(input: unknown): string | undefined {
  if (
    typeof input !== 'string' ||
    !input.startsWith('/') ||
    input.startsWith('//') ||
    /[\\\u0000-\u0020\u007f]/.test(input)
  )
    return

  try {
    const rawPath = input.split(/[?#]/, 1)[0]!
    const decodedPath = decodeURIComponent(rawPath)
    if (decodedPath.startsWith('//') || /[\\\u0000-\u0020\u007f]/.test(decodedPath)) return

    const normalized = new URL(decodedPath, 'https://prism.invalid')
    if (normalized.origin !== 'https://prism.invalid') return
    const path = normalized.pathname.toLowerCase().replace(/\/{2,}/g, '/')
    if (path === '/app/crypto' || path.startsWith('/app/crypto/')) {
      return isCryptoPath(input) ? input : undefined
    }

    return input
  } catch {
    return undefined
  }
}

export const cryptoSidebarSections: MenuSection[] = [
  {
    title: 'Крипто',
    items: [
      {
        title: 'Подписание',
        routeName: 'crypto-sign',
        icon: 'mdi-file-sign',
        exact: true,
        showInRail: true,
      },
      {
        title: 'Проверка',
        routeName: 'crypto-verify',
        icon: 'mdi-shield-check-outline',
        exact: true,
        showInRail: true,
      },
      {
        title: 'Рабочее место',
        routeName: 'crypto-setup',
        icon: 'mdi-laptop',
        exact: true,
        showInRail: true,
      },
    ],
  },
]

let hasWork = false

export function markCryptoWork(active: boolean): void {
  hasWork = active
}

export function hasCryptoWork(): boolean {
  return hasWork
}

let closeCurrentWorkspace: (() => void) | undefined

export function registerCryptoWorkspace(close: () => void): () => void {
  closeCurrentWorkspace = close
  return () => {
    if (closeCurrentWorkspace === close) closeCurrentWorkspace = undefined
  }
}

export function closeCryptoWorkspace(): void {
  closeCurrentWorkspace?.()
}
