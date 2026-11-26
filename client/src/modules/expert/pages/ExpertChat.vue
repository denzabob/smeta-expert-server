<template>
  <div class="expert-chat">
    <section class="expert-chat__main">
      <header class="expert-chat__toolbar">
        <v-menu location="bottom start">
          <template #activator="{ props: menuProps }">
            <v-btn v-bind="menuProps" variant="text" append-icon="mdi-chevron-down" class="expert-chat__conversation">
              {{ conversation?.title || 'Новый чат' }}
            </v-btn>
          </template>
          <v-list density="compact" min-width="240">
            <v-list-subheader>Чаты проекта</v-list-subheader>
            <v-list-item
              v-for="item in conversationList"
              :key="item.id"
              :class="{ 'expert-chat__conversation-item--active': item.id === conversationId }"
              prepend-icon="mdi-message-text-outline"
              @click="selectConversation(item.id)"
            >
              <template #title><span class="expert-chat__conversation-title" :title="item.title">{{ item.title }}</span></template>
              <template #append>
                <span class="expert-chat__conversation-menu-wrap" @click.stop>
                  <v-menu location="end top">
                    <template #activator="{ props: menuProps }">
                      <v-btn
                        v-bind="menuProps"
                        icon="mdi-dots-horizontal"
                        size="small"
                        variant="text"
                        class="expert-chat__conversation-menu"
                        :aria-label="`Действия чата ${item.title}`"
                        @click.stop
                      />
                    </template>
                    <v-list density="compact" min-width="180">
                      <v-list-item title="Переименовать" @click.stop="openRenameConversation(item)" />
                      <v-divider />
                      <v-list-item title="Удалить" class="text-error" @click.stop="openDeleteConversation(item)" />
                    </v-list>
                  </v-menu>
                </span>
              </template>
            </v-list-item>
            <v-divider />
            <v-list-item title="Новый чат" prepend-icon="mdi-plus" @click="openNewConversation" />
          </v-list>
        </v-menu>
        <div class="expert-chat__toolbar-actions">
          <v-tooltip v-if="projectMode === 'demo'" text="Контекст проекта">
            <template #activator="{ props: tooltipProps }">
              <v-btn v-bind="tooltipProps" icon="mdi-dock-right" size="small" :variant="contextOpen ? 'tonal' : 'text'" aria-label="Контекст проекта" @click="contextOpen = !contextOpen" />
            </template>
          </v-tooltip>
        </div>
      </header>

      <v-progress-linear v-if="loading" indeterminate color="primary" />
      <v-alert v-if="errorMessage" type="error" variant="tonal" density="compact" class="ma-3">
        <span>{{ errorMessage }}</span>
        <template #append><v-btn size="small" variant="text" @click="retryHistory">Повторить</v-btn></template>
      </v-alert>

      <div class="expert-chat__messages-wrap">
        <div ref="messageArea" class="expert-chat__messages" tabindex="0" @scroll.passive="updateScrollPosition" @wheel.passive="markUserScrollIntent" @touchmove.passive="markUserScrollIntent" @pointerdown="markPointerScrollIntent" @keydown="markKeyboardScrollIntent">
          <div v-if="!loading && !messages.length" class="expert-chat__empty">
            <div class="expert-chat__empty-icon"><v-icon :icon="projectMode === 'demo' ? 'mdi-prism' : 'mdi-message-text-outline'" size="30" /></div>
            <h1>{{ projectMode === 'demo' ? 'Чем помочь в этом исследовании?' : conversationId ? 'Экспертный чат' : 'Начните новый чат' }}</h1>
            <p>{{ projectMode === 'demo' ? 'Prism AI работает с демонстрационным контекстом проекта.' : conversationId ? 'Начните рабочий диалог — сообщения сохранятся в истории проекта.' : 'Создайте чат, чтобы начать рабочий диалог.' }}</p>
            <v-btn v-if="projectMode === 'real' && !conversationId" color="primary" @click="openNewConversation">Начните новый чат</v-btn>
            <div v-if="projectMode === 'demo'" class="expert-chat__quick-actions">
              <button v-for="action in project.quickActions" :key="action" type="button" @click="sendMessage(action)">
                <v-icon icon="mdi-arrow-up-right" size="17" /><span>{{ action }}</span>
              </button>
            </div>
          </div>
          <ExpertChatMessage
            v-for="message in messages"
            v-else
            :key="message.id"
            :message="message"
            :allow-continue="Boolean(continuableAssistantIds[message.id]) || message.generationStatus === 'stopped' || message.generationStatus === 'interrupted'"
            :image-previews="transfers.thumbnailPreviews.value"
            :timeline-runs="timelineRunsFor(message.id)"
            :retry-disabled="streamActive"
            :feedback-enabled="projectMode === 'real'"
            @action="notify"
            @open-source="contextOpen = true"
            @open-material="openMessageMaterial"
            @retry="retryMessage"
            @continue="continueMessage"
            @feedback-updated="updateMessageFeedback"
          />
        </div>
        <v-btn v-if="showScrollToBottom" class="expert-chat__new-messages" color="surface" variant="flat" size="small" append-icon="mdi-arrow-down" aria-label="Показать новые сообщения" @click="scrollToLatest('smooth')">Новые сообщения</v-btn>
      </div>

      <div v-if="projectMode === 'real' && conversationId" class="expert-chat__context">
        <v-menu :close-on-content-click="false" location="top start">
          <template #activator="{ props: menuProps }"><v-btn v-bind="menuProps" size="small" variant="text" prepend-icon="mdi-folder-multiple-outline">Контекст: {{ activeMaterials.length }} {{ activeMaterialCountLabel }}</v-btn></template>
          <v-card min-width="280" max-width="420">
            <v-card-title class="text-subtitle-2">Контекст исследования</v-card-title>
            <v-card-text v-if="activeMaterials.length" class="expert-chat__context-list">
              <div v-for="material in activeMaterials" :key="material.id" class="expert-chat__context-item">
                <v-icon icon="mdi-check" size="16" />
                <span :title="material.name">{{ material.name }}</span>
                <v-btn icon="mdi-close" size="x-small" variant="text" :aria-label="`Убрать ${material.name} из контекста`" :disabled="contextSaving" @click="removeActiveMaterial(material.id)" />
              </div>
            </v-card-text>
            <v-card-text v-else class="text-caption">Добавьте материалы для следующих вопросов в этом чате.</v-card-text>
            <v-card-actions><v-btn size="small" variant="text" :disabled="contextSaving" @click="openContextLibrary">Добавить из библиотеки</v-btn><v-spacer /><v-btn size="small" variant="text" :disabled="contextSaving || !activeMaterials.length" @click="saveActiveMaterials([])">Очистить</v-btn></v-card-actions>
          </v-card>
        </v-menu>
      </div>
      <ExpertChatComposer
        :context-chips="projectMode === 'demo' ? contextChips : []"
        :persistence-only="projectMode === 'real'"
        :allow-whole-project-context="projectMode === 'demo'"
        :allow-file-upload="projectMode === 'real'"
        :upload-items="composerUploadItems"
        :material-contexts="composerMaterialContexts"
        :image-previews="composerImagePreviews"
        :send-blocked-reason="composerSendBlockedReason"
        :mode="expertMode"
        :busy="streamActive"
        @send="sendMessage"
        @stop="stopStream"
        @attachment="handleAttachment"
        @attach-files="attachComposerFiles"
        @retry-upload="retryComposerUpload"
        @confirm-duplicate-upload="confirmDuplicateComposerUpload"
        @remove-upload="removeFailedComposerUpload"
        @remove-material-context="removeComposerMaterialContext"
        @remove-context="removeContext"
        @select-whole-project="selectWholeProject"
        @mode-change="setExpertMode"
      />
    </section>

    <ExpertContextPanel v-if="projectMode === 'demo' && contextOpen && !mdAndDown" :project="project" @close="contextOpen = false" @action="notify" />
    <v-navigation-drawer v-if="projectMode === 'demo' && mdAndDown" v-model="contextOpen" temporary location="right" width="360">
      <ExpertContextPanel :project="project" @close="contextOpen = false" @action="notify" />
    </v-navigation-drawer>

    <v-dialog v-model="newConversationOpen" max-width="460">
      <v-card>
        <v-card-title>Новый чат</v-card-title>
        <v-card-text>
          <v-text-field v-model="newConversationTitle" label="Название" variant="outlined" autofocus @keydown.enter.prevent="createConversation" />
          <v-alert v-if="conversationError" type="error" variant="tonal" density="compact">{{ conversationError }}</v-alert>
        </v-card-text>
        <v-card-actions><v-spacer /><v-btn :disabled="creatingConversation" @click="newConversationOpen = false">Отмена</v-btn><v-btn color="primary" :loading="creatingConversation" @click="createConversation">Создать</v-btn></v-card-actions>
      </v-card>
    </v-dialog>

    <v-dialog v-model="renameConversationOpen" max-width="460">
      <v-card v-if="conversationToRename">
        <v-card-title>Переименовать чат</v-card-title>
        <v-card-text>
          <v-text-field v-model="renameConversationTitle" label="Название" variant="outlined" autofocus @keydown.enter.prevent="renameConversation" />
          <v-alert v-if="renameError" type="error" variant="tonal" density="compact">{{ renameError }}</v-alert>
        </v-card-text>
        <v-card-actions><v-spacer /><v-btn :disabled="renamingConversation" @click="renameConversationOpen = false">Отмена</v-btn><v-btn color="primary" :loading="renamingConversation" :disabled="renamingConversation" @click="renameConversation">Сохранить</v-btn></v-card-actions>
      </v-card>
    </v-dialog>

    <v-dialog v-model="deleteConversationOpen" max-width="460">
      <v-card v-if="conversationToDelete">
        <v-card-title>Удалить чат «{{ conversationToDelete.title }}»?</v-card-title>
        <v-card-text>История сообщений этого чата будет удалена. Материалы библиотеки проекта удалены не будут.</v-card-text>
        <v-alert v-if="deleteError" type="error" variant="tonal" density="compact" class="mx-4 mb-2">{{ deleteError }}</v-alert>
        <v-card-actions><v-spacer /><v-btn :disabled="deletingConversation" @click="deleteConversationOpen = false">Отмена</v-btn><v-btn color="error" :loading="deletingConversation" :disabled="deletingConversation" @click="deleteConversation">Удалить</v-btn></v-card-actions>
      </v-card>
    </v-dialog>

    <v-dialog v-model="libraryOpen" max-width="760" scrollable>
      <v-card v-if="libraryLoading"><v-card-title>Библиотека проекта</v-card-title><v-card-text><v-progress-linear indeterminate /></v-card-text></v-card>
      <ExpertProjectLibraryPicker
        v-else-if="libraryOpen"
        :materials="project.materials"
        :initially-selected="libraryForContext ? activeMaterials.map((item) => item.id) : composerMaterialContexts.map((context) => context.id)"
        :selection-limits="materialSelectionLimits"
        :thumbnails="transfers.thumbnailPreviews.value"
        @thumbnail-needed="transfers.loadImageThumbnail($event)"
        @thumbnail-error="transfers.markThumbnailError($event.id)"
        @cancel="libraryOpen = false"
        @confirm="confirmLibrarySelection"
      />
    </v-dialog>
    <ExpertMaterialDrawer v-if="materialDrawerOpen" v-model="materialDrawerOpen" :material="selectedMaterial" :project-materials="project.materials" :volumes="projectVolumes" :project-mode="projectMode" :image-preview="selectedMaterial ? transfers.imagePreviews.value[selectedMaterial.id] : undefined" :downloading="selectedMaterial ? transfers.isDownloading(selectedMaterial.id) : false" @action="handleMaterialAction" @receipt-saved="receiptSaved" @volume-changed="volumeChanged" @processing-updated="processingUpdated" />

    <v-snackbar v-model="snackbarOpen" :timeout="2600">{{ snackbarText }}</v-snackbar>
  </div>
