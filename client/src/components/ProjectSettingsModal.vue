<template>
  <div>
    <!-- Unsaved changes confirmation dialog -->
    <v-dialog v-model="showUnsavedDialog" max-width="400" :z-index="1500">
      <v-card>
        <v-card-title class="text-subtitle-1 font-weight-bold pa-4">Несохранённые изменения</v-card-title>
        <v-card-text class="px-4 pb-2">
          В настройках проекта есть несохранённые изменения. Что сделать?
        </v-card-text>
        <v-card-actions class="pa-4 pt-2 gap-2 md3-actions-row">
          <v-btn variant="text" @click="showUnsavedDialog = false">Остаться</v-btn>
          <v-spacer />
          <v-btn variant="outlined" color="error" @click="discardAndClose">Отменить изменения</v-btn>
          <v-btn variant="flat" color="primary" :loading="isSaving" @click="saveAndClose">Сохранить и выйти</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Coefficient description dialog -->
    <v-dialog v-model="coefficientDescriptionDialog" max-width="600" :z-index="1400">
      <v-card>
        <v-card-title class="pa-4">Редактировать описание для {{ getCoefficientTypeLabel() }}</v-card-title>
        <v-card-text class="px-4 pb-2 md3-form-stack">
          <v-text-field
            v-model="coefficientDescriptionForm.title"
            label="Заголовок"
            variant="outlined"
            placeholder="Например: Причина использования коэффициента"
            counter="200"
            maxlength="200"
          />
          <v-textarea
            v-model="coefficientDescriptionForm.text"
            label="Описание"
            variant="outlined"
            rows="6"
            placeholder="Описание коэффициента для отчёта"
            counter="2000"
            maxlength="2000"
            @paste="onPasteCoefficientDescription"
          />
        </v-card-text>
        <v-card-actions class="pa-4 pt-2 md3-actions-row">
          <v-spacer />
          <v-btn variant="text" @click="closeCoefficientDescriptionDialog">Отменить</v-btn>
          <v-btn color="primary" variant="flat" @click="saveCoefficientDescription">Сохранить</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Main settings modal -->
    <v-dialog
      :model-value="modelValue"
      :fullscreen="isMobile"
      :max-width="isMobile ? undefined : 1100"
      persistent
      :scrim="true"
      :z-index="1300"
      class="psm-dialog"
      @keydown.esc="handleEscKey"
    >
      <v-card class="psm-card" :class="isMobile ? 'psm-card--mobile' : null" :rounded="isMobile ? '0' : 'lg'">
        <!-- psm-layout is a plain div that owns the flex column context.
             Keeps Vuetify v-card internals (ripple overlay, variant classes)
             out of the flex distribution chain. Mirrors AccountSettingsDialog. -->
        <div class="psm-layout">
          <!-- Header -->
          <div class="psm-header d-flex align-center justify-space-between px-5 py-3 border-b flex-shrink-0">
          <span class="text-subtitle-1 font-weight-bold">Настройки проекта</span>
          <div class="d-flex align-center gap-2">
            <v-tooltip location="bottom">
              <template #activator="{ props }">
                <v-btn
                  icon
                  variant="text"
                  size="small"
                  v-bind="props"
                  @click="loadUserDefaults"
                  :loading="isLoadingDefaults"
                >
                  <v-icon>mdi-download</v-icon>
                </v-btn>
              </template>
              <div style="max-width: 260px;">
                Загрузить дефолты из личных настроек.<br>
                <span class="text-caption" style="opacity:.75;">Нормо-часы и цены операций не затрагиваются.</span>
              </div>
            </v-tooltip>
            <v-btn icon variant="text" size="small" @click="handleCloseRequest">
              <v-icon>mdi-close</v-icon>
            </v-btn>
          </div>
        </div>

        <!-- Body + Footer: SettingsShell handles sidebar/tabs/content, footer slot handles actions -->
        <div class="psm-body">
          <SettingsShell
            :sections="settingsSections"
            v-model="activeSettingsSection"
            :is-mobile="isMobile"
            :nav-width="220"
          >
            <v-form class="md3-section-stack">
              <!-- Section 0: Основное -->
              <div v-if="activeSettingsSection === 0" class="psm-section md3-section-stack">
                <div class="psm-section-title">Основное</div>
                <div class="psm-section-hint">Базовые сведения о проекте (дела), объекте и эксперте</div>
                <v-card variant="outlined" class="psm-content-card">
                  <v-card-text>
                    <v-row dense>
                      <v-col cols="12" md="6">
                        <v-text-field v-model="projectData.number" label="№ дела" />
                      </v-col>
                      <v-col cols="12" md="6">
                        <v-text-field v-model="projectData.expert_name" label="ФИО эксперта" />
                      </v-col>
                      <v-col cols="12">
                        <v-text-field v-model="projectData.address" label="Адрес объекта" />
                      </v-col>
                    </v-row>
                  </v-card-text>
                </v-card>

                <div class="psm-section-title mt-6">Методика и регион</div>
                <div class="psm-section-hint">Влияет на расчёт ставок по профилям нормируемых работ</div>
                <v-card variant="outlined" class="psm-content-card">
                  <v-card-text>
                    <v-row dense>
                      <v-col cols="12" md="6">
                        <v-autocomplete
                          v-model="projectData.region_id"
                          :items="regions"
                          item-title="name"
                          item-value="id"
                          label="Регион"
                          clearable
                          density="compact"
                          hint="Используется для расчёта ставок по профилям"
                          :menu-props="{ maxHeight: 300 }"
                        />
                        <div v-if="!projectData.region_id" class="text-warning text-caption mt-2 d-flex align-center" style="gap: 6px;">
                          <v-icon size="small">mdi-alert-circle-outline</v-icon>
                          <span>Регион не выбран. Ставки будут расчитаны по умолчанию.</span>
                        </div>
                      </v-col>
                    </v-row>
                  </v-card-text>
                </v-card>
              </div>

              <!-- Section 1: Коэффициенты -->
              <div v-if="activeSettingsSection === 1" class="psm-section md3-section-stack">
                <div class="psm-section-title">Коэффициенты</div>
                <div class="psm-section-hint">Применяются при расчёте стоимости материалов</div>
                <v-card variant="outlined" class="psm-content-card">
                  <v-card-text>
                    <v-row dense>
                      <v-col cols="12" md="6">
                        <v-text-field
                          v-model.number="projectData.waste_coefficient"
                          label="Коэффициент обрезков"
                          type="number"
                          min="1"
                          step="0.01"
                          hint="1.00 = без изменения"
                          persistent-hint
                        />
                      </v-col>
                      <v-col cols="12" md="6">
                        <v-text-field
                          v-model.number="projectData.repair_coefficient"
                          label="Ремонтный коэффициент"
                          type="number"
                          min="1"
                          step="0.01"
                          hint="1.00 = без изменения"
                          persistent-hint
                        />
                      </v-col>
                    </v-row>

                    <v-divider class="my-4" />

                    <div class="mb-3">
                      <div class="md3-inline-settings-row">
                        <span class="text-subtitle-2 psm-mode-label" :class="{ 'psm-mode-label--active': !projectData.use_area_calc_mode }">Расчёт по листам</span>
                        <v-switch v-model="projectData.use_area_calc_mode" hide-details density="compact" color="primary" />
                        <span class="text-subtitle-2 psm-mode-label" :class="{ 'psm-mode-label--active': projectData.use_area_calc_mode }">Расчёт по площади</span>
                      </div>
                      <div class="text-caption text-grey mt-2">Влияет на таблицу материалов и итоговую стоимость</div>
                    </div>
                  </v-card-text>
                </v-card>
              </div>

              <!-- Section 2: Материалы -->
              <div v-if="activeSettingsSection === 2" class="psm-section md3-section-stack">
                <div class="psm-section-title">Материалы по умолчанию</div>
                <div class="psm-section-hint">Подставляются при добавлении новых позиций</div>
                <v-card variant="outlined" class="psm-content-card">
                  <v-card-text>
                    <v-row dense>
                      <v-col cols="12" md="6">
                        <v-autocomplete
                          v-model="projectData.default_plate_material_id"
                          :items="materials.filter(m => m.type === 'plate')"
                          item-title="name"
                          item-value="id"
                          label="Плитный материал"
                          clearable
                          density="compact"
                        />
                      </v-col>
                      <v-col cols="12" md="6">
                        <v-autocomplete
                          v-model="projectData.default_edge_material_id"
                          :items="materials.filter(m => m.type === 'edge')"
                          item-title="name"
                          item-value="id"
                          label="Кромочный материал"
                          clearable
                          density="compact"
                        />
                      </v-col>
                    </v-row>
                  </v-card-text>
                </v-card>

                <v-card variant="outlined" class="psm-content-card mt-4">
                  <v-card-text>
                    <div class="psm-section-title mb-1">Актуальность подтверждения цены</div>
                    <div class="psm-section-hint mb-3">Срок, в течение которого подтверждение цены считается действительным</div>
                    <v-text-field
                      v-model.number="projectData.price_confirmation_freshness_days"
                      label="Срок актуальности, дней"
                      type="number"
                      min="1"
                      max="365"
                      step="1"
                      density="compact"
                      hint="По умолчанию 7 дней"
                      persistent-hint
                      style="max-width: 200px;"
                    />
                  </v-card-text>
                </v-card>

                <v-card variant="outlined" class="psm-content-card mt-4">
                  <v-card-text>
                    <div class="psm-section-title mb-1">Припуски фасадов</div>
                    <div class="psm-section-hint mb-3">Применяются в форме новой фасадной позиции при включённом вычитании припуска</div>
                    <v-row dense>
                      <v-col cols="12" md="6">
                        <v-text-field
                          v-model.number="projectData.facade_width_allowance_mm"
                          label="Припуск по ширине"
                          type="number"
                          min="0"
                          max="1000"
                          step="1"
                          suffix="мм"
                          density="compact"
                        />
                      </v-col>
                      <v-col cols="12" md="6">
                        <v-text-field
                          v-model.number="projectData.facade_height_allowance_mm"
                          label="Припуск по высоте"
                          type="number"
                          min="0"
                          max="1000"
                          step="1"
                          suffix="мм"
                          density="compact"
                        />
                      </v-col>
                    </v-row>
                  </v-card-text>
                </v-card>
              </div>

              <!-- Section 3: Отходы -->
              <div v-if="activeSettingsSection === 3" class="psm-section md3-section-stack">
                <div class="psm-section-title">Коэффициенты отходов</div>
                <div class="psm-section-hint">Специфичные коэффициенты для каждого типа материала</div>
                <v-card variant="outlined" class="psm-content-card">
                  <v-card-text>
                    <div class="psm-waste-list">
                      <!-- Плитные -->
                      <div class="psm-waste-row md3-inline-settings-row">
                        <span class="text-subtitle-2 font-weight-bold psm-waste-label">Плитные</span>
                        <v-text-field
                          v-model.number="projectData.waste_plate_coefficient"
                          type="number"
                          step="0.01"
                          min="1"
                          density="compact"
                          hide-details
                          class="psm-waste-field"
                          :placeholder="String(projectData.waste_coefficient || 1.2)"
                        />
                        <v-switch v-model="projectData.apply_waste_to_plate" hide-details density="compact" color="#86e975" label="Применять" class="psm-waste-toggle" />
                        <v-switch
                          v-model="projectData.show_waste_plate_description"
                          :disabled="!projectData.waste_plate_description?.title && !projectData.waste_plate_description?.text"
                          hide-details
                          density="compact"
                          color="#86e975"
                          label="В отчёте"
                          class="psm-waste-toggle"
                        />
                        <div class="psm-waste-spacer" />
                        <v-btn size="small" variant="outlined" @click="openCoefficientDescriptionDialog('plate')" class="psm-waste-action">
                          <v-icon size="small" class="mr-1">mdi-pencil</v-icon>Описание
                        </v-btn>
                      </div>

                      <!-- Кромка -->
                      <div class="psm-waste-row md3-inline-settings-row">
                        <span class="text-subtitle-2 font-weight-bold psm-waste-label">Кромка</span>
                        <v-text-field
                          v-model.number="projectData.waste_edge_coefficient"
                          type="number"
                          step="0.01"
                          min="1"
                          density="compact"
                          hide-details
                          class="psm-waste-field"
                          :placeholder="String(projectData.waste_coefficient || 1.1)"
                        />
                        <v-switch v-model="projectData.apply_waste_to_edge" hide-details density="compact" color="#86e975" label="Применять" class="psm-waste-toggle" />
                        <v-switch
                          v-model="projectData.show_waste_edge_description"
                          :disabled="!projectData.waste_edge_description?.title && !projectData.waste_edge_description?.text"
                          hide-details
                          density="compact"
                          color="#86e975"
                          label="В отчёте"
                          class="psm-waste-toggle"
                        />
                        <div class="psm-waste-spacer" />
                        <v-btn size="small" variant="outlined" @click="openCoefficientDescriptionDialog('edge')" class="psm-waste-action">
                          <v-icon size="small" class="mr-1">mdi-pencil</v-icon>Описание
                        </v-btn>
                      </div>

                      <!-- Операции -->
                      <div class="psm-waste-row md3-inline-settings-row">
                        <span class="text-subtitle-2 font-weight-bold psm-waste-label">Операции</span>
                        <v-text-field
                          v-model.number="projectData.waste_operations_coefficient"
                          type="number"
                          step="0.01"
                          min="1"
                          density="compact"
                          hide-details
                          class="psm-waste-field"
                          :placeholder="String(projectData.waste_coefficient || 1.0)"
                        />
                        <v-switch v-model="projectData.apply_waste_to_operations" hide-details density="compact" color="#86e975" label="Применять" class="psm-waste-toggle" />
                        <v-switch
                          v-model="projectData.show_waste_operations_description"
                          :disabled="!projectData.waste_operations_description?.title && !projectData.waste_operations_description?.text"
                          hide-details
                          density="compact"
                          color="#86e975"
                          label="В отчёте"
                          class="psm-waste-toggle"
                        />
                        <div class="psm-waste-spacer" />
                        <v-btn size="small" variant="outlined" @click="openCoefficientDescriptionDialog('operations')" class="psm-waste-action">
                          <v-icon size="small" class="mr-1">mdi-pencil</v-icon>Описание
                        </v-btn>
                      </div>
                    </div>
                  </v-card-text>
                </v-card>
              </div>

              <!-- Section 4: Справочные блоки -->
              <div v-if="activeSettingsSection === 4" class="psm-section md3-section-stack">
                <div class="psm-section-title">Справочные блоки сметы</div>
                <div class="psm-section-hint">Дополнительные текстовые блоки в конце PDF-отчёта</div>

                <div class="mb-4">
                  <v-btn
                    v-if="!projectData.text_blocks || projectData.text_blocks.length < 10"
                    prepend-icon="mdi-plus"
                    color="secondary"
                    variant="outlined"
                    size="small"
                    @click="addTextBlock"
                  >
                    Добавить блок ({{ projectData.text_blocks ? projectData.text_blocks.length : 0 }}/10)
                  </v-btn>
                  <div v-else class="text-caption text-warning d-flex align-center gap-1">
                    <v-icon size="small">mdi-alert-circle-outline</v-icon>
                    <span>Достигнут максимум (10 блоков)</span>
                  </div>
                </div>

                <div v-if="projectData.text_blocks && projectData.text_blocks.length > 0" class="mb-4">
                  <div v-for="(block, index) in projectData.text_blocks" :key="index" class="mb-3">
                    <v-card variant="outlined">
                      <v-card-text>
                        <div class="d-flex align-center justify-space-between mb-2">
                          <div class="d-flex align-center gap-2">
                            <span class="text-caption font-weight-bold">Блок {{ index + 1 }}</span>
                            <v-chip
                              size="small"
                              :variant="block.enabled !== false ? 'tonal' : 'outlined'"
                              :color="block.enabled !== false ? 'success' : 'default'"
                            >
                              {{ block.enabled !== false ? 'Включен' : 'Отключен' }}
                            </v-chip>
                            <v-switch v-model="block.enabled" hide-details density="compact" color="primary" title="Включить/выключить блок в отчёте" />
                          </div>
                          <div class="d-flex gap-1">
                            <v-btn v-if="index > 0" icon size="x-small" color="info" variant="text" @click="moveTextBlockUp(index)" title="Переместить вверх">
                              <v-icon size="small">mdi-arrow-up</v-icon>
                            </v-btn>
                            <v-btn v-if="index < (projectData.text_blocks?.length || 0) - 1" icon size="x-small" color="info" variant="text" @click="moveTextBlockDown(index)" title="Переместить вниз">
                              <v-icon size="small">mdi-arrow-down</v-icon>
                            </v-btn>
                            <v-btn icon size="x-small" color="error" variant="text" @click="removeTextBlock(index)" title="Удалить блок">
                              <v-icon size="small">mdi-delete</v-icon>
                            </v-btn>
                          </div>
                        </div>
                        <v-text-field
                          v-model="block.title"
                          label="Заголовок блока"
                          variant="outlined"
                          density="compact"
                          placeholder="Например: Общие примечания, Гарантия"
                          counter="100"
                          maxlength="100"
                          class="mb-2"
                          :disabled="block.enabled === false"
                        />
                        <RichTextEditor
                          v-model="block.text"
                          label="Текст блока"
                          placeholder="Введите текст (максимум 10000 символов)"
                          :disabled="block.enabled === false"
                        />
                      </v-card-text>
                    </v-card>
                  </div>
                </div>
              </div>

              <div v-if="activeSettingsSection === 5" class="psm-section md3-section-stack">
                <div class="psm-section-title">Цены материалов</div>
                <div class="psm-section-hint">Порядок влияет на предложение основания и первое закрепление цены. Уже закреплённая цена действует до её явной смены.</div>

                <v-card variant="outlined" class="psm-content-card">
                  <v-card-text>
                    <div class="psm-section-title mb-1">Порядок источников</div>
                    <v-list density="compact" class="mb-3">
                      <v-list-item v-for="(source, index) in projectData.price_policy.sources" :key="source">
                        <template #prepend>
                          <span class="text-caption text-medium-emphasis mr-3">{{ index + 1 }}</span>
                        </template>
                        <v-list-item-title>{{ pricePolicySourceLabels[source] }}</v-list-item-title>
                        <template #append>
                          <v-btn icon="mdi-chevron-up" size="small" variant="text" :disabled="index === 0" :aria-label="`Поднять ${pricePolicySourceLabels[source]}`" @click="movePricePolicySource(index, -1)" />
                          <v-btn icon="mdi-chevron-down" size="small" variant="text" :disabled="index === projectData.price_policy.sources.length - 1" :aria-label="`Опустить ${pricePolicySourceLabels[source]}`" @click="movePricePolicySource(index, 1)" />
                          <v-btn icon="mdi-close" size="small" variant="text" :aria-label="`Убрать ${pricePolicySourceLabels[source]}`" @click="removePricePolicySource(index)" />
                        </template>
                      </v-list-item>
                    </v-list>
                    <v-select
                      v-model="newPricePolicySource"
                      :items="availablePricePolicySources"
                      item-title="title"
                      item-value="value"
                      label="Добавить источник"
                      density="compact"
                      clearable
                      hide-details
                      @update:model-value="addPricePolicySource"
                    />
                    <p class="text-caption text-medium-emphasis mt-3 mb-0">
                      Другие подходящие основания можно выбрать вручную в окне закрепления цены.
                    </p>
                  </v-card-text>
                </v-card>

                <v-card variant="outlined" class="psm-content-card mt-4">
                  <v-card-text>
                    <v-row dense>
                      <v-col cols="12" md="6">
                        <v-autocomplete
                          v-model="projectData.region_id"
                          :items="regions"
                          item-title="name"
                          item-value="id"
                          label="Регион цен"
                          clearable
                          density="compact"
                        />
                      </v-col>
                      <v-col cols="12" md="6">
                        <v-text-field
                          v-model="projectData.valuation_date"
                          label="Дата оценки"
                          type="date"
                          clearable
                          density="compact"
                          hint="Пустое значение означает дату расчёта"
                          persistent-hint
                        />
                      </v-col>
                      <v-col cols="12" md="6">
                        <v-text-field
                          v-model.number="projectData.price_policy.max_observation_age_days"
                          label="Срок давности наблюдений, дней"
                          type="number"
                          min="1"
                          max="3650"
                          step="1"
                          density="compact"
                        />
                      </v-col>
                      <v-col cols="12" md="6">
                        <v-switch
                          v-model="projectData.price_policy.region_strict"
                          label="Учитывать только точное совпадение региона"
                          density="compact"
                          color="primary"
                          hide-details
                        />
                      </v-col>
                    </v-row>
                    <v-row dense class="mt-3">
                      <v-col cols="12" md="6">
                        <v-select
                          v-model="projectData.price_policy.aggregation"
                          :items="priceAggregationOptions"
                          item-title="title"
                          item-value="value"
                          label="Метод выбора цены"
                          density="compact"
                        />
                      </v-col>
                      <v-col cols="12" md="6">
                        <v-text-field
                          v-model.number="projectData.price_policy.min_sources"
                          label="Минимум источников"
                          type="number"
                          min="1"
                          step="1"
                          density="compact"
                          hint="При меньшей выборке расчёт помечается предупреждением"
                          persistent-hint
                        />
                      </v-col>
                    </v-row>
                    <p class="text-caption text-medium-emphasis mb-0">
                      Один источник выбирается по порядку списка. Медиана, минимум и среднее агрегируют все подходящие основания из перечня политики.
                    </p>
                    <v-switch
                      v-model="projectData.price_policy.indexation_enabled"
                      label="Разрешить индексацию цен материалов на дату оценки"
                      density="compact"
                      color="primary"
                      hide-details
                    />
                  </v-card-text>
                </v-card>

                <div class="psm-section-title mt-6">Цены операций</div>
                <div class="psm-section-hint">
                  Цена операции считается по базе цен: ценам организаций с подтверждением (прайс, ссылка или скриншот).
                  Если подходящей цены нет, используется прежний способ и строка помечается «не обоснована базой цен».
                </div>

                <v-card variant="outlined" class="psm-content-card">
                  <v-card-text>
                    <v-switch
                      v-model="projectData.operation_price_policy.enabled"
                      label="Считать цены операций по базе цен"
                      density="compact"
                      color="primary"
                      hide-details
                    />
                    <p v-if="!projectData.operation_price_policy.enabled" class="text-caption text-medium-emphasis mt-2 mb-0">
                      Сейчас цены операций считаются прежним способом: прайс проекта, выбранная цена операции, последний прайс вашего поставщика.
                    </p>

                    <template v-if="projectData.operation_price_policy.enabled">
                      <div class="psm-section-title mt-4 mb-1">Источники цен</div>
                      <v-list density="compact" class="mb-3">
                        <v-list-item v-for="(source, index) in projectData.operation_price_policy.sources" :key="source">
                          <template #prepend>
                            <span class="text-caption text-medium-emphasis mr-3">{{ index + 1 }}</span>
                          </template>
                          <v-list-item-title>{{ operationPriceSourceLabels[source] }}</v-list-item-title>
                          <template #append>
                            <v-btn icon="mdi-chevron-up" size="small" variant="text" :disabled="index === 0" :aria-label="`Поднять ${operationPriceSourceLabels[source]}`" @click="moveOperationPriceSource(index, -1)" />
                            <v-btn icon="mdi-chevron-down" size="small" variant="text" :disabled="index === projectData.operation_price_policy.sources.length - 1" :aria-label="`Опустить ${operationPriceSourceLabels[source]}`" @click="moveOperationPriceSource(index, 1)" />
                            <v-btn icon="mdi-close" size="small" variant="text" :aria-label="`Убрать ${operationPriceSourceLabels[source]}`" @click="removeOperationPriceSource(index)" />
                          </template>
                        </v-list-item>
                      </v-list>
                      <v-select
                        v-model="newOperationPriceSource"
                        :items="availableOperationPriceSources"
                        item-title="title"
                        item-value="value"
                        label="Добавить источник"
                        density="compact"
                        clearable
                        hide-details
                        class="mb-4"
                        @update:model-value="addOperationPriceSource"
                      />

                      <v-row dense>
                        <v-col cols="12" md="6">
                          <v-select
                            v-model="projectData.operation_price_policy.aggregation"
                            :items="priceAggregationOptions"
                            item-title="title"
                            item-value="value"
                            label="Метод расчёта цены"
                            density="compact"
                          />
                        </v-col>
                        <v-col cols="12" md="6">
                          <v-text-field
                            v-model.number="projectData.operation_price_policy.min_sources"
                            label="Минимум источников"
                            type="number"
                            min="1"
                            step="1"
                            density="compact"
                            hint="При меньшем числе цена помечается предупреждением"
                            persistent-hint
                          />
                        </v-col>
                        <v-col cols="12" md="6">
                          <v-text-field
                            v-model.number="projectData.operation_price_policy.max_observation_age_days"
                            label="Срок актуальности цены, дней"
                            type="number"
                            min="1"
                            max="3650"
                            step="1"
                            density="compact"
                          />
                        </v-col>
                        <v-col cols="12" md="6">
                          <v-text-field
                            v-model.number="operationMaxVariationPercent"
                            label="Допустимый разброс цен, %"
                            type="number"
                            min="1"
                            max="500"
                            step="1"
                            density="compact"
                            hint="Коэффициент вариации; обычно 33%"
                            persistent-hint
                          />
                        </v-col>
                        <v-col cols="12" md="6">
                          <v-switch
                            v-model="projectData.operation_price_policy.region_strict"
                            label="Только цены региона проекта"
                            density="compact"
                            color="primary"
                            hide-details
                          />
                        </v-col>
                        <v-col cols="12" md="6">
                          <v-switch
                            v-model="projectData.operation_price_policy.allow_unverified"
                            label="Разрешить цены без подтверждения и старше срока"
                            density="compact"
                            color="warning"
                            hide-details
                          />
                        </v-col>
                      </v-row>
                      <p class="text-caption text-medium-emphasis mt-3 mb-0">
                        Цена «за лист» пересчитывается в ₽/м² по размеру листа материала детали. Цены без подтверждения при включённом разрешении помечаются в смете.
                      </p>
                    </template>
                  </v-card-text>
                </v-card>
              </div>
            </v-form>

          <template #footer>
            <SettingsShellFooter
              :is-dirty="isDirty"
              :saving="isSaving"
              @save="saveSettings"
              @cancel="handleCloseRequest"
            />
          </template>
          </SettingsShell>
          </div><!-- /psm-body -->
        </div><!-- /psm-layout -->
      </v-card>
    </v-dialog>
  </div>
