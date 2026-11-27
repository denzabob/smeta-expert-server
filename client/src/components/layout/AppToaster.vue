<template>
  <v-snackbar
    v-if="current"
    :key="current.id"
    :model-value="true"
    :timeout="current.timeout > 0 ? current.timeout : -1"
    :color="toneColor[current.tone]"
    location="bottom center"
    variant="flat"
    class="app-toaster"
    @update:model-value="(open: boolean) => !open && close()"
  >
    <!-- Vuetify сам делает содержимое областью role="status" aria-live="polite";
         ошибки дополнительно помечаем role="alert", чтобы их зачитывали сразу. -->
    <div class="app-toaster__body">
      <v-icon :icon="toneIcon[current.tone]" size="20" aria-hidden="true" />
      <span :role="current.tone === 'error' ? 'alert' : undefined">{{ current.text }}</span>
    </div>

    <template #actions>
      <v-btn v-if="current.action" variant="text" @click="runAction">
        {{ current.action.label }}
      </v-btn>
      <v-btn icon="mdi-close" variant="text" size="small" aria-label="Закрыть уведомление" @click="close" />
    </template>
  </v-snackbar>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { dismissNotification, notificationState, type NotifyTone } from '@/composables/useNotify'

const current = computed(() => notificationState.queue[0] ?? null)

const toneColor: Record<NotifyTone, string> = {
  success: 'success',
  error: 'error',
  info: 'surface-variant',
  warning: 'warning',
}

const toneIcon: Record<NotifyTone, string> = {
  success: 'mdi-check-circle-outline',
  error: 'mdi-alert-circle-outline',
  info: 'mdi-information-outline',
  warning: 'mdi-alert-outline',
}

function close() {
  if (current.value) dismissNotification(current.value.id)
}

async function runAction() {
  const item = current.value
  if (!item?.action) return
  close()
  await item.action.run()
}
</script>

<style scoped>
.app-toaster__body {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: var(--font-size-body);
  line-height: 1.4;
}
</style>
