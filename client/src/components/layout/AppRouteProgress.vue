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

const SHOW_DELAY_MS = 150

const router = useRouter()
const visible = ref(false)
let timer: ReturnType<typeof setTimeout> | undefined

function stop() {
  clearTimeout(timer)
  timer = undefined
  visible.value = false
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
const removeAfter = router.afterEach(stop)
const removeError = router.onError(stop)

onBeforeUnmount(() => {
  stop()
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