</template>

<script setup lang="ts">
import { ref, watch, computed, inject } from 'vue'
import { useDisplay } from 'vuetify'
import RichTextEditor from '@/components/notifications/RichTextEditor.vue'
import type { AxiosInstance } from 'axios'
import SettingsShell from '@/components/settings/shell/SettingsShell.vue'
import SettingsShellFooter from '@/components/settings/shell/SettingsShellFooter.vue'

interface Project {
  id: number
  number: string
  expert_name: string
  address: string
  region_id?: number | null
  waste_coefficient: number
  repair_coefficient: number
  use_area_calc_mode?: boolean
  default_plate_material_id?: number | null
  default_edge_material_id?: number | null
  facade_width_allowance_mm?: number | null
  facade_height_allowance_mm?: number | null
  waste_plate_coefficient?: number | null
  waste_edge_coefficient?: number | null
  waste_operations_coefficient?: number | null
  apply_waste_to_plate?: boolean
  apply_waste_to_edge?: boolean
  apply_waste_to_operations?: boolean
  show_waste_plate_description?: boolean
  show_waste_edge_description?: boolean
  show_waste_operations_description?: boolean
  waste_plate_description?: CoefficientDescription | null
  waste_edge_description?: CoefficientDescription | null
  waste_operations_description?: CoefficientDescription | null
  text_blocks?: TextBlock[]
  price_confirmation_freshness_days?: number | null
  valuation_date?: string | null
  price_policy: {
    sources: string[]
    max_observation_age_days: number
    region_strict: boolean
    aggregation: 'single' | 'median' | 'min' | 'mean'
    min_sources: number
    indexation_enabled?: boolean
  }
  operation_price_policy: OperationPricePolicy
  [key: string]: any
}