</template>

<script setup lang="ts">
import { computed, getCurrentInstance, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useDisplay } from 'vuetify'
import type { Pinia } from 'pinia'
import { useAuthStore } from '@/stores/auth'
import ExpertChatComposer from '../components/chat/ExpertChatComposer.vue'
import ExpertChatMessage from '../components/chat/ExpertChatMessage.vue'
import ExpertProjectLibraryPicker from '../components/chat/ExpertProjectLibraryPicker.vue'
import ExpertMaterialDrawer from '../components/materials/ExpertMaterialDrawer.vue'
import ExpertContextPanel from '../components/chat/ExpertContextPanel.vue'
import { createWholeProjectContext, removeChatContext, selectWholeProjectChatContext, type ExpertChatContextChip } from '../chatContext'
import { addExpertMessageMaterialContext, getExpertChatAttachmentSendBlockReason, mergeExpertMessageMaterialContexts, snapshotExpertMessageMaterialContext } from '../chatAttachments'
import { normalizeExpertChatDraft } from '../chatComposer'
import { shouldUseLegacyExpertChatFallback } from '../chatStreamingFallback'
import { appendUniqueExpertMessage, createOptimisticUserMessage, ensurePendingExpertAssistantMessage, replaceOptimisticExpertMessage, setExpertMessageDeliveryState } from '../chatMessageState'
import { isNearExpertChatBottom, nextExpertChatFollowState } from '../chatScroll'
import {
  addExpertTimelineRun,
  appendExpertReasoningSummary,
  applyExpertTimelineActivity,
  finishExpertTimelineRun,
  EXPERT_SIGNIFICANT_WAIT_MS,
  markExpertTimelineSignificant,
  moveExpertTimelineRuns,
  removeExpertTimelineRuns,
  type ExpertReasoningSummaryEvent,
  type ExpertRunActivity,
  type ExpertTimelineRun,
} from '../chatTimeline'
import { useExpertMaterialTransfers } from '../composables/useExpertMaterialTransfers'
import { clearExpertLastConversation, expertLastConversationStorageKey, readExpertLastConversation, readExpertMode, selectInitialExpertConversation, writeExpertLastConversation, writeExpertMode } from '../lastConversation'
import { expertApi, isExpertMaterialContextError, mapExpertApiError } from '../api'
import type { ExpertMaterialSelectionLimits } from '../fileBrowser'
import type { ExpertChatMode, ExpertConversation, ExpertMessage, ExpertMessageFeedback, ExpertMessageMaterialContext, ExpertProject, ExpertProjectMaterial, ExpertProjectMode, ExpertRunDiagnostic, ExpertVolume } from '../types'

