<template>
  <v-app>
    <!-- Mobile Header (только на мобильных) -->
    <div v-if="compactNav && !drawerOpen" class="mobile-header">
      <button class="mobile-menu-btn" @click="drawerOpen = true">
        <v-icon icon="mdi-menu" size="24" />
      </button>
      <span class="mobile-title">ПРИЗМА</span>
      <div class="mobile-actions">
        <v-btn
          icon="mdi-magnify"
          variant="text"
          size="small"
          aria-label="Поиск (Ctrl+K)"
          @click="commandPaletteOpen = true"
        />
        <template v-if="isProjectEditorRoute">
          <v-menu
            v-if="projectToolbar.issues.length > 0"
            location="bottom end"
          >
            <template #activator="{ props: menuProps }">
              <v-btn
                v-bind="menuProps"
                class="toolbar-action project-problem-chip project-problem-chip--mobile"
                :class="`project-problem-chip--${projectToolbar.maxSeverity}`"
                variant="tonal"
                size="small"
                aria-label="Проблемы проекта"
              >
                <v-icon icon="mdi-alert-circle-outline" size="17" />
                <span class="project-problem-chip__count">{{ projectToolbar.issues.length }}</span>
              </v-btn>
            </template>
            <v-card class="project-problems-popover" elevation="8">
              <div class="project-problems-popover__title">Проблемы проекта</div>
              <div class="project-problems-popover__list">
                <div
                  v-for="(issue, index) in projectToolbar.issues"
                  :key="`${issue.message}-mobile-${index}`"
                  class="project-problems-popover__item"
                >
                  <v-icon
                    :icon="issue.severity === 'error' ? 'mdi-close-circle-outline' : issue.severity === 'warning' ? 'mdi-alert-outline' : 'mdi-information-outline'"
                    :color="issue.severity === 'error' ? 'error' : issue.severity === 'warning' ? 'warning' : 'info'"
                    size="17"
                  />
                  <span class="project-problems-popover__message">{{ issue.message }}</span>
                  <v-btn
                    v-if="issue.action"
                    size="x-small"
                    variant="text"
                    color="primary"
                    @click="dispatchProjectToolbarNavigate(issue.action)"
                  >
                    {{ issue.actionLabel || 'Перейти' }}
                  </v-btn>
                </div>
              </div>
            </v-card>
          </v-menu>

          <v-tooltip text="Документы" location="bottom">
            <template #activator="{ props: tooltipProps }">
              <v-btn
                v-bind="tooltipProps"
                class="toolbar-action toolbar-action--icon"
                icon="mdi-file-document-multiple-outline"
                variant="tonal"
                size="small"
                :disabled="projectToolbar.documentsDisabled"
                aria-label="Документы"
                @click="dispatchProjectToolbarAction('documents')"
              />
            </template>
          </v-tooltip>

          <v-tooltip text="Обновить" location="bottom">
            <template #activator="{ props: tooltipProps }">
              <v-btn
                v-bind="tooltipProps"
                class="toolbar-action toolbar-action--icon"
                icon="mdi-refresh"
                variant="tonal"
                size="small"
                :loading="projectToolbar.refreshing"
                :disabled="projectToolbar.refreshing"
                aria-label="Обновить"
                @click="dispatchProjectToolbarAction('refresh')"
              />
            </template>
          </v-tooltip>

          <v-tooltip text="Настройки" location="bottom">
            <template #activator="{ props: tooltipProps }">
              <v-btn
                v-bind="tooltipProps"
                class="toolbar-action toolbar-action--icon"
                icon="mdi-cog-outline"
                variant="tonal"
                size="small"
                :disabled="projectToolbar.settingsDisabled"
                aria-label="Настройки"
                @click="dispatchProjectToolbarAction('settings')"
              />
            </template>
          </v-tooltip>
        </template>

        <v-tooltip v-else-if="lastProject" :text="lastProjectTooltip" location="bottom">
          <template #activator="{ props: tooltipProps }">
            <v-btn
              v-bind="tooltipProps"
              class="toolbar-action toolbar-action--icon"
              icon="mdi-history"
              variant="tonal"
              size="small"
              aria-label="Открыть последний проект"
              @click="openLastProject"
            />
          </template>
        </v-tooltip>

        <v-tooltip text="Идеи и предложения" location="bottom">
          <template #activator="{ props: tooltipProps }">
            <v-btn
              v-bind="tooltipProps"
              class="toolbar-action toolbar-action--icon"
              :class="{ 'toolbar-action--active': isIdeasRoute }"
              icon="mdi-lightbulb-outline"
              :variant="isIdeasRoute ? 'flat' : 'tonal'"
              :color="isIdeasRoute ? 'primary' : undefined"
              size="small"
              aria-label="Идеи и предложения"
              @click="goToIdeas"
            />
          </template>
        </v-tooltip>

        <v-tooltip text="Уведомления" location="bottom">
          <template #activator="{ props: tooltipProps }">
            <v-btn
              v-bind="tooltipProps"
              class="toolbar-action toolbar-action--icon toolbar-action--notification"
              variant="tonal"
              size="small"
              aria-label="Уведомления"
              @click="openNotifications"
            >
              <v-badge
                :model-value="notificationsStore.hasUnread"
                :content="notificationsStore.badgeText"
                color="error"
                offset-x="-2"
                offset-y="-2"
              >
                <v-icon icon="mdi-bell-outline" size="20" />
              </v-badge>
            </v-btn>
          </template>
        </v-tooltip>
      </div>
    </div>

    <!-- Sidebar (Mistral-style) -->
    <AppSidebar
      v-model="drawerOpen"
      :sections="activeSidebarSections"
      @open-settings="openAccountSettings"
      @open-profile="openProfileEdit"
      @logout="handleLogout"
    />

    <!-- Main content area -->
    <v-main
      class="app-main md3-app-shell"
      :class="{
        'app-main--mobile-header': compactNav,
        'app-main--project-editor': isProjectEditorRoute,
        'app-main--with-toolbar': showTopToolbar,
      }"
    >
      <div
        v-if="showTopToolbar"
        class="app-top-toolbar"
        :class="{ 'app-top-toolbar--project': isProjectEditorRoute }"
      >
        <div class="app-top-toolbar__inner md3-app-shell__content">
          <div v-if="isProjectEditorRoute" class="project-toolbar-context">
            <div class="project-toolbar-title">{{ projectToolbar.title }}</div>
            <v-chip size="x-small" variant="tonal" class="project-toolbar-chip">
              {{ projectToolbar.positionsCount }} поз.
            </v-chip>
            <v-chip
              v-if="projectToolbar.totalLabel"
              size="x-small"
              variant="tonal"
              color="primary"
              class="project-toolbar-chip"
            >
              {{ projectToolbar.totalLabel }}
            </v-chip>
            <v-menu
              v-if="projectToolbar.issues.length > 0"
              location="bottom start"
            >
              <template #activator="{ props: menuProps }">
                <v-btn
                  v-bind="menuProps"
                  class="toolbar-action toolbar-action--icon project-problem-chip"
                  :class="`project-problem-chip--${projectToolbar.maxSeverity}`"
                  variant="tonal"
                  size="small"
                  :aria-label="projectProblemsLabel"
                >
                  <v-icon icon="mdi-alert-circle-outline" size="17" />
                  <span class="project-problem-chip__count">{{ projectToolbar.issues.length }}</span>
                </v-btn>
              </template>
              <v-card class="project-problems-popover" elevation="8">
                <div class="project-problems-popover__title">Проблемы проекта</div>
                <div class="project-problems-popover__list">
                  <div
                    v-for="(issue, index) in projectToolbar.issues"
                    :key="`${issue.message}-${index}`"
                    class="project-problems-popover__item"
                  >
                    <v-icon
                      :icon="issue.severity === 'error' ? 'mdi-close-circle-outline' : issue.severity === 'warning' ? 'mdi-alert-outline' : 'mdi-information-outline'"
                      :color="issue.severity === 'error' ? 'error' : issue.severity === 'warning' ? 'warning' : 'info'"
                      size="17"
                    />
                    <span class="project-problems-popover__message">{{ issue.message }}</span>
                    <v-btn
                      v-if="issue.action"
                      size="x-small"
                      variant="text"
                      color="primary"
                      @click="dispatchProjectToolbarNavigate(issue.action)"
                    >
                      {{ issue.actionLabel || 'Перейти' }}
                    </v-btn>
                  </div>
                </div>
              </v-card>
            </v-menu>
          </div>
          <div v-else class="app-top-toolbar__search-slot">
            <!-- Командная палитра (блок 3.4): проекты по номеру/адресу, разделы, приложения -->
            <button
              type="button"
              class="app-search-trigger"
              aria-keyshortcuts="Control+K"
              @click="commandPaletteOpen = true"
            >
              <v-icon icon="mdi-magnify" size="18" />
              <span class="app-search-trigger__label">Поиск проектов и разделов</span>
              <kbd class="app-search-trigger__kbd">{{ paletteShortcutLabel }}</kbd>
            </button>
          </div>
          <div class="toolbar-actions">
            <template v-if="isProjectEditorRoute">
              <v-tooltip text="Документы" location="bottom">
                <template #activator="{ props: tooltipProps }">
                  <v-btn
                    v-bind="tooltipProps"
                    class="toolbar-action"
                    variant="tonal"
                    size="small"
                    :disabled="projectToolbar.documentsDisabled"
                    aria-label="Документы"
                    @click="dispatchProjectToolbarAction('documents')"
                  >
                    <v-icon icon="mdi-file-document-multiple-outline" size="18" />
                    <span class="toolbar-action__label">Документы</span>
                  </v-btn>
                </template>
              </v-tooltip>

              <v-tooltip text="Обновить" location="bottom">
                <template #activator="{ props: tooltipProps }">
                  <v-btn
                    v-bind="tooltipProps"
                    class="toolbar-action"
                    variant="tonal"
                    size="small"
                    :loading="projectToolbar.refreshing"
                    :disabled="projectToolbar.refreshing"
                    aria-label="Обновить"
                    @click="dispatchProjectToolbarAction('refresh')"
                  >
                    <v-icon icon="mdi-refresh" size="18" />
                    <span class="toolbar-action__label">Обновить</span>
                  </v-btn>
                </template>
              </v-tooltip>

              <v-tooltip text="Настройки" location="bottom">
                <template #activator="{ props: tooltipProps }">
                  <v-btn
                    v-bind="tooltipProps"
                    class="toolbar-action"
                    variant="tonal"
                    size="small"
                    :disabled="projectToolbar.settingsDisabled"
                    aria-label="Настройки"
                    @click="dispatchProjectToolbarAction('settings')"
                  >
                    <v-icon icon="mdi-cog-outline" size="18" />
                    <span class="toolbar-action__label">Настройки</span>
                  </v-btn>
                </template>
              </v-tooltip>
            </template>

            <v-tooltip v-else-if="lastProject" :text="lastProjectTooltip" location="bottom">
              <template #activator="{ props: tooltipProps }">
                <v-btn
                  v-bind="tooltipProps"
                  class="toolbar-action toolbar-action--last-project"
                  variant="tonal"
                  size="small"
                  aria-label="Открыть последний проект"
                  @click="openLastProject"
                >
                  <v-icon icon="mdi-history" size="18" />
                  <span class="toolbar-action__label">{{ lastProjectLabel }}</span>
                </v-btn>
              </template>
            </v-tooltip>

            <v-tooltip text="Идеи и предложения" location="bottom">
              <template #activator="{ props: tooltipProps }">
                <v-btn
                  v-bind="tooltipProps"
                  class="toolbar-action"
                  :class="{ 'toolbar-action--active': isIdeasRoute }"
                  :variant="isIdeasRoute ? 'flat' : 'tonal'"
                  :color="isIdeasRoute ? 'primary' : undefined"
                  size="small"
                  aria-label="Идеи и предложения"
                  @click="goToIdeas"
                >
                  <v-icon icon="mdi-lightbulb-outline" size="18" />
                  <span class="toolbar-action__label">Идеи</span>
                </v-btn>
              </template>
            </v-tooltip>

            <v-tooltip text="Уведомления" location="bottom">
              <template #activator="{ props: tooltipProps }">
                <v-btn
                  v-bind="tooltipProps"
                  class="toolbar-action toolbar-action--icon toolbar-action--notification"
                  variant="tonal"
                  size="small"
                  aria-label="Уведомления"
                  @click="openNotifications"
                >
                  <v-badge
                    :model-value="notificationsStore.hasUnread"
                    :content="notificationsStore.badgeText"
                    color="error"
                    offset-x="-2"
                    offset-y="-2"
                  >
                    <v-icon icon="mdi-bell-outline" size="20" />
                  </v-badge>
                </v-btn>
              </template>
            </v-tooltip>
          </div>
        </div>
      </div>

      <!-- Page content -->
      <div
        class="page-content md3-app-shell__content"
        :class="{ 'page-content--project-editor': isProjectEditorRoute }"
      >
        <router-view />
      </div>
    </v-main>

    <!-- Account Settings Dialog -->
    <AccountSettingsDialog
      v-model="settingsDialogOpen"
      :initial-tab="settingsInitialTab"
    />

    <!-- Profile Edit Modal (compact, ~420px) -->
    <ProfileEditModal v-model="profileEditOpen" />

    <!-- Support chat widget -->
    <SupportChatWidget />
    <AppCommandPalette v-model="commandPaletteOpen" @show-shortcuts="openShortcutsHelp" />
    <AppShortcutsDialog v-model="shortcutsHelpOpen" />
  </v-app>