interface OperationPricePolicy {
  enabled: boolean
  sources: string[]
  max_observation_age_days: number
  region_strict: boolean
  aggregation: 'single' | 'median' | 'min' | 'mean'
  min_sources: number
  allow_unverified: boolean
  max_variation: number
}

interface CoefficientDescription {
  title: string
  text: string
}

interface TextBlock {
  title: string
  text: string
  enabled?: boolean
}

interface Material {
  id: number
  name: string
  type: 'plate' | 'edge' | 'facade' | 'hardware'
}

interface Region {
  id: number
  name: string
}

const props = defineProps<{
  modelValue: boolean
  project: Project
  regions: Region[]
  materials: Material[]
}>()

const emit = defineEmits<{
  'update:modelValue': [value: boolean]
  'saved': [project: Project]
  'cancelled': []
  'error': [error: string]
}>()

const axios = inject<AxiosInstance>('axios')
const { smAndDown } = useDisplay()
const isMobile = computed(() => smAndDown.value)

// Local state
// Server defaults are applied by the API; this fallback keeps old payloads (no policy) on the previous pricing.
const defaultOperationPricePolicy: OperationPricePolicy = {
  enabled: false,
  sources: ['project_price_lists', 'own_observations', 'shared_observations'],
  max_observation_age_days: 90,
  region_strict: false,
  aggregation: 'mean',
  min_sources: 2,
  allow_unverified: false,
  max_variation: 0.33,
}
const projectData = ref<Project>({
  ...JSON.parse(JSON.stringify(props.project)),
  operation_price_policy: {
    ...defaultOperationPricePolicy,
    ...(props.project.operation_price_policy ?? {}),
  },
})
const activeSettingsSection = ref(0)
const isSaving = ref(false)
const isLoadingDefaults = ref(false)
const isDirty = ref(false)
const isSyncing = ref(false)
const showUnsavedDialog = ref(false)