const props = defineProps<{ project: ExpertProject; projectMode: ExpertProjectMode }>()
const { mdAndDown } = useDisplay()
const activePinia = getCurrentInstance()?.appContext.config.globalProperties.$pinia as Pinia | undefined
const authStore = activePinia ? useAuthStore(activePinia) : null
const conversationId = ref('')
const conversationList = ref<ExpertConversation[]>(props.project.conversations)
const messagesByConversation = ref<Record<string, ExpertMessage[]>>({})
const pendingMessages = ref<ExpertMessage[]>([])
const contextOpen = ref(props.projectMode === 'demo' && !mdAndDown.value)
const contextChips = ref<ExpertChatContextChip[]>(createWholeProjectContext())
const loading = ref(false)
const errorMessage = ref('')
const newConversationOpen = ref(false)
const newConversationTitle = ref('Общий анализ')
const creatingConversation = ref(false)
const conversationError = ref('')
const renameConversationOpen = ref(false)
const conversationToRename = ref<ExpertConversation | null>(null)
const renameConversationTitle = ref('')
const renamingConversation = ref(false)
const renameError = ref('')
const deleteConversationOpen = ref(false)
const conversationToDelete = ref<ExpertConversation | null>(null)
const deletingConversation = ref(false)
const deleteError = ref('')
const snackbarOpen = ref(false)
const snackbarText = ref('')
const messageArea = ref<HTMLElement | null>(null)
const showScrollToBottom = ref(false)
const followActiveResponse = ref(true)
let userScrollIntentUntil = 0
let followFrame = 0
const transfers = useExpertMaterialTransfers()
const composerMaterialContexts = ref<ExpertMessageMaterialContext[]>([])
const libraryOpen = ref(false)
const libraryForContext = ref(false)
const libraryLoading = ref(false)
const materialSelectionLimits = ref<ExpertMaterialSelectionLimits>({ maxMaterials: 0, maxImages: 0 })
const activeMaterials = ref<Array<{ id: string; name: string; mime_type: string }>>([])
const activeMaterialCountLabel = computed(() => {
  const count = activeMaterials.value.length
  return count % 10 === 1 && count % 100 !== 11 ? 'материал' : count % 10 >= 2 && count % 10 <= 4 && (count % 100 < 12 || count % 100 > 14) ? 'материала' : 'материалов'
})
const contextSaving = ref(false)
const materialDrawerOpen = ref(false)
const selectedMaterial = ref<ExpertProjectMaterial | null>(null)
const projectVolumes = ref<ExpertVolume[]>([])
const composerUploadItems = computed(() => transfers.uploads.value)
const composerImagePreviews = computed(() => transfers.imagePreviews.value)
const composerSendBlockedReason = computed(() => getExpertChatAttachmentSendBlockReason(
  composerUploadItems.value,
  composerMaterialContexts.value,
))
const generationState = ref<'idle' | 'starting' | 'streaming' | 'stopping' | 'completed' | 'stopped' | 'interrupted' | 'error'>('idle')
const activeRunId = ref<string | null>(null)
const activeAbort = ref<AbortController | null>(null)
const continuableAssistantIds = ref<Record<string, true>>({})
const timelineByAssistant = ref<Record<string, ExpertTimelineRun[]>>({})
const significantWaitTimers = new Map<string, ReturnType<typeof setTimeout>>()
const streamActive = computed(() => ['starting', 'streaming', 'stopping'].includes(generationState.value))
let conversationsSequence = 0
let messagesSequence = 0
let conversationCreationPromise: Promise<string> | null = null
let conversationsLoadPromise: Promise<void> | null = null

function resetTransientGenerationState() {
  generationState.value = 'idle'
  activeRunId.value = null
  activeAbort.value = null
  clearAllSignificantWaits()
}

const conversation = computed(() => conversationList.value.find((item) => item.id === conversationId.value))
const lastConversationStorageKey = computed(() => {
  const userId = authStore?.user?.id
  return userId === undefined || userId === null || props.projectMode !== 'real'
    ? null
    : expertLastConversationStorageKey(userId, props.project.id)
})
const expertModeStorageKey = computed(() => {
  const userId = authStore?.user?.id
  return userId === undefined || userId === null ? 'expert-chat-mode' : `expert-chat-mode:${userId}`
})
const expertMode = ref<ExpertChatMode>(readExpertMode(window.localStorage, expertModeStorageKey.value))

function setExpertMode(mode: ExpertChatMode): void {
  expertMode.value = mode === 'fast' || mode === 'deep' ? mode : 'auto'
  writeExpertMode(window.localStorage, expertModeStorageKey.value, expertMode.value)
}
const messages = computed(() => conversationId.value
  ? messagesByConversation.value[conversationId.value] ?? conversation.value?.messages ?? []
  : pendingMessages.value)

function appendMessages(newMessages: ExpertMessage[]) {
  const id = conversationId.value
  if (!id) {
    pendingMessages.value = [...pendingMessages.value, ...newMessages]
    return
  }
  messagesByConversation.value = {
    ...messagesByConversation.value,
    [id]: [...(messagesByConversation.value[id] ?? conversation.value?.messages ?? []), ...newMessages],
  }
}

function ensurePendingAssistantMessage(targetConversationId: string | null, assistantId: string) {
  const createdAt = new Date().toISOString()
  pendingMessages.value = ensurePendingExpertAssistantMessage(pendingMessages.value, assistantId, createdAt)
  if (!targetConversationId) return
  const currentMessages = messagesByConversation.value[targetConversationId] ?? conversation.value?.messages ?? []
  messagesByConversation.value = {
    ...messagesByConversation.value,
    [targetConversationId]: ensurePendingExpertAssistantMessage(currentMessages, assistantId, createdAt),
  }
}

function updateMessageDelivery(messageId: string, deliveryState: NonNullable<ExpertMessage['deliveryState']>, deliveryError?: string) {
  pendingMessages.value = setExpertMessageDeliveryState(pendingMessages.value, messageId, deliveryState, deliveryError)
  messagesByConversation.value = Object.fromEntries(Object.entries(messagesByConversation.value).map(([id, items]) => [
    id,
    setExpertMessageDeliveryState(items, messageId, deliveryState, deliveryError),
  ]))
}

function updateMessageDiagnostic(messageId: string, diagnostic?: ExpertRunDiagnostic) {
  const update = (items: ExpertMessage[]) => items.map((message) => message.id === messageId ? { ...message, diagnostic } : message)
  pendingMessages.value = update(pendingMessages.value)
  messagesByConversation.value = Object.fromEntries(Object.entries(messagesByConversation.value).map(([id, items]) => [id, update(items)]))
}

function updateMessageFeedback(messageId: string, feedback: ExpertMessageFeedback | null) {
  const update = (items: ExpertMessage[]) => items.map((message) => message.id === messageId ? { ...message, feedback } : message)
  pendingMessages.value = update(pendingMessages.value)
  messagesByConversation.value = Object.fromEntries(Object.entries(messagesByConversation.value).map(([id, items]) => [id, update(items)]))
}

function replaceOptimisticMessage(optimisticId: string, savedMessage: ExpertMessage) {
  const optimistic = findMessage(optimisticId)
  const savedWithRuntime: ExpertMessage = {
    ...savedMessage,
    ...(savedMessage.role === 'user' ? { deliveryState: 'sent' as const } : {}),
    ...(optimistic?.clientMessageId ? { clientMessageId: optimistic.clientMessageId } : {}),
    ...(optimistic?.runtimeMaterialContext ? { runtimeMaterialContext: optimistic.runtimeMaterialContext } : {}),
  }
  if (savedMessage.role === 'user') {
    for (const attachment of savedMessage.attachments ?? []) {
      if (attachment.available && attachment.kind === 'image') void transfers.loadImageThumbnail({ id: attachment.id, kind: 'image' })
    }
  }
  pendingMessages.value = replaceOptimisticExpertMessage(pendingMessages.value, optimisticId, savedWithRuntime)
  messagesByConversation.value = Object.fromEntries(Object.entries(messagesByConversation.value).map(([id, items]) => [
    id, replaceOptimisticExpertMessage(items, optimisticId, savedWithRuntime),
  ]))
}

function replaceSavedMessage(messageId: string, savedMessage: ExpertMessage) {
  const replace = (items: ExpertMessage[]) => items.map((message) => message.id === messageId ? { ...savedMessage, deliveryState: 'sent' as const } : message)
  pendingMessages.value = replace(pendingMessages.value)
  messagesByConversation.value = Object.fromEntries(Object.entries(messagesByConversation.value).map(([id, items]) => [id, replace(items)]))
}

function appendServerAssistantMessage(targetConversationId: string, assistantMessage: ExpertMessage) {
  messagesByConversation.value = {
    ...messagesByConversation.value,
    [targetConversationId]: appendUniqueExpertMessage(
      messagesByConversation.value[targetConversationId] ?? [],
      assistantMessage,
    ),
  }
}