</template>

<script setup lang="ts">
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useDisplay, useTheme } from 'vuetify'
import { useAuthStore } from '@/stores/auth'
import { useNotificationsStore } from '@/stores/notifications'
import { sidebarSections } from './shell/sidebarConfig'
import { priceIndicesSidebarSections } from '@/modules/price-indices/navigation'
import { expertSidebarSections } from '@/modules/expert/navigation'
import { closeCryptoWorkspace, cryptoSidebarSections, hasCryptoWork } from '@/modules/crypto/navigation'
import {
  resolveActiveApplication,
  selectSidebarConfig,
} from '@/modules/price-indices/application'
import api from '@/api/axios'
import {
  isAppThemeMode,
  readStoredThemeMode,
  resolveThemeName,
  writeStoredThemeMode,
  type AppThemeMode,
} from '@/plugins/appTheme'
import AppSidebar from './shell/AppSidebarNew.vue'
import AccountSettingsDialog from './shell/AccountSettingsDialog.vue'
import ProfileEditModal from '@/components/settings/ProfileEditModal.vue'
import SupportChatWidget from '@/components/support/SupportChatWidget.vue'
import AppCommandPalette from '@/components/layout/AppCommandPalette.vue'
import { isPaletteShortcut } from '@/components/layout/commandPalette'
import AppShortcutsDialog from '@/components/layout/AppShortcutsDialog.vue'
import { isHelpShortcut } from '@/components/layout/shortcuts'

