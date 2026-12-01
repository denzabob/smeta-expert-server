export type CryptoOutcome = 'success' | 'failed' | 'cancelled'
export type CryptoSlot = { operationId: string; slotId: string }
export type CryptoPendingSettlement = { slot: CryptoSlot; outcome: CryptoOutcome }

export type CryptoAccounting = {
  reserve(requestId: string): Promise<{ id: string; slots: { id: string }[] }>
  start(slot: CryptoSlot): Promise<{ start_granted: boolean }>
  settle(slot: CryptoSlot, outcome: CryptoOutcome): Promise<{ charged: boolean }>
  cancel(operationId: string): Promise<void>
}

export async function runCryptoSign<T>(
  accounting: CryptoAccounting,
  requestId: string,
  sign: () => Promise<T>,
  isCurrentAccount: () => boolean,
  onResult: (result: T, settlement: CryptoPendingSettlement) => void,
  onFailure: (settlement: CryptoPendingSettlement) => void,
): Promise<void> {
  const reservation = await accounting.reserve(requestId)
  const slotId = reservation.slots[0]?.id
  if (!slotId) throw new Error('Сервис учёта не вернул слот подписи.')

  const slot = { operationId: reservation.id, slotId }
  try {
    if (!isCurrentAccount()) throw new Error('Учётная запись изменилась.')
    if ((await accounting.start(slot)).start_granted !== true) {
      throw new Error('Этот резерв уже использован. Запустите подписание заново.')
    }
  } catch (error) {
    // Cancel only affects slots that never started, including when a start response got lost.
    await accounting.cancel(slot.operationId).catch(() => undefined)
    throw error
  }

  if (!isCurrentAccount()) {
    onFailure({ slot, outcome: 'cancelled' })
    throw new Error('Учётная запись изменилась.')
  }

  let result: T
  try {
    result = await sign()
  } catch (error) {
    onFailure({ slot, outcome: 'failed' })
    throw error
  }
  onResult(result, { slot, outcome: 'success' })
}