function updateMessageText(messageId: string, append: string) {
  const update = (items: ExpertMessage[]) => items.map((item) => item.id === messageId ? { ...item, text: item.text + append } : item)
  pendingMessages.value = update(pendingMessages.value)
  messagesByConversation.value = Object.fromEntries(Object.entries(messagesByConversation.value).map(([id, items]) => [id, update(items)]))
}

function removeMessage(messageId: string) {
  pendingMessages.value = pendingMessages.value.filter((message) => message.id !== messageId)
  messagesByConversation.value = Object.fromEntries(Object.entries(messagesByConversation.value).map(([id, items]) => [
    id, items.filter((message) => message.id !== messageId),
  ]))
}

function timelineRunsFor(assistantId: string): ExpertTimelineRun[] {
  return timelineByAssistant.value[assistantId] ?? []
}

function beginTimelineRun(assistantId: string, runId: string, materialCount = 0) {
  timelineByAssistant.value = {
    ...timelineByAssistant.value,
    [assistantId]: materialCount > 1
      ? markExpertTimelineSignificant(addExpertTimelineRun(timelineRunsFor(assistantId), runId), runId)
      : addExpertTimelineRun(timelineRunsFor(assistantId), runId),
  }
  significantWaitTimers.set(runId, setTimeout(() => {
    significantWaitTimers.delete(runId)
    markTimelineSignificant(assistantId, runId)
  }, EXPERT_SIGNIFICANT_WAIT_MS))
}

function markTimelineSignificant(assistantId: string, runId: string) {
  timelineByAssistant.value = {
    ...timelineByAssistant.value,
    [assistantId]: markExpertTimelineSignificant(timelineRunsFor(assistantId), runId),
  }
}

function clearSignificantWait(runId: string) {
  const timer = significantWaitTimers.get(runId)
  if (timer !== undefined) clearTimeout(timer)
  significantWaitTimers.delete(runId)
}

function clearAllSignificantWaits() {
  for (const runId of [...significantWaitTimers.keys()]) clearSignificantWait(runId)
}

function applyTimelineActivity(assistantId: string, activity: ExpertRunActivity) {
  if (activity.code.startsWith('pdf.ocr.') || activity.code.startsWith('pdf.text.') || activity.code.startsWith('pdf.text_cache.') || activity.code.startsWith('tool.') || activity.code.startsWith('web.')) {
    markTimelineSignificant(assistantId, activity.runId)
  }
  timelineByAssistant.value = {
    ...timelineByAssistant.value,
    [assistantId]: applyExpertTimelineActivity(timelineRunsFor(assistantId), activity),
  }
}

function appendTimelineSummary(assistantId: string, summary: ExpertReasoningSummaryEvent) {
  timelineByAssistant.value = {
    ...timelineByAssistant.value,
    [assistantId]: appendExpertReasoningSummary(timelineRunsFor(assistantId), summary),
  }
}

function finishTimelineRun(assistantId: string, runId: string, terminal: 'completed' | 'cancelled' | 'interrupted') {
  clearSignificantWait(runId)
  timelineByAssistant.value = {
    ...timelineByAssistant.value,
    [assistantId]: finishExpertTimelineRun(timelineRunsFor(assistantId), runId, terminal),
  }
}

function moveTimelineRun(fromAssistantId: string, toAssistantId: string) {
  timelineByAssistant.value = moveExpertTimelineRuns(timelineByAssistant.value, fromAssistantId, toAssistantId)
}

function discardTimelineRun(assistantId: string) {
  timelineByAssistant.value = removeExpertTimelineRuns(timelineByAssistant.value, assistantId)
}

function findMessage(messageId: string): ExpertMessage | undefined {
  return pendingMessages.value.find((message) => message.id === messageId)
    ?? Object.values(messagesByConversation.value).flat().find((message) => message.id === messageId)
}

function attachConversation(created: ExpertConversation) {
  if (!conversationList.value.some((item) => item.id === created.id)) {
    conversationList.value = [...conversationList.value, created]
    props.project.conversations = conversationList.value
    props.project.counts && (props.project.counts.conversations = conversationList.value.length)
  }
  const queued = pendingMessages.value
  messagesByConversation.value = {
    ...messagesByConversation.value,
    [created.id]: [...queued, ...(messagesByConversation.value[created.id] ?? [])],
  }
  pendingMessages.value = []
  conversationId.value = created.id
}

async function ensureConversation(): Promise<string> {
  if (conversationId.value) return conversationId.value
  if (conversationsLoadPromise) {
    await conversationsLoadPromise
    if (conversationId.value) return conversationId.value
  }
  if (!conversationCreationPromise) {
    conversationCreationPromise = expertApi.createConversation(props.project.id, 'Общий анализ')
      .then((created) => {
        attachConversation(created)
        return created.id
      })
      .finally(() => { conversationCreationPromise = null })
  }
  return conversationCreationPromise
}

async function loadConversations() {
  const sequence = ++conversationsSequence
  const targetProject = props.project
  conversationList.value = targetProject.conversations
  messagesByConversation.value = {}
  pendingMessages.value = []
  timelineByAssistant.value = {}
  errorMessage.value = ''
  if (props.projectMode === 'demo') {
    conversationList.value = props.project.conversations
    conversationId.value = conversationList.value[0]?.id ?? ''
    await scrollToLatest('auto')
    return
  }
  loading.value = true
  try {
    const loaded = await expertApi.listConversations(targetProject.id)
    if (sequence !== conversationsSequence) return
    conversationList.value = loaded
    targetProject.conversations = loaded
    targetProject.counts && (targetProject.counts.conversations = loaded.length)
    const storageKey = lastConversationStorageKey.value
    const lastOpenedId = storageKey ? readExpertLastConversation(window.localStorage, storageKey) : null
    conversationId.value = selectInitialExpertConversation(loaded, lastOpenedId)
  } catch (error) {
    if (sequence === conversationsSequence) errorMessage.value = mapExpertApiError(error).message
  } finally {
    if (sequence === conversationsSequence) loading.value = false
  }
}

async function loadMessages(id: string, force = false) {
  if (props.projectMode === 'demo' || !id || (!force && Object.prototype.hasOwnProperty.call(messagesByConversation.value, id))) return
  const sequence = ++messagesSequence
  loading.value = true
  errorMessage.value = ''
  try {
    const loaded = await expertApi.listMessages(id)
    if (sequence !== messagesSequence) return
    const repliedTo = new Set(loaded.filter((message) => message.role === 'assistant').map((message) => message.metadata?.in_reply_to).filter((value): value is string => typeof value === 'string'))
    const history = loaded.map((message) => message.role === 'user' && !repliedTo.has(message.id)
      ? { ...message, deliveryState: 'error' as const, deliveryError: 'Ответ не получен. Можно повторить запрос.' }
      : message)
    messagesByConversation.value = { ...messagesByConversation.value, [id]: history }
    for (const message of history) {
      for (const attachment of message.attachments ?? []) {
        if (attachment.available && attachment.kind === 'image') void transfers.loadImageThumbnail({ id: attachment.id, kind: 'image' })
      }
    }
    await scrollToLatest('auto')
  } catch (error) {
    if (sequence === messagesSequence) errorMessage.value = mapExpertApiError(error).message
  } finally {
    if (sequence === messagesSequence) loading.value = false
  }
}

async function retryHistory() {
  errorMessage.value = ''
  if (conversationId.value) {
    await loadMessages(conversationId.value, true)
    return
  }
  await requestConversations()
}

function requestConversations(): Promise<void> {
  const request = loadConversations()
  conversationsLoadPromise = request
  void request.finally(() => {
    if (conversationsLoadPromise === request) conversationsLoadPromise = null
  })
  return request
}