// Coefficient description dialog
const coefficientDescriptionDialog = ref(false)
const editingCoefficientType = ref<'plate' | 'edge' | 'operations' | null>(null)
const coefficientDescriptionForm = ref<CoefficientDescription>({ title: '', text: '' })

const settingsSections = [
  { id: 0, title: 'Основное', icon: 'mdi-folder-settings' },
  { id: 1, title: 'Коэффициенты', icon: 'mdi-tune' },
  { id: 2, title: 'Материалы', icon: 'mdi-package-variant' },
  { id: 3, title: 'Отходы', icon: 'mdi-recycle' },
  { id: 4, title: 'Справочные блоки', icon: 'mdi-text-box-outline' },
  { id: 5, title: 'Цены', icon: 'mdi-currency-rub' },
]

const defaultPricePolicy = {
  sources: ['pinned', 'catalog_reference'],
  max_observation_age_days: 90,
  region_strict: false,
  aggregation: 'single' as const,
  min_sources: 1 as const,
}
const priceAggregationOptions = [
  { value: 'single', title: 'Один источник' },
  { value: 'median', title: 'Медиана' },
  { value: 'min', title: 'Минимум' },
  { value: 'mean', title: 'Среднее' },
]
const pricePolicySourceLabels: Record<string, string> = {
  pinned: 'Уже закреплённая цена',
  project_price_lists: 'Прайсы проекта',
  own_observations: 'Мои наблюдения',
  shared_observations: 'Общие наблюдения',
  catalog_reference: 'Цена каталога',
}
const pricePolicySourceOptions = Object.entries(pricePolicySourceLabels).map(([value, title]) => ({ value, title }))

