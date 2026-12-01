// @vitest-environment jsdom
// Файлы цен должны уходить формой: общий клиент по умолчанию шлёт JSON и превращал
// форму с файлом в {"file":{}} — сервер файл не получал.
import type { AxiosAdapter } from 'axios'
import { afterAll, beforeEach, describe, expect, it } from 'vitest'

import api from './axios'
import { createOperationObservation } from './operationPriceObservations'
import { createExtraction, listSheetNames } from './priceExtractions'
import { createPriceImportFromFile, previewPriceImport } from './priceImports'

const sent: Array<{ url?: string; data: unknown; contentType: string }> = []
const originalAdapter = api.defaults.adapter
const capture: AxiosAdapter = async (config) => {
  sent.push({ url: config.url, data: config.data, contentType: String(config.headers.getContentType() ?? '') })
  return { data: { extraction: {}, sheets: [] }, status: 200, statusText: 'OK', headers: {}, config }
}

const file = () => new File(['name;price'], 'price.csv', { type: 'text/csv' })

/** Тело запроса — форма, в которой остался сам файл. */
function expectUploadedFile(field: string): void {
  expect(sent).toHaveLength(1)
  const { data, contentType } = sent[0]!
  expect(data).toBeInstanceOf(FormData)
  expect(contentType).not.toContain('application/json')
  expect(((data as FormData).get(field) as File).name).toBe('price.csv')
}

describe('price file uploads', () => {
  beforeEach(() => {
    sent.length = 0
    api.defaults.adapter = capture
  })

  afterAll(() => {
    api.defaults.adapter = originalAdapter
  })

  it('would lose the file without removing the JSON content type', async () => {
    const form = new FormData()
    form.append('file', file())

    await api.post('/api/price-imports', form)

    expect(sent[0]!.data).toBe('{"file":{}}')
  })

  it('sends the price import preview and creation as a form', async () => {
    const form = new FormData()
    form.append('file', file())

    await previewPriceImport(form)
    expectUploadedFile('file')

    sent.length = 0
    await createPriceImportFromFile(form)
    expectUploadedFile('file')
    expect(sent[0]!.url).toBe('/api/price-imports')
  })

  it('sends the evidence file of a manually added operation price', async () => {
    await createOperationObservation(7, {
      organization_name: 'ООО Цех',
      price: 150,
      source_unit: 'м²',
      visibility: 'shared',
      files: [file()],
    })

    expectUploadedFile('files[]')
    expect((sent[0]!.data as FormData).get('organization_name')).toBe('ООО Цех')
  })

  it('sends files for recognition and sheet names as a form', async () => {
    await createExtraction([file()], 2)
    expectUploadedFile('files[]')
    expect((sent[0]!.data as FormData).get('sheet_index')).toBe('2')

    sent.length = 0
    await listSheetNames(file())
    expectUploadedFile('file')
  })
})
