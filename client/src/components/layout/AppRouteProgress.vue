<template>
  <!--
    Полоса перехода между страницами: пока грузится код страницы и выполняются guards,
    старая страница остаётся на экране — полоса показывает, что клик принят.
    Появляется только для переходов дольше SHOW_DELAY_MS, чтобы быстрые не мигали.
  -->
  <div v-if="visible" class="app-route-progress" role="progressbar" aria-label="Загрузка страницы" />
</template>

<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue'
import { useRouter } from 'vue-router'
import { notify } from '@/composables/useNotify'

const SHOW_DELAY_MS = 150
const ROUTE_ASSET_ERROR = /failed to fetch dynamically imported module|error loading dynamically imported module|importing a module script failed|unable to preload CSS|loading chunk [\w.-]+ failed/i

const router = useRouter()
const visible = ref(false)
let timer: ReturnType<typeof setTimeout> | undefined
let recoveryNotice: number | undefined

function stop() {
  clearTimeout(timer)
  timer = undefined
  visible.value = false
}

function dismissRecoveryNotice() {
  if (recoveryNotice === undefined) return
  notify.dismiss(recoveryNotice)
  recoveryNotice = undefined
}

const removeBefore = router.beforeEach((to, from) => {
  // Смена только query/hash (фильтры, вкладки) — не переход между страницами
  if (to.path !== from.path) {
    clearTimeout(timer)
    timer = setTimeout(() => {
      visible.value = true
    }, SHOW_DELAY_MS)
  }
  return true
})
const removeAfter = router.afterEach((_to, _from, failure) => {
  stop()
  if (!failure) dismissRecoveryNotice()
})
const removeError = router.onError((error, to) => {
  stop()
  if (!(error instanceof Error) || !ROUTE_ASSET_ERROR.test(error.message)) return

  const target = new URL(router.resolve(to.fullPath).href, window.location.href)
  if (target.origin !== window.location.origin) return

  dismissRecoveryNotice()
  recoveryNotice = notify.error('Не удалось загрузить раздел. Обновите приложение и попробуйте снова.', {
    timeout: 0,
    action: {
      label: 'Обновить',
      run: () => {
        if (target.href === window.location.href) window.location.reload()
        else window.location.assign(target.href)
      },
    },
  })
})

onBeforeUnmount(() => {
  stop()
  dismissRecoveryNotice()
  removeBefore()
  removeAfter()
  removeError()
})
</script>

<style scoped>
.app-route-progress {
  position: fixed;
  top: 0;
  left: 0;
  right: 0;
  z-index: 2400;
  height: 2px;
  overflow: hidden;
  background: rgba(var(--v-theme-primary), 0.15);
  pointer-events: none;
}

.app-route-progress::after {
  content: "";
  position: absolute;
  inset: 0;
  width: 35%;
  background: rgb(var(--v-theme-primary));
  animation: app-route-progress 1.1s var(--motion-easing) infinite;
}

@keyframes app-route-progress {
  from { transform: translateX(-100%); }
  to { transform: translateX(300%); }
}

@media (prefers-reduced-motion: reduce) {
  .app-route-progress::after {
    width: 100%;
    animation: none;
    opacity: 0.6;
  }
}
</style>
