import { makeCenter } from '@/test/fixtures'

import {
  centerToForm,
  emptyCenterForm,
  newCenterForm,
  parseStep,
  plantasCount,
  professionCount,
  resizeRows,
} from './form'

describe('formulario del centro', () => {
  it('convierte la ficha de la API a valores del formulario', () => {
    const form = centerToForm(makeCenter())

    expect(form).toMatchObject({
      nombre_centro: 'Residencia Los Olivos',
      plazas_autorizadas: '50',
      solo_planta_baja: false,
      numero_plantas: '1',
      camas_por_planta: { planta_baja: '20', planta_1: '30' },
      numero_comedores: '1',
      cantidad_medicos: '1',
      medicos: [{ nombre: 'Dra. Sanz', telefono: '', email: '' }],
      cantidad_enfermeros: '',
      horario_dias: ['lunes'],
      superficie_farmacia: '12',
      pharmacy_ids: [10],
      especificar_auto_admin: '',
      tiempo_meses: '',
    })
    expect(form.horario.lunes).toEqual({ inicio: '09:00', fin: '14:00' })
    expect(form.horario.martes).toEqual({ inicio: '', fin: '' })
  })

  it('un centro solo con planta baja activa el interruptor', () => {
    const form = centerToForm(makeCenter({ numero_plantas: 0, camas_por_planta: { planta_baja: 12 } }))

    expect(form).toMatchObject({ solo_planta_baja: true, numero_plantas: '', camas_por_planta: { planta_baja: '12' } })
  })

  it('el alta empieza activa, en España y con la única farmacia visible ya elegida', () => {
    expect(emptyCenterForm()).toMatchObject({
      status: 'active',
      pais: 'España',
      pharmacy_ids: [],
      consentimiento: false,
    })
    expect(newCenterForm([{ id: 10 }]).pharmacy_ids).toEqual([10])
    expect(newCenterForm([{ id: 10 }, { id: 11 }]).pharmacy_ids).toEqual([])
    expect(emptyCenterForm().tipos_centro).not.toBe(emptyCenterForm().tipos_centro)
  })

  it('cuenta plantas solo con un número válido', () => {
    expect(plantasCount({ solo_planta_baja: true, numero_plantas: '7' })).toBe(0)
    expect(plantasCount({ solo_planta_baja: false, numero_plantas: '3' })).toBe(3)
    expect(plantasCount({ solo_planta_baja: false, numero_plantas: '' })).toBeNull()
    expect(plantasCount({ solo_planta_baja: false, numero_plantas: '11' })).toBeNull()
    expect(plantasCount({ solo_planta_baja: false, numero_plantas: '0' })).toBeNull()
  })

  it('la cantidad de profesionales vacía es 0 y las filas se ajustan conservando las que había', () => {
    expect(professionCount('')).toBe(0)
    expect(professionCount('3')).toBe(3)
    expect(professionCount('101')).toBeNull()
    expect(professionCount('dos')).toBeNull()

    const rows = [{ nombre: 'Ana', telefono: '', email: '' }]
    expect(resizeRows(rows, 2)).toEqual([rows[0], { nombre: '', telefono: '', email: '' }])
    expect(resizeRows(rows, 0)).toEqual([])
  })

  it('lee el paso de la URL y si no es válido empieza por el 1', () => {
    expect(parseStep('6')).toBe(6)
    expect(parseStep('8')).toBe(1)
    expect(parseStep(['2'])).toBe(1)
    expect(parseStep(undefined)).toBe(1)
  })
})