const operationPriceSourceLabels: Record<string, string> = {
  project_price_lists: 'Прайсы, привязанные к проекту',
  own_observations: 'Мои цены',
  shared_observations: 'Общие цены других пользователей',
}
const operationPriceSourceOptions = Object.entries(operationPriceSourceLabels).map(([value, title]) => ({ value, title }))
const newOperationPriceSource = ref<string | null>(null)
const availableOperationPriceSources = computed(() => operationPriceSourceOptions.filter(
  source => !projectData.value.operation_price_policy.sources.includes(source.value),
))
const operationMaxVariationPercent = computed<number>({
  get: () => Math.round((Number(projectData.value.operation_price_policy?.max_variation) || 0.33) * 100),
  set: (value) => {
    const percent = Number(value)
    projectData.value.operation_price_policy.max_variation = Number.isFinite(percent) && percent > 0 ? percent / 100 : 0.33
  },
})

const addOperationPriceSource = (source: string | null) => {
  if (source && !projectData.value.operation_price_policy.sources.includes(source)) {
    projectData.value.operation_price_policy.sources.push(source)
  }
  newOperationPriceSource.value = null
}

const removeOperationPriceSource = (index: number) => {
  if (projectData.value.operation_price_policy.sources.length > 1) {
    projectData.value.operation_price_policy.sources.splice(index, 1)
  }
}

