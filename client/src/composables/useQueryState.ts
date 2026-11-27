import { ref, watch, type Ref } from 'vue'
import { useRoute, useRouter, type Router } from 'vue-router'

// Изменения нескольких параметров в одном такте (например, «Сбросить фильтры»)
// собираются в одно обновление адреса, иначе второе затёрло бы первое.
const pendingByRouter = new WeakMap<Router, Record<string, string | undefined>>()

function scheduleQueryUpdate(router: Router, key: string, value: string | undefined) {
  let pending = pendingByRouter.get(router)
  if (!pending) {
    pending = {}
    pendingByRouter.set(router, pending)
    const batch = pending
    void Promise.resolve().then(() => {
      pendingByRouter.delete(router)
      const query = { ...router.currentRoute.value.query }
      let changed = false
      for (const [name, next] of Object.entries(batch)) {
        if ((query[name] ?? undefined) === next) continue
        changed = true
        if (next === undefined) delete query[name]
        else query[name] = next
      }
      if (changed) void router.replace({ query })
    })
  }
  pending[key] = value
}

/**
 * Состояние фильтра в адресной строке (`?q=…&status=…`): ссылку с фильтром можно отправить,
 * а «Назад» и перезагрузка его сохраняют. Пустое значение и значение по умолчанию убирают
 * параметр из адреса.
 *
 *   const search = useQueryState('q', '')
 *   const status = useQueryState<string | null>('status', null)
 *   const domain = useQueryState<'all' | 'materials'>('domain', 'all', ['all', 'materials'])
 *
 * История не засоряется: адрес обновляется через `router.replace`.
 */
export function useQueryState(key: string, defaultValue: string): Ref<string>
export function useQueryState<T extends string | null>(key: string, defaultValue: T, allowed?: readonly NonNullable<T>[]): Ref<T>
export function useQueryState<T extends string | null>(key: string, defaultValue: T, allowed?: readonly NonNullable<T>[]): Ref<T> {
  const route = useRoute()
  const router = useRouter()

  const read = (): T => {
    const raw = route.query[key]
    const value = Array.isArray(raw) ? raw[0] : raw
    if (typeof value !== 'string' || value === '') return defaultValue
    // Значение не из списка допустимых (например, подправленная руками ссылка) — по умолчанию
    if (allowed && !allowed.includes(value as NonNullable<T>)) return defaultValue
    return value as T
  }

  const state = ref(read()) as Ref<T>

  watch(state, (value) => {
    const next = value == null || value === '' || value === defaultValue ? undefined : String(value)
    scheduleQueryUpdate(router, key, next)
  })

  // Переход по ссылке с другим фильтром на той же странице
  watch(
    () => route.query[key],
    () => {
      const value = read()
      if (value !== state.value) state.value = value
    },
  )

  return state
}
