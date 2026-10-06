import { demoRequestUpdateSchema, EDITABLE_DEMO_STATUSES } from './schemas'

describe('demoRequestUpdateSchema', () => {
  it('solo permite estados editables a mano', () => {
    expect(EDITABLE_DEMO_STATUSES).toEqual(['new', 'contacted', 'discarded'])
    expect(demoRequestUpdateSchema.safeParse({ status: 'contacted', internal_notes: '' }).success).toBe(true)
    expect(demoRequestUpdateSchema.safeParse({ status: 'converted', internal_notes: '' }).success).toBe(false)
  })

  it('limita las notas a 5000 caracteres', () => {
    expect(demoRequestUpdateSchema.safeParse({ status: 'new', internal_notes: 'x'.repeat(5001) }).success).toBe(false)
  })
})