const router = useRouter()
const route = useRoute()
const authStore = useAuthStore()
const notificationsStore = useNotificationsStore()
const { smAndDown } = useDisplay()
const theme = useTheme()
const compactNav = computed(() => smAndDown.value)
const activeApplication = computed(() => resolveActiveApplication(route.path))
const activeSidebarSections = computed(() => {
  if (activeApplication.value === 'expert') return expertSidebarSections
  if (activeApplication.value === 'crypto') return cryptoSidebarSections

  return selectSidebarConfig(
    activeApplication.value,
    sidebarSections,
    priceIndicesSidebarSections,
  )
})
const isProjectEditorRoute = computed(() => route.name === 'ProjectEditorView')
const isIdeasRoute = computed(() => String(route.path).startsWith('/ideas'))
const showTopToolbar = computed(() => !compactNav.value)

// Командная палитра: Ctrl+K / ⌘K из любого места приложения
const commandPaletteOpen = ref(false)
const paletteShortcutLabel = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform) ? '⌘K' : 'Ctrl K'
// Справка по горячим клавишам: «?» вне полей ввода (блок 4.4)
const shortcutsHelpOpen = ref(false)
function openShortcutsHelp() {
  commandPaletteOpen.value = false
  shortcutsHelpOpen.value = true
}