const moveOperationPriceSource = (index: number, direction: -1 | 1) => {
  const nextIndex = index + direction
  const sources = projectData.value.operation_price_policy.sources
  if (nextIndex < 0 || nextIndex >= sources.length) return
  ;[sources[index], sources[nextIndex]] = [sources[nextIndex]!, sources[index]!]
}
const newPricePolicySource = ref<string | null>(null)
const availablePricePolicySources = computed(() => pricePolicySourceOptions.filter(
  source => !projectData.value.price_policy.sources.includes(source.value),
))

const syncProjectData = (source: Project) => {
  isSyncing.value = true
  projectData.value = JSON.parse(JSON.stringify(source))
  const sources = projectData.value.price_policy?.sources
  projectData.value.price_policy = {
    ...defaultPricePolicy,
    ...(projectData.value.price_policy ?? {}),
    sources: Array.isArray(sources) && sources.length ? sources : [...defaultPricePolicy.sources],
  }
  const operationSources = projectData.value.operation_price_policy?.sources
  projectData.value.operation_price_policy = {
    ...defaultOperationPricePolicy,
    ...(projectData.value.operation_price_policy ?? {}),
    sources: Array.isArray(operationSources) && operationSources.length
      ? operationSources
      : [...defaultOperationPricePolicy.sources],
  }
  projectData.value.valuation_date = projectData.value.valuation_date?.slice(0, 10) ?? null
  isDirty.value = false
  setTimeout(() => { isSyncing.value = false }, 0)
}

const addPricePolicySource = (source: string | null) => {
  if (source && !projectData.value.price_policy.sources.includes(source)) {
    projectData.value.price_policy.sources.push(source)
  }
  newPricePolicySource.value = null
}

const removePricePolicySource = (index: number) => {
  if (projectData.value.price_policy.sources.length > 1) projectData.value.price_policy.sources.splice(index, 1)
}

const movePricePolicySource = (index: number, direction: -1 | 1) => {
  const nextIndex = index + direction
  const sources = projectData.value.price_policy.sources
  if (nextIndex < 0 || nextIndex >= sources.length) return
  ;[sources[index], sources[nextIndex]] = [sources[nextIndex]!, sources[index]!]
}