function openNewConversation() {
  if (props.projectMode === 'demo') {
    notify('Новый чат в демо-режиме')
    return
  }
  conversationError.value = ''
  newConversationTitle.value = 'Общий анализ'
  newConversationOpen.value = true
}

async function createConversation() {
  const title = newConversationTitle.value.trim()
  if (!title) {
    conversationError.value = 'Укажите название чата.'
    return
  }
  creatingConversation.value = true
  conversationError.value = ''
  try {
    const created = await expertApi.createConversation(props.project.id, title)
    attachConversation(created)
    newConversationOpen.value = false
    await scrollToLatest('auto')
  } catch (error) {
    conversationError.value = mapExpertApiError(error).message
  } finally {
    creatingConversation.value = false
  }
}

function selectConversation(id: string) {
  if (id !== conversationId.value) conversationId.value = id
}

function openRenameConversation(target: ExpertConversation) {
  conversationToRename.value = target
  renameConversationTitle.value = target.title
  renameError.value = ''
  renameConversationOpen.value = true
}

async function renameConversation() {
  const target = conversationToRename.value
  const title = renameConversationTitle.value.trim()
  if (!target) return
  if (!title) {
    renameError.value = 'Укажите название чата.'
    return
  }
  renamingConversation.value = true
  renameError.value = ''
  try {
    const updated = await expertApi.updateConversation(target.id, title)
    const index = conversationList.value.findIndex((item) => item.id === target.id)
    if (index !== -1) {
      conversationList.value = conversationList.value.map((item, itemIndex) => itemIndex === index ? { ...item, ...updated } : item)
      props.project.conversations = conversationList.value
    }
    renameConversationOpen.value = false
    conversationToRename.value = null
  } catch (error) {
    renameError.value = mapExpertApiError(error).message
  } finally {
    renamingConversation.value = false
  }
}

function openDeleteConversation(target: ExpertConversation) {
  conversationToDelete.value = target
  deleteError.value = ''
  deleteConversationOpen.value = true
}

function removeConversationState(id: string) {
  const removedAssistantIds = new Set(
    (messagesByConversation.value[id] ?? [])
      .filter((message) => message.role === 'assistant')
      .map((message) => message.id),
  )
  for (const assistantId of removedAssistantIds) {
    for (const run of timelineByAssistant.value[assistantId] ?? []) {
      clearSignificantWait(run.runId)
    }
  }
  const { [id]: removedMessages, ...remainingMessages } = messagesByConversation.value
  void removedMessages
  messagesByConversation.value = remainingMessages
  timelineByAssistant.value = Object.fromEntries(
    Object.entries(timelineByAssistant.value).filter(([assistantId]) => !removedAssistantIds.has(assistantId)),
  )
  continuableAssistantIds.value = Object.fromEntries(
    Object.entries(continuableAssistantIds.value).filter(([assistantId]) => !removedAssistantIds.has(assistantId)),
  )
  if (id === conversationId.value) {
    activeMaterials.value = []
    pendingMessages.value = []
  }
}

function rememberDeletedConversationReplacement(deletedId: string, nextId: string) {
  const storageKey = lastConversationStorageKey.value
  if (!storageKey || readExpertLastConversation(window.localStorage, storageKey) !== deletedId) return
  if (nextId) writeExpertLastConversation(window.localStorage, storageKey, nextId)
  else clearExpertLastConversation(window.localStorage, storageKey)
}

async function deleteConversation() {
  const target = conversationToDelete.value
  if (!target || deletingConversation.value) return
  deletingConversation.value = true
  deleteError.value = ''
  try {
    await expertApi.deleteConversation(target.id)
    const wasActive = target.id === conversationId.value
    conversationList.value = conversationList.value.filter((item) => item.id !== target.id)
    props.project.conversations = conversationList.value
    props.project.counts && (props.project.counts.conversations = conversationList.value.length)
    removeConversationState(target.id)
    if (wasActive) {
      activeAbort.value?.abort()
      resetTransientGenerationState()
      const nextId = conversationList.value[0]?.id ?? ''
      rememberDeletedConversationReplacement(target.id, nextId)
      conversationId.value = nextId
    } else {
      rememberDeletedConversationReplacement(target.id, conversationId.value)
    }
    deleteConversationOpen.value = false
    conversationToDelete.value = null
  } catch (error) {
    deleteError.value = mapExpertApiError(error).message
  } finally {
    deletingConversation.value = false
  }
}

function restoreMessageMaterialContext(message: ExpertMessage) {
  if (!message.runtimeMaterialContext) return
  composerMaterialContexts.value = mergeExpertMessageMaterialContexts(
    composerMaterialContexts.value,
    message.runtimeMaterialContext,
  )
}

