import { availableBillingActions } from './billingActions'

const t = (billing_status: string) => ({ billing_status }) as Parameters<typeof availableBillingActions>[0]

describe('availableBillingActions', () => {
  it.each([
    ['trialing', ['extendTrial', 'makeComplimentary', 'editLimits']],
    ['active', ['makeComplimentary']],
    ['past_due', ['makeComplimentary']],
    ['expired', ['extendTrial', 'makeComplimentary', 'postponePurge', 'purge']],
    ['complimentary', ['restartTrial', 'editLimits']],
  ])('%s → %j', (status, expected) => {
    expect(availableBillingActions(t(status))).toEqual(expected)
  })
})
