import { describe, expect, it, vi } from 'vitest'
import { runCryptoSign } from './signOperation'

function fixture() {
  const accounting = {
    reserve: vi.fn().mockResolvedValue({ id: 'reservation', slots: [{ id: 'slot' }] }),
    start: vi.fn().mockResolvedValue({ start_granted: true }),
    settle: vi.fn().mockResolvedValue({ charged: true }),
    cancel: vi.fn().mockResolvedValue(undefined),
  }
  const signature = new Blob(['signature'])
  const sign = vi.fn().mockResolvedValue(signature)
  const current = vi.fn().mockReturnValue(true)
  const onResult = vi.fn()
  const onFailure = vi.fn()
  const run = () => runCryptoSign(accounting, 'request', sign, current, onResult, onFailure)
  return { accounting, signature, sign, current, onResult, onFailure, run }
}

describe('Crypto signing protocol', () => {
  it('reserves and starts before invoking the local provider', async () => {
    const test = fixture()
    await test.run()
    expect(test.accounting.reserve).toHaveBeenCalledWith('request')
    expect(test.accounting.start).toHaveBeenCalledWith({
      operationId: 'reservation',
      slotId: 'slot',
    })
    expect(test.accounting.start.mock.invocationCallOrder[0]).toBeLessThan(
      test.sign.mock.invocationCallOrder[0]!,
    )
    expect(test.onResult).toHaveBeenCalledWith(test.signature, {
      slot: { operationId: 'reservation', slotId: 'slot' },
      outcome: 'success',
    })
    expect(test.accounting.settle).not.toHaveBeenCalled()
  })

  it('does not contact the provider when quota reservation fails', async () => {
    const test = fixture()
    test.accounting.reserve.mockRejectedValue(new Error('QUOTA_EXCEEDED'))
    await expect(test.run()).rejects.toThrow('QUOTA_EXCEEDED')
    expect(test.accounting.start).not.toHaveBeenCalled()
    expect(test.sign).not.toHaveBeenCalled()
  })

  it('does not replay the provider after the API declines a repeated start', async () => {
    const test = fixture()
    test.accounting.start.mockResolvedValue({ start_granted: false })
    await expect(test.run()).rejects.toThrow('Этот резерв уже использован')
    expect(test.accounting.cancel).toHaveBeenCalledWith('reservation')
    expect(test.sign).not.toHaveBeenCalled()
  })

  it('never retries the provider after a lost start response', async () => {
    const test = fixture()
    test.accounting.start.mockRejectedValue(new Error('timeout'))
    await expect(test.run()).rejects.toThrow('timeout')
    expect(test.sign).not.toHaveBeenCalled()
    expect(test.accounting.cancel).toHaveBeenCalledWith('reservation')
  })

  it('returns a failed accounting outcome when the local provider errors', async () => {
    const test = fixture()
    test.sign.mockRejectedValue(new Error('Native error'))
    await expect(test.run()).rejects.toThrow('Native error')
    expect(test.onResult).not.toHaveBeenCalled()
    expect(test.onFailure).toHaveBeenCalledWith({
      slot: { operationId: 'reservation', slotId: 'slot' },
      outcome: 'failed',
    })
  })

  it('does not invoke the provider after the account changes', async () => {
    const test = fixture()
    test.current.mockReturnValueOnce(true).mockReturnValueOnce(false)
    await expect(test.run()).rejects.toThrow('Учётная запись изменилась')
    expect(test.onFailure).toHaveBeenCalledWith({
      slot: { operationId: 'reservation', slotId: 'slot' },
      outcome: 'cancelled',
    })
    expect(test.sign).not.toHaveBeenCalled()
  })
})