async function persistMessage(message: ExpertMessage) {
  if (!message.clientMessageId) {
    updateMessageDelivery(message.id, 'error', 'Не удалось подготовить идентификатор сообщения для повторной отправки.')
    return
  }

  let persistedUserId = message.id
  const localAssistantId = `local-pending-${message.id}`
  ensurePendingAssistantMessage(conversationId.value || null, localAssistantId)
  generationState.value = 'starting'
  activeAbort.value = new AbortController()
  try {
    const targetConversationId = await ensureConversation()
    ensurePendingAssistantMessage(targetConversationId, localAssistantId)
    const materialIds = message.attachments?.map((attachment) => attachment.id)
      ?? message.runtimeMaterialContext?.map((context) => context.id)
      ?? []
    const requestedMode: ExpertChatMode = message.metadata?.requested_mode === 'fast' || message.metadata?.requested_mode === 'deep'
      ? message.metadata.requested_mode
      : 'auto'
    let lastSeq = 0
    let fallbackToLegacy = false
    try {
      await expertApi.streamMessage(targetConversationId, message.text, message.clientMessageId, materialIds, {
        onRun: (runId, userMessage) => {
          activeRunId.value = runId
          generationState.value = 'streaming'
          replaceOptimisticMessage(message.id, userMessage)
          persistedUserId = userMessage.id
          beginTimelineRun(localAssistantId, runId, materialIds.length)
          void loadActiveContext(targetConversationId)
        },
        onDelta: (runId, seq, text) => {
          if (runId !== activeRunId.value || seq <= lastSeq) return
          lastSeq = seq
          clearSignificantWait(runId)
          updateMessageText(localAssistantId, text)
          if (targetConversationId === conversationId.value) scheduleActiveResponseFollow()
        },
        onActivity: (activity) => {
          if (activity.runId === activeRunId.value && localAssistantId) { applyTimelineActivity(localAssistantId, activity); scheduleActiveResponseFollow() }
        },
        onReasoningSummary: (summary) => {
          if (summary.runId === activeRunId.value && localAssistantId) { appendTimelineSummary(localAssistantId, summary); scheduleActiveResponseFollow() }
        },
        onDone: (assistantMessage) => {
          generationState.value = 'completed'
          if (assistantMessage && localAssistantId) {
            replaceOptimisticMessage(localAssistantId, assistantMessage)
            moveTimelineRun(localAssistantId, assistantMessage.id)
            finishTimelineRun(assistantMessage.id, activeRunId.value ?? '', 'completed')
          } else if (assistantMessage) {
            appendServerAssistantMessage(targetConversationId, assistantMessage)
          } else if (localAssistantId) {
            finishTimelineRun(localAssistantId, activeRunId.value ?? '', 'completed')
            removeMessage(localAssistantId)
            discardTimelineRun(localAssistantId)
          }
          if (assistantMessage) delete continuableAssistantIds.value[assistantMessage.id]
        },
        onCancelled: (assistantMessage) => {
          generationState.value = 'stopped'
          if (assistantMessage && localAssistantId) {
            replaceOptimisticMessage(localAssistantId, assistantMessage)
            moveTimelineRun(localAssistantId, assistantMessage.id)
            finishTimelineRun(assistantMessage.id, activeRunId.value ?? '', 'cancelled')
          } else if (assistantMessage) {
            appendServerAssistantMessage(targetConversationId, assistantMessage)
          } else if (localAssistantId) {
            finishTimelineRun(localAssistantId, activeRunId.value ?? '', 'cancelled')
            removeMessage(localAssistantId)
            discardTimelineRun(localAssistantId)
          }
          if (assistantMessage) continuableAssistantIds.value = { ...continuableAssistantIds.value, [assistantMessage.id]: true }
        },
        onError: (mapped, assistantMessage) => {
          const useLegacyFallback = shouldUseLegacyExpertChatFallback(mapped.code, assistantMessage)
          generationState.value = useLegacyFallback ? 'starting' : 'interrupted'
          if (assistantMessage && localAssistantId) {
            replaceOptimisticMessage(localAssistantId, assistantMessage)
            moveTimelineRun(localAssistantId, assistantMessage.id)
            finishTimelineRun(assistantMessage.id, activeRunId.value ?? '', 'interrupted')
          } else if (assistantMessage) {
            appendServerAssistantMessage(targetConversationId, assistantMessage)
          } else if (localAssistantId && !useLegacyFallback) {
            finishTimelineRun(localAssistantId, activeRunId.value ?? '', 'interrupted')
            removeMessage(localAssistantId)
            discardTimelineRun(localAssistantId)
            if (isExpertMaterialContextError(mapped.code)) restoreMessageMaterialContext(message)
          }
          if (assistantMessage) {
            updateMessageDelivery(assistantMessage.id, 'error', mapped.message)
            updateMessageDiagnostic(assistantMessage.id, mapped.diagnostic)
            continuableAssistantIds.value = { ...continuableAssistantIds.value, [assistantMessage.id]: true }
          } else if (!useLegacyFallback) {
            updateMessageDelivery(persistedUserId, 'error', mapped.message)
            updateMessageDiagnostic(persistedUserId, mapped.diagnostic)
          }
          fallbackToLegacy = useLegacyFallback
        },
      }, activeAbort.value.signal, undefined, requestedMode)
      if (fallbackToLegacy) {
        const reply = await expertApi.sendMessage(targetConversationId, message.text, message.clientMessageId, materialIds, requestedMode)
        void loadActiveContext(targetConversationId)
        replaceSavedMessage(persistedUserId, reply.userMessage)
        replaceOptimisticMessage(localAssistantId, reply.assistantMessage)
        discardTimelineRun(localAssistantId)
        generationState.value = 'completed'
      }
    } catch (error) {
      const mapped = mapExpertApiError(error)
      if (mapped.code === 'streaming_not_supported') {
        const reply = await expertApi.sendMessage(targetConversationId, message.text, message.clientMessageId, materialIds, requestedMode)
        void loadActiveContext(targetConversationId)
        replaceOptimisticMessage(message.id, reply.userMessage)
        replaceOptimisticMessage(localAssistantId, reply.assistantMessage)
        discardTimelineRun(localAssistantId)
        generationState.value = 'completed'
      } else if ((error as DOMException).name !== 'AbortError') {
        throw error
      } else {
        removeMessage(localAssistantId)
        discardTimelineRun(localAssistantId)
        updateMessageDelivery(persistedUserId, 'error', 'Запрос остановлен.')
      }
    } finally {
      if (findMessage(localAssistantId)?.deliveryState === 'sending' && !findMessage(localAssistantId)?.text) {
        removeMessage(localAssistantId)
        discardTimelineRun(localAssistantId)
      }
      resetTransientGenerationState()
    }
  } catch (error) {
    const mapped = mapExpertApiError(error)
    if (isExpertMaterialContextError(mapped.code)) restoreMessageMaterialContext(message)
    const partialAssistant = localAssistantId ? findMessage(localAssistantId) : undefined
    if (partialAssistant?.text && localAssistantId) {
      updateMessageDelivery(localAssistantId, 'error', mapped.message)
      updateMessageDiagnostic(localAssistantId, mapped.diagnostic)
    } else if (localAssistantId) {
      removeMessage(localAssistantId)
      discardTimelineRun(localAssistantId)
    }
    if (!partialAssistant?.text) {
      updateMessageDelivery(persistedUserId, 'error', mapped.message)
      updateMessageDiagnostic(persistedUserId, mapped.diagnostic)
    }
    resetTransientGenerationState()
  }
}

function stopStream() {
  const runId = activeRunId.value
  const targetConversationId = conversationId.value
  if (generationState.value === 'stopping') return
  if (!runId || !targetConversationId) {
    activeAbort.value?.abort()
    generationState.value = 'stopping'
    return
  }
  generationState.value = 'stopping'
  void expertApi.cancelStream(targetConversationId, runId).catch((error) => {
    generationState.value = 'streaming'
    notify(mapExpertApiError(error).message)
  })
}

async function continueMessage(assistantId: string) {
  if (!conversationId.value || streamActive.value) return
  const assistant = findMessage(assistantId)
  if (!assistant) return
  updateMessageDelivery(assistantId, 'sending')
  generationState.value = 'starting'
  activeAbort.value = new AbortController()
  let lastSeq = 0
  let continuationRunId = ''
  try {
    await expertApi.streamMessage(conversationId.value, '', crypto.randomUUID(), [], {
      onRun: (runId) => {
        continuationRunId = runId
        activeRunId.value = runId
        generationState.value = 'streaming'
        beginTimelineRun(assistantId, runId)
      },
      onDelta: (runId, seq, text) => {
        if (runId !== activeRunId.value || seq <= lastSeq) return
        lastSeq = seq
        clearSignificantWait(runId)
        updateMessageText(assistantId, text)
        scheduleActiveResponseFollow()
      },
      onActivity: (activity) => { if (activity.runId === continuationRunId) { applyTimelineActivity(assistantId, activity); scheduleActiveResponseFollow() } },
      onReasoningSummary: (summary) => { if (summary.runId === continuationRunId) { appendTimelineSummary(assistantId, summary); scheduleActiveResponseFollow() } },
      onDone: (saved) => {
        generationState.value = 'completed'
        finishTimelineRun(assistantId, continuationRunId, 'completed')
        if (saved) replaceSavedMessage(assistantId, saved)
        else updateMessageDelivery(assistantId, 'sent')
        const { [assistantId]: removed, ...rest } = continuableAssistantIds.value
        void removed
        continuableAssistantIds.value = rest
      },
      onCancelled: (saved) => {
        generationState.value = 'stopped'
        finishTimelineRun(assistantId, continuationRunId, 'cancelled')
        if (saved) replaceSavedMessage(assistantId, saved)
        else updateMessageDelivery(assistantId, 'sent')
      },
      onError: (mapped, saved) => {
        generationState.value = 'interrupted'
        finishTimelineRun(assistantId, continuationRunId, 'interrupted')
        if (saved) replaceSavedMessage(assistantId, saved)
        updateMessageDelivery(assistantId, 'error', mapped.message)
        updateMessageDiagnostic(assistantId, mapped.diagnostic)
      },
    }, activeAbort.value.signal, assistantId)
  } catch (error) {
    if ((error as DOMException).name !== 'AbortError') {
      const mapped = mapExpertApiError(error)
      updateMessageDelivery(assistantId, 'error', mapped.message)
      updateMessageDiagnostic(assistantId, mapped.diagnostic)
    } else updateMessageDelivery(assistantId, 'sent')
  } finally {
    resetTransientGenerationState()
  }
}

function retryMessage(messageId: string) {
  const message = findMessage(messageId)
  if (!message || message.role !== 'user' || message.deliveryState === 'sending' || message.diagnostic?.retryable === false || streamActive.value) return
  updateMessageDelivery(message.id, 'sending')
  void persistMessage(message)
}

