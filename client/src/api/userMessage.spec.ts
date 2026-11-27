import { describe, expect, it } from 'vitest'
import {
  GENERIC_ERROR_MESSAGE,
  NETWORK_ERROR_MESSAGE,
  SERVER_ERROR_MESSAGE,
  isTechnicalMessage,
  safeServerMessage,
  toUserMessage,
} from './userMessage'

const SQL_ERROR =
  "SQLSTATE[42S02]: Base table or view not found: 1146 Table 'smeta_expert.expert_deadline_histories' doesn't exist (Connection: mysql, Host: db, Port: 3306, Database: smeta_expert, SQL: select * from `expert_deadline_histories` where `id` in (1))"

describe('isTechnicalMessage', () => {
  it.each([
    SQL_ERROR,
    'Call to undefined method App\\Models\\Project::foo()',
    'Illuminate\\Database\\QueryException',
    'Undefined array key "price"',
    'Error in /var/www/html/app/Services/X.php on line 12',
    // Laravel ModelNotFoundException на 404 (видели в Эксперте на несуществующем проекте)
    'No query results for model [App\\Models\\Expert\\ExpertProject] 00000000-0000-0000-0000-000000000000',
  ])('распознаёт технический текст: %s', (text) => {
    expect(isTechnicalMessage(text)).toBe(true)
  })

  it.each([
    'Проект не найден.',
    'Название обязательно для заполнения.',
    'Файл превышает лимит хранилища.',
    'The title field is required.',
  ])('пропускает доменный текст: %s', (text) => {
    expect(isTechnicalMessage(text)).toBe(false)
  })

  it('не считает техническим пустое и нестроковое значение', () => {
    expect(isTechnicalMessage('')).toBe(false)
    expect(isTechnicalMessage(undefined)).toBe(false)
    expect(isTechnicalMessage({})).toBe(false)
  })
})

describe('safeServerMessage', () => {
  it('сохраняет доменное сообщение', () => {
    expect(safeServerMessage('Проект не найден.', 404)).toBe('Проект не найден.')
  })

  it('отдаёт приоритет fallback вызывающего кода', () => {
    expect(safeServerMessage(SQL_ERROR, 500, 'Не удалось открыть проект.')).toBe('Не удалось открыть проект.')
    expect(safeServerMessage(undefined, 404, 'Проект не найден.')).toBe('Проект не найден.')
  })

  it('без fallback использует текст по статусу', () => {
    expect(safeServerMessage(SQL_ERROR, 500)).toBe(SERVER_ERROR_MESSAGE)
  })
})

describe('toUserMessage', () => {
  it('скрывает SQL в ответе 500', () => {
    const message = toUserMessage({ response: { status: 500, data: { message: SQL_ERROR } } })
    expect(message).toBe(SERVER_ERROR_MESSAGE)
    expect(message).not.toContain('SQLSTATE')
  })

  it('возвращает текст 422 от сервера', () => {
    expect(toUserMessage({ response: { status: 422, data: { message: 'Укажите название.' } } })).toBe('Укажите название.')
  })

  it('сообщает о сетевой ошибке', () => {
    expect(toUserMessage({ code: 'ERR_NETWORK', message: 'Network Error' })).toBe(NETWORK_ERROR_MESSAGE)
  })

  it('использует fallback для неизвестной ошибки', () => {
    expect(toUserMessage(new Error('boom'))).toBe(GENERIC_ERROR_MESSAGE)
  })
})
