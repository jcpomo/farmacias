import { ApiError } from '@/lib/api/errors'

import { inactiveUserFrom } from './inactive'

describe('inactiveUserFrom', () => {
  it('lee el usuario desactivado del 409', () => {
    const error = new ApiError(409, 'USER_EXISTS_INACTIVE', 'x', {}, { user_id: 5, name: 'Ana López' })

    expect(inactiveUserFrom(error)).toEqual({ userId: 5, name: 'Ana López' })
  })

  it('devuelve null con cualquier otro error o sin datos', () => {
    expect(inactiveUserFrom(new ApiError(409, 'RESOURCE_IN_USE', 'x'))).toBeNull()
    expect(inactiveUserFrom(new ApiError(409, 'USER_EXISTS_INACTIVE', 'x'))).toBeNull()
  })
})