function handlePaletteShortcut(event: KeyboardEvent) {
  if (isPaletteShortcut(event)) {
    event.preventDefault()
    shortcutsHelpOpen.value = false
    commandPaletteOpen.value = !commandPaletteOpen.value
    return
  }
  if (isHelpShortcut(event) && !commandPaletteOpen.value) {
    event.preventDefault()
    shortcutsHelpOpen.value = !shortcutsHelpOpen.value
  }
}

const LAST_PROJECT_KEY = 'prism.lastProject'

interface LastProjectLink {
  id: string
  number: string
  address?: string | null
  updated_at?: string | null
}

interface ProjectToolbarState {
  title: string
  positionsCount: number
  totalLabel: string | null
  warningsCount: number
  maxSeverity: 'error' | 'warning' | 'info'
  issues: ProjectToolbarIssue[]
  documentsDisabled: boolean
  settingsDisabled: boolean
  refreshing: boolean
}

interface ProjectToolbarIssue {
  severity: 'error' | 'warning' | 'info'
  message: string
  action?: string
  actionLabel?: string
}

const lastProject = ref<LastProjectLink | null>(readLastProject())
const projectToolbar = ref<ProjectToolbarState>({
  title: 'Проект',
  positionsCount: 0,
  totalLabel: null,
  warningsCount: 0,
  maxSeverity: 'info',
  issues: [],
  documentsDisabled: false,
  settingsDisabled: false,
  refreshing: false,
})
const lastProjectLabel = computed(() => lastProject.value?.number || 'Последний проект')
const lastProjectTooltip = computed(() => {
  if (!lastProject.value) return ''
  const address = lastProject.value.address?.trim()
  return address
    ? `Открыть последний проект: ${address}`
    : `Открыть последний проект: ${lastProjectLabel.value}`
})
const projectProblemsLabel = computed(() => {
  const count = projectToolbar.value.issues.length
  if (count % 10 === 1 && count % 100 !== 11) return `${count} проблема`
  if ([2, 3, 4].includes(count % 10) && ![12, 13, 14].includes(count % 100)) return `${count} проблемы`
  return `${count} проблем`
})

