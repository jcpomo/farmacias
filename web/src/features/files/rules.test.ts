import { checkFile, MAX_FILE_BYTES } from './rules'

describe('checkFile', () => {
  it('acepta los tipos permitidos sin importar mayúsculas', () => {
    expect(checkFile({ name: 'receta.PDF', size: 10 })).toBeNull()
    expect(checkFile({ name: 'foto.webp', size: 10 })).toBeNull()
    expect(checkFile({ name: 'hoja.ods', size: 10 })).toBeNull()
  })

  it('rechaza otros tipos y los archivos sin extensión', () => {
    expect(checkFile({ name: 'virus.exe', size: 10 })).toBe('type')
    expect(checkFile({ name: 'LEEME', size: 10 })).toBe('type')
  })

  it('rechaza los que superan 10 MB', () => {
    expect(checkFile({ name: 'grande.pdf', size: MAX_FILE_BYTES })).toBeNull()
    expect(checkFile({ name: 'grande.pdf', size: MAX_FILE_BYTES + 1 })).toBe('size')
  })
})