// Watch parent project changes (only when modal is closed or no pending edits)
watch(() => props.project, (newProject) => {
  if (props.modelValue && isDirty.value) return
  syncProjectData(newProject)
}, { deep: true })

// Reset state when modal opens
watch(() => props.modelValue, (newValue) => {
  if (newValue) {
    activeSettingsSection.value = 0
    syncProjectData(props.project)
  } else {
    isDirty.value = false
    showUnsavedDialog.value = false
  }
})

// Track dirty state
watch(projectData, () => {
  if (!props.modelValue || isSyncing.value) return
  isDirty.value = true
}, { deep: true })

// Close handling
const handleCloseRequest = () => {
  if (isDirty.value) {
    showUnsavedDialog.value = true
  } else {
    closeModal()
  }
}

const handleEscKey = (event: KeyboardEvent) => {
  // Only handle if coefficient dialog is not open
  if (coefficientDescriptionDialog.value || showUnsavedDialog.value) return
  event.preventDefault()
  handleCloseRequest()
}

const closeModal = () => {
  emit('update:modelValue', false)
  emit('cancelled')
}

const discardAndClose = () => {
  showUnsavedDialog.value = false
  closeModal()
}

const saveAndClose = async () => {
  await saveSettings()
  if (!isSaving.value) {
    showUnsavedDialog.value = false
    closeModal()
  }
}

// Save
const saveSettings = async () => {
  if (isSaving.value) return
  isSaving.value = true
  try {
    projectData.value.facade_width_allowance_mm = Number(projectData.value.facade_width_allowance_mm) || 0
    projectData.value.facade_height_allowance_mm = Number(projectData.value.facade_height_allowance_mm) || 0
    emit('saved', projectData.value)
    isDirty.value = false
  } catch (err: any) {
    console.error('Error saving settings:', err)
    emit('error', err.message || 'Ошибка сохранения настроек')
  } finally {
    isSaving.value = false
  }
}

// Load user defaults whitelist
const DEFAULTS_WHITELIST: string[] = [
  'region_id',
  'use_area_calc_mode',
  'waste_coefficient',
  'repair_coefficient',
  'default_plate_material_id',
  'default_edge_material_id',
  'facade_width_allowance_mm',
  'facade_height_allowance_mm',
  'default_expert_name',
  'default_number',
  'waste_plate_coefficient',
  'waste_edge_coefficient',
  'waste_operations_coefficient',
  'apply_waste_to_plate',
  'apply_waste_to_edge',
  'apply_waste_to_operations',
  'waste_plate_description',
  'waste_edge_description',
  'waste_operations_description',
  'show_waste_plate_description',
  'show_waste_edge_description',
  'show_waste_operations_description',
  'text_blocks',
]

const loadUserDefaults = async () => {
  if (!axios) {
    emit('error', 'Ошибка: сервис запросов недоступен')
    return
  }
  isLoadingDefaults.value = true
  try {
    const { data: userSettings } = await axios.get('/api/user/settings')
    for (const key of DEFAULTS_WHITELIST) {
      if (key in userSettings && userSettings[key] != null) {
        ;(projectData.value as any)[key] = userSettings[key]
      }
    }
  } catch (err: any) {
    console.error('Error loading user settings:', err)
    emit('error', err.response?.data?.message || err.message || 'Ошибка загрузки настроек')
  } finally {
    isLoadingDefaults.value = false
  }
}

// Text block handlers
const addTextBlock = () => {
  if (!projectData.value.text_blocks) projectData.value.text_blocks = []
  if (projectData.value.text_blocks.length < 10) {
    projectData.value.text_blocks.push({ title: '', text: '', enabled: true })
  }
}

const removeTextBlock = (index: number) => {
  projectData.value.text_blocks?.splice(index, 1)
}

const moveTextBlockUp = (index: number) => {
  if (projectData.value.text_blocks && index > 0) {
    const arr = projectData.value.text_blocks
    ;[arr[index - 1], arr[index]] = [arr[index]!, arr[index - 1]!]
  }
}

const moveTextBlockDown = (index: number) => {
  if (projectData.value.text_blocks && index < projectData.value.text_blocks.length - 1) {
    const arr = projectData.value.text_blocks
    ;[arr[index], arr[index + 1]] = [arr[index + 1]!, arr[index]!]
  }
}

// Coefficient description handlers
const getCoefficientTypeLabel = () => {
  const labels: Record<string, string> = {
    plate: 'плитных материалов',
    edge: 'кромочных материалов',
    operations: 'операций',
  }
  return labels[editingCoefficientType.value || ''] || ''
}

const openCoefficientDescriptionDialog = (type: 'plate' | 'edge' | 'operations') => {
  editingCoefficientType.value = type
  const descKey = `waste_${type}_description` as keyof Project
  const current = projectData.value[descKey] as CoefficientDescription | null
  coefficientDescriptionForm.value = current
    ? { title: current.title, text: current.text }
    : { title: '', text: '' }
  coefficientDescriptionDialog.value = true
}

const saveCoefficientDescription = () => {
  if (!editingCoefficientType.value) return
  const type = editingCoefficientType.value
  const cleaned = {
    title: coefficientDescriptionForm.value.title.trim(),
    text: cleanText(coefficientDescriptionForm.value.text),
  }
  const descKey = `waste_${type}_description` as keyof Project
  const showKey = `show_waste_${type}_description` as keyof Project
  if (cleaned.title || cleaned.text) {
    ;(projectData.value as any)[descKey] = cleaned
    ;(projectData.value as any)[showKey] = true
  } else {
    ;(projectData.value as any)[descKey] = null
    ;(projectData.value as any)[showKey] = false
  }
  closeCoefficientDescriptionDialog()
}

const closeCoefficientDescriptionDialog = () => {
  coefficientDescriptionDialog.value = false
  editingCoefficientType.value = null
  coefficientDescriptionForm.value = { title: '', text: '' }
}