function readLastProject(): LastProjectLink | null {
  try {
    const raw = localStorage.getItem(LAST_PROJECT_KEY)
    if (!raw) return null
    const parsed = JSON.parse(raw) as Partial<LastProjectLink>
    const id = String(parsed.id ?? '').trim()
    if (!id) return null
    return {
      id,
      number: String(parsed.number ?? 'Последний проект').trim() || 'Последний проект',
      address: typeof parsed.address === 'string' ? parsed.address : null,
      updated_at: typeof parsed.updated_at === 'string' ? parsed.updated_at : null,
    }
  } catch {
    localStorage.removeItem(LAST_PROJECT_KEY)
    return null
  }
}

// Drawer state
const drawerOpen = ref(true)

// Settings dialog
const settingsDialogOpen = ref(false)
const settingsInitialTab = ref<string | undefined>(undefined)

// Profile edit modal
const profileEditOpen = ref(false)

function openProfileEdit() {
  profileEditOpen.value = true
}

function goToIdeas() {
  if (!isIdeasRoute.value) {
    void router.push({ name: 'ideas' })
  }
}

async function openLastProject() {
  const target = lastProject.value
  if (!target) return

  try {
    await api.get(`/api/projects/${encodeURIComponent(target.id)}`)
    await router.push({ name: 'ProjectEditorView', params: { projectPublicId: target.id } })
  } catch {
    localStorage.removeItem(LAST_PROJECT_KEY)
    lastProject.value = null
  }
}

function openNotifications() {
  window.dispatchEvent(new CustomEvent('app-notifications:open'))
}

function dispatchProjectToolbarAction(action: 'documents' | 'refresh' | 'settings') {
  window.dispatchEvent(new CustomEvent(`project-toolbar:${action}`))
}