function sendMessage(text: string, accepted: () => void = () => undefined) {
  const normalizedText = normalizeExpertChatDraft(text)
  if (!normalizedText || streamActive.value || (props.projectMode === 'real' && composerSendBlockedReason.value)) return
  followActiveResponse.value = nextExpertChatFollowState(followActiveResponse.value, 'own-message')
  userScrollIntentUntil = 0

  if (props.projectMode === 'demo') {
    const userMessage = { ...createOptimisticUserMessage(normalizedText), deliveryState: 'sent' as const }
    const reply: ExpertMessage = {
      id: `local-demo-${Date.now()}`,
      role: 'assistant',
      text: 'Это демонстрационный ответ. Для рабочего проекта ответ формируется AI.',
      createdAt: new Date().toISOString(),
      deliveryState: 'sent',
    }
    appendMessages([userMessage, reply])
    accepted()
    void scrollToLatest('smooth')
    return
  }

  const optimisticMessage: ExpertMessage = {
    ...createOptimisticUserMessage(normalizedText),
    metadata: { requested_mode: expertMode.value },
    // Keep the pending selection visible until the server returns persisted attachments.
    runtimeMaterialContext: snapshotExpertMessageMaterialContext(composerMaterialContexts.value),
  }
  appendMessages([optimisticMessage])
  ensurePendingAssistantMessage(conversationId.value || null, `local-pending-${optimisticMessage.id}`)
  accepted()
  composerMaterialContexts.value = []
  void scrollToLatest('smooth')
  void persistMessage(optimisticMessage)
}

function attachComposerFiles(files: File[]) {
  if (props.projectMode !== 'real' || !files.length) return

  transfers.queueUploads(props.project.id, files, (material) => {
    if (!props.project.materials.some((item) => item.id === material.id)) {
      props.project.materials.unshift(material)
      props.project.counts && (props.project.counts.materials = props.project.materials.length)
    }
    composerMaterialContexts.value = addExpertMessageMaterialContext(composerMaterialContexts.value, material)
    void transfers.loadImagePreview(material)
  })
}

async function openLibrary() {
  if (props.projectMode !== 'real') return
  libraryForContext.value = false
  libraryOpen.value = true
  libraryLoading.value = true
  try {
    const [materials, limits] = await Promise.all([
      expertApi.listMaterials(props.project.id),
      expertApi.getMaterialSelectionLimits(props.project.id),
    ])
    props.project.materials = materials
    materialSelectionLimits.value = limits
  } catch (error) {
    snackbarText.value = mapExpertApiError(error).message
    snackbarOpen.value = true
    libraryOpen.value = false
  } finally {
    libraryLoading.value = false
  }
}

async function loadActiveContext(id: string) {
  if (!id || props.projectMode !== 'real') return
  try {
    const items = await expertApi.getConversationContext(props.project.id, id)
    if (id === conversationId.value) activeMaterials.value = items
  } catch (error) {
    if (id === conversationId.value) {
      snackbarText.value = mapExpertApiError(error).message
      snackbarOpen.value = true
    }
  }
}

async function saveActiveMaterials(ids: string[]) {
  if (!conversationId.value || contextSaving.value) return
  contextSaving.value = true
  const id = conversationId.value
  try {
    const items = await expertApi.updateConversationContext(props.project.id, id, ids)
    if (id === conversationId.value) activeMaterials.value = items
  } catch (error) {
    snackbarText.value = mapExpertApiError(error).message
    snackbarOpen.value = true
  } finally {
    contextSaving.value = false
  }
}

function removeActiveMaterial(id: string) {
  void saveActiveMaterials(activeMaterials.value.filter((item) => item.id !== id).map((item) => item.id))
}

async function openContextLibrary() {
  libraryForContext.value = true
  libraryOpen.value = true
  libraryLoading.value = true
  try {
    const [materials, limits] = await Promise.all([
      expertApi.listMaterials(props.project.id),
      expertApi.getMaterialSelectionLimits(props.project.id),
    ])
    props.project.materials = materials
    materialSelectionLimits.value = limits
  } catch (error) {
    snackbarText.value = mapExpertApiError(error).message
    snackbarOpen.value = true
    libraryOpen.value = false
  } finally {
    libraryLoading.value = false
  }
}

function confirmLibrarySelection(ids: string[]) {
  if (libraryForContext.value) {
    libraryOpen.value = false
    void saveActiveMaterials(ids)
    return
  }
  const byId = new Map(props.project.materials.map((material) => [material.id, material]))
  composerMaterialContexts.value = ids.flatMap((id) => {
    const material = byId.get(id)
    if (!material) return []
    if (material.kind === 'image') void transfers.loadImagePreview(material)
    return [addExpertMessageMaterialContext([], material)[0]!]
  })
  libraryOpen.value = false
}

async function openMessageMaterial(id: string) {
  let material = props.project.materials.find((item) => item.id === id)
  if (!material) {
    try {
      props.project.materials = await expertApi.listMaterials(props.project.id)
      material = props.project.materials.find((item) => item.id === id)
    } catch (error) {
      snackbarText.value = mapExpertApiError(error).message
      snackbarOpen.value = true
      return
    }
  }
  if (!material) return
  selectedMaterial.value = material
  materialDrawerOpen.value = true
  if (material.kind === 'image') void transfers.loadImagePreview(material)
}

function handleMaterialAction(action: string) {
  if (!selectedMaterial.value) return
  if (action === 'download') void transfers.downloadMaterial(selectedMaterial.value)
  if (action === 'delete') {
    materialDrawerOpen.value = false
    snackbarText.value = 'Удалите материал в библиотеке проекта.'
    snackbarOpen.value = true
  }
}

function receiptSaved(material: ExpertProjectMaterial) {
  const index = props.project.materials.findIndex((item) => item.id === material.id)
  if (index >= 0) props.project.materials.splice(index, 1, material)
  selectedMaterial.value = material
  snackbarText.value = 'Сведения о поступлении сохранены.'
  snackbarOpen.value = true
}

function volumeChanged(material: ExpertProjectMaterial) {
  const index = props.project.materials.findIndex((item) => item.id === material.id)
  if (index >= 0) props.project.materials.splice(index, 1, material)
  selectedMaterial.value = material
  projectVolumes.value = projectVolumes.value.map((volume) => ({
    ...volume,
    materialsCount: props.project.materials.filter((item) => item.volumeId === volume.id).length,
  }))
  snackbarText.value = 'Том материала изменён.'
  snackbarOpen.value = true
}

function processingUpdated(material: ExpertProjectMaterial) {
  const index = props.project.materials.findIndex((item) => item.id === material.id)
  if (index >= 0) props.project.materials.splice(index, 1, material)
  selectedMaterial.value = material
}

let volumeRequestSequence = 0
async function loadProjectVolumes() {
  const sequence = ++volumeRequestSequence
  if (props.projectMode !== 'real') {
    projectVolumes.value = []
    return
  }
  projectVolumes.value = []
  try {
    projectVolumes.value = await expertApi.listVolumes(props.project.id)
  } catch (error) {
    if (sequence !== volumeRequestSequence) return
    snackbarText.value = `Не удалось загрузить тома: ${mapExpertApiError(error).message}`
    snackbarOpen.value = true
  }
}

function retryComposerUpload(id: string) {
  if (props.projectMode === 'real') transfers.retryUpload(props.project.id, id)
}

function confirmDuplicateComposerUpload(id: string) {
  if (props.projectMode === 'real') transfers.confirmDuplicateUpload(props.project.id, id)
}

function removeFailedComposerUpload(id: string) {
  transfers.removeUpload(id)
}

function removeComposerMaterialContext(id: string) {
  composerMaterialContexts.value = composerMaterialContexts.value.filter((context) => context.id !== id)
}

function isMessageAreaNearBottom(): boolean {
  const element = messageArea.value
  return !element || isNearExpertChatBottom(element)
}

