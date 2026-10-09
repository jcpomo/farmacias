import { makeCenter } from '@/test/fixtures'

import { clearDraft, draftKey, parseDraft, readDraftRaw, saveDraft } from './draft'
import { centerToForm, emptyCenterForm } from './schemas/form'

describe('borrador del asistente', () => {
  beforeEach(() => sessionStorage.clear())
  afterEach(() => vi.restoreAllMocks())

  it('guarda, lee y borra por cliente y usuario', () => {
    const key = draftKey(1, 2)
    const draft = { step: 3 as const, values: centerToForm(makeCenter()) }

    saveDraft(key, draft)
    expect(key).toBe('gesfar.center-draft.1.2')
    expect(parseDraft(readDraftRaw(key))).toEqual(draft)

    clearDraft(key)
    expect(readDraftRaw(key)).toBeNull()
  })

  it('descarta lo que no es un borrador y completa los campos que falten', () => {
    expect(parseDraft(null)).toBeNull()
    expect(parseDraft('no es json')).toBeNull()
    expect(parseDraft(JSON.stringify({ step: 9, values: {} }))).toBeNull()
    expect(parseDraft(JSON.stringify({ step: 2, values: { nombre_centro: 'Olivos' } }))).toEqual({
      step: 2,
      values: { ...emptyCenterForm(), nombre_centro: 'Olivos' },
    })
  })

  it('si el almacenamiento falla, no hay borrador y no se rompe nada', () => {
    vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
      throw new Error('bloqueado')
    })
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('cuota')
    })

    expect(readDraftRaw('x')).toBeNull()
    expect(() => saveDraft('x', { step: 1, values: emptyCenterForm() })).not.toThrow()
  })
})