function dispatchProjectToolbarNavigate(target: string) {
  window.dispatchEvent(new CustomEvent('project-toolbar:navigate', { detail: target }))
}

function handleLastProjectUpdated() {
  lastProject.value = readLastProject()
}

function handleProjectToolbarUpdate(event: Event) {
  const detail = (event as CustomEvent<Partial<ProjectToolbarState>>).detail || {}
  const issues = Array.isArray(detail.issues) ? detail.issues : []
  const maxSeverity = issues.some((issue) => issue.severity === 'error')
    ? 'error'
    : issues.some((issue) => issue.severity === 'warning')
      ? 'warning'
      : 'info'

  projectToolbar.value = {
    ...projectToolbar.value,
    ...detail,
    title: typeof detail.title === 'string' && detail.title.trim() ? detail.title : projectToolbar.value.title,
    positionsCount: Number(detail.positionsCount ?? projectToolbar.value.positionsCount) || 0,
    warningsCount: issues.length,
    maxSeverity,
    issues,
    totalLabel: typeof detail.totalLabel === 'string' && detail.totalLabel.trim() ? detail.totalLabel : null,
    documentsDisabled: Boolean(detail.documentsDisabled),
    settingsDisabled: Boolean(detail.settingsDisabled),
    refreshing: Boolean(detail.refreshing),
  }
}

function clearProjectToolbar() {
  projectToolbar.value = {
    title: 'Проект',
    positionsCount: 0,
    totalLabel: null,
    warningsCount: 0,
    maxSeverity: 'info',
    issues: [],
    documentsDisabled: false,
    settingsDisabled: false,
    refreshing: false,
  }
}

// Theme mode
const themeMode = ref<AppThemeMode>(readStoredThemeMode())

let mediaQuery: MediaQueryList | null = null
let mediaListener: ((e: MediaQueryListEvent) => void) | null = null
const systemPrefersDark = ref(false)

function applyTheme() {
  const themeName = resolveThemeName(themeMode.value, systemPrefersDark.value)
  if (theme.global.name.value !== themeName) {
    theme.global.name.value = themeName
  }
}

function handleThemeModeChange(e: Event) {
  const mode = (e as CustomEvent).detail
  if (!isAppThemeMode(mode)) return

  themeMode.value = mode
  writeStoredThemeMode(mode)
  applyTheme()
}

function openAccountSettings(tab?: string) {
  settingsInitialTab.value = tab
  settingsDialogOpen.value = true
  // Mobile overlay exclusivity: close nav drawer when settings dialog opens
  if (compactNav.value) {
    drawerOpen.value = false
  }
}

function handleSettingsQueryOpen() {
  const requestedTab = route.query.open_settings
  if (typeof requestedTab !== 'string' || requestedTab.trim() === '') {
    return
  }

  openAccountSettings(requestedTab)

  const nextQuery = { ...route.query }
  delete (nextQuery as any).open_settings
  void router.replace({ query: nextQuery })
}

async function handleLogout() {
  if (activeApplication.value === 'crypto') {
    if (hasCryptoWork() && !window.confirm('В Крипто есть незавершённая операция или результат в памяти. Выйти?')) return
    closeCryptoWorkspace()
  }
  await authStore.logout()
  router.push({ name: 'login' })
}

// Responsive: на мобильных drawer закрыт по умолчанию
watch(compactNav, (isCompact) => {
  drawerOpen.value = !isCompact
}, { immediate: true })

onMounted(() => {
  // System theme detection
  if (typeof window !== 'undefined' && 'matchMedia' in window) {
    mediaQuery = window.matchMedia('(prefers-color-scheme: dark)')
    systemPrefersDark.value = mediaQuery.matches
    mediaListener = (e: MediaQueryListEvent) => {
      systemPrefersDark.value = e.matches
      if (themeMode.value === 'auto') {
        applyTheme()
      }
    }
    mediaQuery.addEventListener('change', mediaListener)
  }
  
  // Listen for theme mode changes from topbar/dialog
  window.addEventListener('theme-mode-change', handleThemeModeChange)
  window.addEventListener('storage', handleLastProjectUpdated)
  window.addEventListener('prism:last-project-updated', handleLastProjectUpdated)
  window.addEventListener('project-toolbar:update', handleProjectToolbarUpdate)
  window.addEventListener('keydown', handlePaletteShortcut)
  
  applyTheme()
  handleSettingsQueryOpen()
})