// Text utilities
const cleanText = (text: string): string => {
  let cleaned = text.replace(/<[^>]*>/g, '')
  cleaned = cleaned
    .replace(/&nbsp;/g, ' ')
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&amp;/g, '&')
  return cleaned
    .split('\n')
    .map(line => line.replace(/[ \t]+/g, ' ').trim())
    .filter(line => line.length > 0)
    .join('\n')
}

const normalizeText = (input: string): string =>
  input
    .replace(/\r\n/g, '\n')
    .replace(/\n{3,}/g, '\n\n')
    .replace(/\u00A0/g, ' ')
    .split('\n')
    .map(line => line.replace(/[ \t]+/g, ' ').trim())
    .filter(line => line.length > 0)
    .join('\n')
    .trim()

const cleanHtmlToText = (html: string): string => {
  try {
    let text = html
    text = text.replace(/<\/?(p|div|br\s*\/?|li|ul|ol|h[1-6])>/gi, '\n')
    text = text.replace(/<a[^>]*>(.*?)<\/a>/gi, '$1')
    text = text.replace(/<[^>]*>/g, '')
    const textarea = document.createElement('textarea')
    textarea.innerHTML = text
    text = textarea.value
    return text.replace(/\r\n/g, '\n').replace(/\n{3,}/g, '\n\n').replace(/[ \t]+/g, ' ').trim()
  } catch {
    return html.replace(/<[^>]*>/g, '').trim()
  }
}

const onPasteCoefficientDescription = (event: ClipboardEvent) => {
  try {
    event.preventDefault()
    const clipboard = event.clipboardData
    if (!clipboard) return
    const htmlData = clipboard.getData('text/html')
    const pasted = htmlData?.trim()
      ? cleanHtmlToText(htmlData)
      : clipboard.getData('text/plain') || ''
    const normalized = normalizeText(pasted)
    const existing = coefficientDescriptionForm.value.text
    coefficientDescriptionForm.value.text = cleanText(
      existing ? `${existing}\n\n${normalized}` : normalized
    )
  } catch (e) {
    console.error('Error during paste:', e)
  }
}
</script>

<style scoped>
/* === Project Settings Modal — all styles scoped under .psm-* namespace === */

/* Dialog card: visual + sizing shell only.
 * No display:flex here — Vuetify's v-card has its own internal rendering
 * pipeline that conflicts when we force flex on it.
 * Height is set here so the card renders at the right size, but the actual
 * flex layout lives in psm-layout below.
 */
.psm-card {
  height: min(740px, calc(100dvh - 48px));
  max-height: calc(100dvh - 48px);
  overflow: hidden;
}

/* Mobile full-screen: card must fill the fullscreen dialog overlay. */
.psm-card--mobile {
  height: 100% !important;
  max-height: 100% !important;
  border-radius: 0 !important;
}

/* Inner layout container — plain HTML div, owns the flex column context.
 * Uses the same viewport-unit height as AccountSettingsDialog.dialog-content:
 *   height: min(740px, calc(100dvh - 48px))
 * Viewport-unit values resolve without needing the parent to have a definite
 * height, so .v-overlay__content { display:flex; min-height:0; no height }
 * does NOT break this — unlike height:100% (percentage) or flex:1 1 0
 * (both require a definite-height flex parent).
 */
.psm-layout {
  height: min(740px, calc(100dvh - 48px));  /* viewport-relative, always resolves */
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

/* Mobile fullscreen: .v-dialog--fullscreen gives .v-overlay__content height:100%
 * of the viewport, so height:100% resolves correctly here. */
.psm-card--mobile .psm-layout {
  height: 100%;
}

/* Shell body wrapper: grows to fill the remaining height after the header.
 * Also acts as the flex column parent for SettingsShell's flex: 1 1 0.
 */
.psm-body {
  flex: 1 1 0;
  min-height: 0;          /* allow shrink below content size */
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

/* Header */
.psm-header {
  min-height: 56px;
  border-bottom: 1px solid rgba(var(--v-theme-on-surface), 0.12);
}

/* Section headings */
.psm-section-title {
  font-size: 14px;
  font-weight: 600;
  margin-bottom: 4px;
}

.psm-section-hint {
  font-size: 12px;
  opacity: 0.65;
  margin-bottom: 12px;
}

.psm-section {
  padding-bottom: 24px;
}

.psm-content-card {
  border: 0 !important;
  border-radius: 0 !important;
  background: transparent !important;
  box-shadow: none !important;
}

.psm-content-card :deep(.v-card-text) {
  padding: 0 !important;
}

.psm-content-card + .psm-content-card {
  padding-top: 16px;
  border-top: 1px solid rgba(var(--v-theme-outline-variant), 0.48);
}

/* Mode toggle labels */
.psm-mode-label {
  opacity: 0.5;
  transition: opacity 0.15s;
}

.psm-mode-label--active {
  opacity: 1;
}

/* Waste rows */
.psm-waste-row {
  padding: 14px 16px;
  border: 1px solid var(--ds-border-color);
  border-radius: var(--ds-radius-16);
  background: rgba(var(--v-theme-surface-container-lowest), 0.8);
}

.psm-waste-label {
  min-width: 92px;
}

.psm-waste-field {
  max-width: 110px;
  flex: 0 0 110px;
}

.psm-waste-list {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.psm-waste-toggle,
.psm-waste-action {
  flex-shrink: 0;
}

.psm-waste-spacer {
  flex: 1 1 auto;
}

/* Footer */

.psm-dirty-indicator {
  min-width: 0;
}

/* Mobile-specific overrides for fullscreen mode */
@media (max-width: 600px) {
  .psm-header {
    padding-top: max(12px, env(safe-area-inset-top));
    padding-left: 16px;
    padding-right: 16px;
  }

  .psm-waste-row {
    flex-wrap: wrap;
  }

  .psm-waste-spacer {
    display: none;
  }

  .psm-waste-field {
    max-width: 100%;
    flex: 1 1 140px;
  }
}
</style>
