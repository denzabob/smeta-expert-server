<template>
  <section class="expert-parties">
    <div class="expert-parties__heading">
      <div>
        <h2>Стороны и участники</h2>
        <p>Добавьте стороны, представителей и заказчика с контактами для работы по делу.</p>
      </div>
      <v-btn size="small" variant="tonal" prepend-icon="mdi-plus" @click="openForm()">Добавить</v-btn>
    </div>

    <v-alert v-if="listError" type="error" variant="tonal" density="compact" class="mb-3">{{ listError }}</v-alert>
    <div v-if="parties.length" class="expert-parties__list">
      <article v-for="party in parties" :key="party.id" class="expert-parties__item">
        <div class="expert-parties__identity">
          <span>{{ roleLabels[party.role] }}</span>
          <strong>{{ party.name }}</strong>
          <small v-if="party.innOgrn">ИНН / ОГРН: {{ party.innOgrn }}</small>
          <div class="expert-parties__contacts">
            <span v-if="party.contacts.phone"><v-icon icon="mdi-phone-outline" size="14" />{{ party.contacts.phone }}</span>
            <span v-if="party.contacts.email"><v-icon icon="mdi-email-outline" size="14" />{{ party.contacts.email }}</span>
            <span v-if="party.contacts.address"><v-icon icon="mdi-map-marker-outline" size="14" />{{ party.contacts.address }}</span>
          </div>
        </div>
        <div class="expert-parties__actions">
          <v-btn icon="mdi-pencil-outline" size="small" variant="text" :aria-label="`Изменить ${party.name}`" @click="openForm(party)" />
          <v-btn icon="mdi-delete-outline" size="small" variant="text" color="error" :aria-label="`Удалить ${party.name}`" :loading="deletingId === party.id" @click="removeParty(party)" />
        </div>
      </article>
    </div>
    <p v-else class="expert-parties__empty">Участники дела пока не добавлены.</p>

    <v-dialog v-model="dialogOpen" max-width="560" v-bind="partyDialogProps">
      <v-card>
        <v-card-title>{{ editingParty ? 'Редактировать участника' : 'Новый участник' }}</v-card-title>
        <v-card-text>
          <v-select v-model="draft.role" :items="roleOptions" label="Роль в деле" variant="outlined" />
          <v-text-field v-model="draft.name" label="Наименование или ФИО" variant="outlined" maxlength="255" />
          <v-text-field v-model="draft.innOgrn" label="ИНН / ОГРН" variant="outlined" maxlength="20" />
          <v-text-field v-model="draft.phone" label="Телефон" variant="outlined" maxlength="64" />
          <v-text-field v-model="draft.email" label="Электронная почта" type="email" variant="outlined" maxlength="255" />
          <v-textarea v-model="draft.address" label="Адрес для связи" variant="outlined" rows="2" maxlength="1000" />
          <v-alert v-if="formError" type="error" variant="tonal" density="compact">{{ formError }}</v-alert>
        </v-card-text>
        <v-card-actions>
          <v-spacer />
          <v-btn :disabled="saving" @click="closePartyDialog">Отмена</v-btn>
          <v-btn color="primary" :loading="saving" @click="saveParty">Сохранить</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </section>
</template>

<script setup lang="ts">
import { useDialogGuard } from '@/composables/useUnsavedGuard'
import { reactive, ref, watch } from 'vue'
import { expertApi, mapExpertApiError } from '../api'
import type { ExpertParty, ExpertPartyContacts, ExpertPartyRole } from '../types'

const props = defineProps<{ projectId: string; parties: ExpertParty[] }>()
const emit = defineEmits<{ (event: 'update:parties', parties: ExpertParty[]): void }>()
const roleOptions: Array<{ title: string; value: ExpertPartyRole }> = [
  { title: 'Истец', value: 'plaintiff' },
  { title: 'Ответчик', value: 'defendant' },
  { title: 'Третье лицо', value: 'third_party' },
  { title: 'Представитель', value: 'representative' },
  { title: 'Заказчик', value: 'customer' },
]
const roleLabels = Object.fromEntries(roleOptions.map(({ title, value }) => [value, title])) as Record<ExpertPartyRole, string>
const parties = ref([...props.parties])
watch(() => props.parties, (value) => { parties.value = [...value] })

