import { beforeEach, describe, expect, it } from 'vitest'
import { confirmAction, confirmState, settleConfirm } from './useConfirm'
import { notificationState, notify, notifyByColor, resetNotificationsForTests } from './useNotify'

describe('useNotify', () => {
  beforeEach(() => resetNotificationsForTests())

  it('ставит уведомления в очередь с тоном и временем показа', () => {
    notify.success('Сохранено')
    notify.error('Не удалось сохранить', { action: { label: 'Повторить', run: () => undefined } })
    expect(notificationState.queue.map((item) => [item.tone, item.text])).toEqual([
      ['success', 'Сохранено'],
      ['error', 'Не удалось сохранить'],
    ])
    expect(notificationState.queue[1]?.action?.label).toBe('Повторить')
    expect(notificationState.queue[1]?.timeout).toBeGreaterThanOrEqual(7000)
  })

  it('не дублирует одинаковое сообщение подряд', () => {
    notify.info('Готово')
    notify.info('Готово')
    expect(notificationState.queue).toHaveLength(1)
  })

  it('переводит цвет старого снэкбара в тон уведомления', () => {
    notifyByColor('a', 'success')
    notifyByColor('b', 'red')
    notifyByColor('c', 'warning')
    notifyByColor('d', 'primary')
    notifyByColor('e')
    expect(notificationState.queue.map((item) => item.tone)).toEqual(['success', 'error', 'warning', 'info', 'info'])
  })

  it('закрывает уведомление по id', () => {
    const id = notify.warning('Внимание')
    notify.dismiss(id)
    expect(notificationState.queue).toHaveLength(0)
  })
})

describe('useConfirm', () => {
  it('возвращает true после подтверждения', async () => {
    const result = confirmAction({ title: 'Удалить запись?', tone: 'danger' })
    expect(confirmState.current?.confirmText).toBe('Удалить')
    settleConfirm(true)
    await expect(result).resolves.toBe(true)
    expect(confirmState.current).toBeNull()
  })

  it('возвращает false после отмены', async () => {
    const result = confirmAction('Продолжить?')
    settleConfirm(false)
    await expect(result).resolves.toBe(false)
  })

  it('отменяет предыдущий запрос при открытии нового', async () => {
    const first = confirmAction('Первый')
    const second = confirmAction('Второй')
    await expect(first).resolves.toBe(false)
    settleConfirm(true)
    await expect(second).resolves.toBe(true)
  })
})