onBeforeUnmount(() => {
  if (mediaQuery && mediaListener) {
    mediaQuery.removeEventListener('change', mediaListener)
  }
  window.removeEventListener('theme-mode-change', handleThemeModeChange)
  window.removeEventListener('storage', handleLastProjectUpdated)
  window.removeEventListener('prism:last-project-updated', handleLastProjectUpdated)
  window.removeEventListener('project-toolbar:update', handleProjectToolbarUpdate)
  window.removeEventListener('keydown', handlePaletteShortcut)
})

watch(isProjectEditorRoute, (isProjectRoute) => {
  if (!isProjectRoute) {
    clearProjectToolbar()
  }
})

watch(themeMode, () => {
  writeStoredThemeMode(themeMode.value)
  applyTheme()
})

watch(
  () => route.query.open_settings,
  () => {
    handleSettingsQueryOpen()
  }
)
</script>

<style scoped>
.app-main {
  min-height: 100vh;
  background:
    radial-gradient(1200px 520px at -8% -16%, rgba(var(--v-theme-primary), 0.1), transparent 55%),
    radial-gradient(900px 440px at 108% 4%, rgba(var(--v-theme-tertiary), 0.08), transparent 60%),
    rgb(var(--v-theme-background));
}

.app-main--mobile-header {
  padding-top: 56px;
}

.md3-app-shell {
  position: relative;
}

.md3-app-shell::before {
  content: '';
  position: absolute;
  inset: 0;
  pointer-events: none;
  background:
    linear-gradient(180deg, rgba(var(--v-theme-primary), 0.04), transparent 220px),
    linear-gradient(120deg, rgba(var(--v-theme-secondary), 0.03), transparent 38%);
}

.page-content {
  position: relative;
  z-index: 1;
  padding: 24px;
  min-height: 100vh;
}

.app-main--with-toolbar .page-content {
  min-height: calc(100vh - 64px);
}

.md3-app-shell__content {
  max-width: 1600px;
  margin: 0 auto;
}

.app-main--project-editor {
  overflow: hidden;
}

.page-content--project-editor {
  width: 100%;
  max-width: none;
  height: 100dvh;
  min-height: 0;
  overflow: hidden;
  box-sizing: border-box;
}

.app-main--with-toolbar .page-content--project-editor {
  height: calc(100dvh - 64px);
}

/* Mobile header */
.mobile-header {
  position: fixed;
  top: 0;
  left: 0;
  right: 0;
  height: 56px;
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 0 12px;
  background: rgba(var(--v-theme-surface-container-low), 0.94);
  backdrop-filter: blur(12px);
  border-bottom: 1px solid rgba(var(--v-theme-outline-variant), 0.72);
  z-index: 100;
}

.mobile-menu-btn {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 40px;
  height: 40px;
  border: none;
  border-radius: 9999px;
  background: transparent;
  color: rgb(var(--v-theme-on-surface));
  cursor: pointer;
}

.mobile-menu-btn:active {
  background: rgba(var(--v-theme-primary), 0.12);
}

.mobile-title {
  font-size: 0.95rem;
  font-weight: 700;
  letter-spacing: 0.02em;
  color: rgb(var(--v-theme-on-surface));
}

.mobile-actions {
  margin-left: auto;
  display: flex;
  align-items: center;
  gap: 6px;
}

.app-top-toolbar {
  position: relative;
  z-index: 2;
  min-height: 58px;
  padding: 10px 24px 0;
}

.app-top-toolbar--project .app-top-toolbar__inner {
  max-width: none;
  margin: 0;
}

.app-top-toolbar__inner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
}

.app-top-toolbar__search-slot {
  flex: 1;
  min-width: 0;
}