const dialogOpen = ref(false)
const saving = ref(false)
const deletingId = ref('')
const listError = ref('')
const formError = ref('')
const editingParty = ref<ExpertParty>()
const draft = reactive({
  role: 'plaintiff' as ExpertPartyRole,
  name: '',
  innOgrn: '',
  phone: '',
  email: '',
  address: '',
})
const { dialogProps: partyDialogProps, requestClose: closePartyDialog } = useDialogGuard(dialogOpen, () => draft)

function openForm(party?: ExpertParty) {
  editingParty.value = party
  draft.role = party?.role ?? 'plaintiff'
  draft.name = party?.name ?? ''
  draft.innOgrn = party?.innOgrn ?? ''
  draft.phone = party?.contacts.phone ?? ''
  draft.email = party?.contacts.email ?? ''
  draft.address = party?.contacts.address ?? ''
  formError.value = ''
  dialogOpen.value = true
}

function makeContacts(): ExpertPartyContacts {
  const contacts: ExpertPartyContacts = {}
  if (draft.phone.trim()) contacts.phone = draft.phone.trim()
  if (draft.email.trim()) contacts.email = draft.email.trim()
  if (draft.address.trim()) contacts.address = draft.address.trim()
  return contacts
}

async function saveParty() {
  if (!draft.name.trim()) {
    formError.value = 'Укажите наименование или ФИО участника.'
    return
  }

  saving.value = true
  formError.value = ''
  try {
    const input = { role: draft.role, name: draft.name.trim(), innOgrn: draft.innOgrn.trim() || undefined, contacts: makeContacts() }
    const saved = editingParty.value
      ? await expertApi.updateParty(editingParty.value.id, input)
      : await expertApi.createParty(props.projectId, input)
    const index = parties.value.findIndex((party) => party.id === saved.id)
    if (index >= 0) parties.value.splice(index, 1, saved)
    else parties.value.push(saved)
    emit('update:parties', [...parties.value])
    dialogOpen.value = false
  } catch (error) {
    formError.value = mapExpertApiError(error).message
  } finally {
    saving.value = false
  }
}

async function removeParty(party: ExpertParty) {
  deletingId.value = party.id
  listError.value = ''
  try {
    await expertApi.deleteParty(party.id)
    parties.value = parties.value.filter((item) => item.id !== party.id)
    emit('update:parties', [...parties.value])
  } catch (error) {
    listError.value = mapExpertApiError(error).message
  } finally {
    deletingId.value = ''
  }
}
</script>

<style scoped>
.expert-parties__heading { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; margin: 20px 0 12px; }
.expert-parties__heading h2 { margin: 0; font-size: .92rem; }
.expert-parties__heading p { margin: 4px 0 0; color: rgba(var(--v-theme-on-surface-variant), .75); font-size: .75rem; }
.expert-parties__list { display: grid; gap: 8px; }
.expert-parties__item { display: flex; justify-content: space-between; gap: 12px; padding: 12px; border-radius: var(--md-sys-shape-corner-medium); background: rgb(var(--v-theme-surface-container-low)); }
.expert-parties__identity { min-width: 0; overflow-wrap: anywhere; }
.expert-parties__identity > span,.expert-parties__identity strong,.expert-parties__identity small { display: block; }
.expert-parties__identity > span { margin-bottom: 3px; color: rgb(var(--v-theme-primary)); font-size: .7rem; font-weight: 700; }
.expert-parties__identity strong { font-size: .84rem; }
.expert-parties__identity small { margin-top: 3px; color: rgba(var(--v-theme-on-surface-variant), .72); font-size: .73rem; }
.expert-parties__contacts { display: grid; gap: 3px; margin-top: 7px; color: rgba(var(--v-theme-on-surface-variant), .82); font-size: .73rem; }
.expert-parties__contacts span { display: flex; align-items: flex-start; gap: 5px; }
.expert-parties__actions { display: flex; align-items: flex-start; flex: 0 0 auto; }
.expert-parties__empty { color: rgba(var(--v-theme-on-surface-variant), .72); font-size: .78rem; }
</style>
