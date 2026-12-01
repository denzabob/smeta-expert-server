// Загрузка файлов импорта цен. Общий клиент по умолчанию шлёт JSON и превратил бы
// форму с файлом в `{"file":{}}`, поэтому тип содержимого здесь снимается: браузер
// сам отправит multipart/form-data.
import api from '@/api/axios'

const FILE_UPLOAD = { headers: { 'Content-Type': undefined } }

/** Первые строки файла и предложенные колонки; ничего не сохраняет. */
export async function previewPriceImport(form: FormData) {
  const { data } = await api.post('/api/price-imports/preview', form, FILE_UPLOAD)
  return data
}

export async function createPriceImportFromFile(form: FormData) {
  const { data } = await api.post('/api/price-imports', form, FILE_UPLOAD)
  return data
}