.app-search-trigger {
  display: flex;
  align-items: center;
  gap: 8px;
  width: min(360px, 100%);
  height: 36px;
  padding: 0 8px 0 12px;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.12);
  border-radius: 10px;
  background: rgb(var(--v-theme-surface));
  color: rgba(var(--v-theme-on-surface), 0.6);
  font-size: var(--font-size-small);
  text-align: left;
  transition: border-color 0.15s ease, color 0.15s ease;
}

.app-search-trigger:hover {
  border-color: rgba(var(--v-theme-on-surface), 0.24);
  color: rgba(var(--v-theme-on-surface), 0.8);
}

.app-search-trigger:focus-visible {
  outline: 2px solid rgb(var(--v-theme-primary));
  outline-offset: 2px;
}

.app-search-trigger__label {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.app-search-trigger__kbd {
  padding: 2px 6px;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.14);
  border-radius: 5px;
  background: rgba(var(--v-theme-on-surface), 0.04);
  font-family: inherit;
  font-size: var(--font-size-caption);
}

.project-toolbar-context {
  display: flex;
  align-items: center;
  gap: 8px;
  min-height: 36px;
  min-width: 0;
  flex: 1;
}

.project-toolbar-title {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: 0.95rem;
  line-height: 36px;
  font-weight: 800;
  color: rgb(var(--v-theme-on-surface));
}

.project-toolbar-chip {
  flex-shrink: 0;
  font-weight: 700;
}

.project-problem-chip {
  flex-shrink: 0;
  color: rgb(var(--v-theme-on-surface));
}

.project-problem-chip :deep(.v-btn__content) {
  gap: 3px;
}

.project-problem-chip--mobile {
  width: auto;
  min-width: 42px;
  padding-inline: 10px;
}

.project-problem-chip__count {
  font-size: 0.75rem;
  font-weight: 800;
  line-height: 1;
}

.project-problem-chip--error {
  color: rgb(var(--v-theme-error));
}

.project-problem-chip--warning {
  color: rgb(var(--v-theme-warning));
}

.project-problems-popover {
  width: min(440px, calc(100vw - 32px));
  border-radius: var(--md-sys-shape-corner-extra-large);
  border: 1px solid rgba(var(--v-theme-outline-variant), 0.7);
  background: rgb(var(--v-theme-surface));
}

.project-problems-popover__title {
  padding: 12px 14px 8px;
  font-size: 0.86rem;
  font-weight: 800;
  color: rgb(var(--v-theme-on-surface));
}

.project-problems-popover__list {
  display: grid;
  gap: 6px;
  padding: 0 8px 10px;
}

.project-problems-popover__item {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  align-items: center;
  gap: 8px;
  padding: 8px;
  border-radius: var(--md-sys-shape-corner-large);
}

.project-problems-popover__item:hover {
  background: rgba(var(--v-theme-on-surface), 0.05);
}

.project-problems-popover__message {
  min-width: 0;
  font-size: 0.82rem;
  color: rgba(var(--v-theme-on-surface), 0.88);
}

.toolbar-actions {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 8px;
}

.toolbar-action {
  height: 36px;
  min-width: 0;
  border-radius: 999px;
  text-transform: none;
  font-weight: 700;
  color: rgb(var(--v-theme-on-surface));
}

.toolbar-action :deep(.v-btn__content) {
  gap: 0;
}

.toolbar-action__label {
  margin-left: 6px;
  max-width: 180px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.toolbar-action--active {
  box-shadow: var(--ds-shadow-soft);
}

.toolbar-action--icon {
  flex-shrink: 0;
  width: 36px;
}

.toolbar-action--notification {
  padding: 0;
}

.toolbar-action--notification :deep(.v-btn__content) {
  width: 100%;
  justify-content: center;
}

.toolbar-action--notification :deep(.v-badge) {
  display: inline-flex;
  align-items: center;
  justify-content: center;
}

/* Mobile */
@media (max-width: 600px) {
  .page-content {
    padding: 16px;
  }

  .page-content--project-editor {
    height: calc(100dvh - 56px);
  }
}

@media (max-width: 960px) {
  .toolbar-action__label {
    display: none;
  }

  .project-toolbar-chip {
    display: none;
  }
}
</style>