function updateScrollPosition() {
  if (performance.now() > userScrollIntentUntil) return
  const nearBottom = isMessageAreaNearBottom()
  followActiveResponse.value = nextExpertChatFollowState(followActiveResponse.value, nearBottom ? 'user-scroll-bottom' : 'user-scroll-up')
  showScrollToBottom.value = !followActiveResponse.value
  if (!followActiveResponse.value && followFrame) { cancelAnimationFrame(followFrame); followFrame = 0 }
}

function markUserScrollIntent() {
  userScrollIntentUntil = performance.now() + 1000
}

function markPointerScrollIntent(event: PointerEvent) {
  const element = messageArea.value
  if (element && event.target === element && event.offsetX >= element.clientWidth - 16) markUserScrollIntent()
}

function markKeyboardScrollIntent(event: KeyboardEvent) {
  if (['ArrowUp', 'ArrowDown', 'PageUp', 'PageDown', 'Home', 'End', ' '].includes(event.key)) markUserScrollIntent()
}

function scheduleActiveResponseFollow() {
  if (!nextExpertChatFollowState(followActiveResponse.value, 'stream-growth') || followFrame) return
  followFrame = requestAnimationFrame(async () => {
    followFrame = 0
    await nextTick()
    if (!followActiveResponse.value) return
    const element = messageArea.value
    if (element) element.scrollTop = element.scrollHeight
  })
}

async function scrollToLatest(behavior: ScrollBehavior) {
  followActiveResponse.value = nextExpertChatFollowState(followActiveResponse.value, 'new-messages-click')
  userScrollIntentUntil = 0
  await nextTick()
  const element = messageArea.value
  if (!element) return
  element.scrollTo({ top: element.scrollHeight, behavior })
  showScrollToBottom.value = false
}

function notify(action: string) {
  snackbarText.value = action + ': скоро будет доступно.'
  snackbarOpen.value = true
}
function handleAttachment(action: string) {
  if (action === 'library') { void openLibrary(); return }
  notify(action === 'materials' ? 'Контекст материалов' : 'Добавление вложения')
}
function removeContext(id: string) {
  contextChips.value = removeChatContext(contextChips.value, id)
}
function selectWholeProject() {
  contextChips.value = selectWholeProjectChatContext()
}

watch(() => [props.project.id, props.projectMode], () => { void requestConversations(); void loadProjectVolumes() }, { immediate: true })
watch(conversationId, (id) => {
  composerMaterialContexts.value = []
  activeMaterials.value = []
  transfers.clearUploads()
  followActiveResponse.value = true
  showScrollToBottom.value = false
  const storageKey = lastConversationStorageKey.value
  if (id && storageKey) writeExpertLastConversation(window.localStorage, storageKey, id)
  void loadMessages(id)
  void loadActiveContext(id)
})
watch(messageArea, (element, _, onCleanup) => {
  if (!element) return
  const observer = new MutationObserver(() => { if (streamActive.value) scheduleActiveResponseFollow() })
  observer.observe(element, { childList: true, characterData: true, subtree: true })
  onCleanup(() => observer.disconnect())
})
watch(() => props.project.id, () => {
  composerMaterialContexts.value = []
  timelineByAssistant.value = {}
  clearAllSignificantWaits()
  transfers.clearUploads()
  transfers.syncImagePreviews(props.project.materials)
})
onBeforeUnmount(() => { activeAbort.value?.abort(); if (followFrame) cancelAnimationFrame(followFrame); clearAllSignificantWaits(); timelineByAssistant.value = {}; transfers.dispose() })
</script>

<style scoped>
.expert-chat { display: flex; height: 100%; min-height: 0; overflow: hidden; background: rgb(var(--v-theme-background)); }
.expert-chat__main { display: flex; flex: 1; min-width: 0; min-height: 0; flex-direction: column; }
.expert-chat__context { width: min(960px, 100%); margin: 0 auto; padding: 4px 8px 0; }
.expert-chat__context-list { max-height: 240px; overflow-y: auto; }
.expert-chat__context-item { display: flex; align-items: center; justify-content: space-between; gap: 8px; min-width: 0; }
.expert-chat__context-item span { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.expert-chat__toolbar { display: flex; align-items: center; justify-content: space-between; min-height: 54px; padding: 7px 14px; border-bottom: 1px solid rgba(var(--v-theme-outline-variant), .55); background: rgb(var(--v-theme-surface)); }
.expert-chat__conversation { font-weight: 800; text-transform: none; }
.expert-chat__conversation-title { display: block; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.expert-chat__conversation-menu { flex: 0 0 auto; opacity: 0; pointer-events: none; transition: opacity .16s ease; }
.expert-chat__conversation-item--active { background: rgba(var(--v-theme-primary), .09); }
.expert-chat__conversation-item :deep(.v-list-item__content) { min-width: 0; }
.expert-chat__conversation-item :deep(.v-list-item__append) { opacity: 0; transition: opacity .16s ease; }
.expert-chat__conversation-item:hover .expert-chat__conversation-menu, .expert-chat__conversation-item:focus-within .expert-chat__conversation-menu, .expert-chat__conversation-item--active .expert-chat__conversation-menu { opacity: 1; pointer-events: auto; }
.expert-chat__conversation-item:hover :deep(.v-list-item__append), .expert-chat__conversation-item:focus-within :deep(.v-list-item__append), .expert-chat__conversation-item--active :deep(.v-list-item__append) { opacity: 1; }
.expert-chat__toolbar-actions { display: flex; gap: 4px; }
.expert-chat__messages-wrap { position: relative; display: flex; flex: 1; min-height: 0; }
.expert-chat__messages { display: flex; flex: 1; min-height: 0; flex-direction: column; gap: 24px; overflow-y: auto; padding: 28px max(16px, calc((100% - 960px) / 2)); }
.expert-chat__new-messages { position: absolute; right: max(16px, calc((100% - 960px) / 2)); bottom: 18px; z-index: 1; border: 1px solid rgba(var(--v-theme-outline), .28); box-shadow: var(--ds-shadow-soft); text-transform: none; }
.expert-chat__empty { display: grid; align-content: center; justify-items: center; min-height: 100%; padding: 24px; text-align: center; }
.expert-chat__empty-icon { display: grid; place-items: center; width: 54px; height: 54px; margin-bottom: 16px; border-radius: 50%; color: rgb(var(--v-theme-on-primary-container)); background: rgb(var(--v-theme-primary-container)); }
.expert-chat__empty h1 { margin: 0; font-size: clamp(1.35rem, 3vw, 1.85rem); letter-spacing: -.025em; }
.expert-chat__empty p { max-width: 540px; margin: 8px 0 24px; color: rgba(var(--v-theme-on-surface-variant), .76); font-size: .82rem; }
.expert-chat__quick-actions { display: grid; grid-template-columns: repeat(2, minmax(0, 260px)); gap: 9px; }
.expert-chat__quick-actions button { display: flex; align-items: center; gap: 9px; padding: 12px 13px; border: 1px solid rgba(var(--v-theme-outline-variant), .62); border-radius: var(--md-sys-shape-corner-large); color: rgba(var(--v-theme-on-surface), .84); background: rgb(var(--v-theme-surface)); cursor: pointer; text-align: left; font: inherit; font-size: .76rem; }
.expert-chat__quick-actions button:hover { border-color: rgba(var(--v-theme-primary), .52); background: rgba(var(--v-theme-primary), .045); }
@media (max-width: 700px) { .expert-chat__messages { gap: 18px; padding: 18px 12px; } .expert-chat__new-messages { right: 12px; bottom: 12px; } .expert-chat__quick-actions { grid-template-columns: 1fr; width: 100%; } .expert-chat__conversation-menu { opacity: 1; pointer-events: auto; } .expert-chat__conversation-item :deep(.v-list-item__append) { opacity: 1; } }
</style>
