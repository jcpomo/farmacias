import { es } from '@/i18n/es'
import { makeCenter, makeCenterOptions } from '@/test/fixtures'

import { centerSummary } from './summary'

const f = es.centers.fields
const valueOf = (sections: ReturnType<typeof centerSummary>, step: number, label: string) =>
  sections.find(section => section.step === step)?.items.find(item => item.label === label)?.value
const labelsOf = (sections: ReturnType<typeof centerSummary>, step: number) =>
  sections.find(section => section.step === step)?.items.map(item => item.label) ?? []

describe('resumen del centro', () => {
  it('pinta las 7 secciones con las etiquetas del catálogo y sí/no reales', () => {
    const sections = centerSummary(makeCenter(), makeCenterOptions())

    expect(sections.map(section => section.title)).toEqual([...es.centers.stepTitles])
    expect(valueOf(sections, 1, f.gestion)).toBe('Privada')
    expect(valueOf(sections, 1, f.servicio_farmacia)).toBe(es.common.no)
    expect(valueOf(sections, 1, f.tipos_centro)).toBe('Residencia')
    expect(valueOf(sections, 3, f.camas('Planta 1'))).toBe('30')
    expect(valueOf(sections, 4, f.rowSummary('Médico', 1))).toBe('Dra. Sanz')
    expect(valueOf(sections, 5, f.horarioDia('Lunes'))).toBe('09:00–14:00')
    expect(valueOf(sections, 6, f.pharmacy_ids)).toBe('Farmacia Centro')
    expect(valueOf(sections, 7, f.info_registro_admin)).toBe('Persona que la ha realizado, Fecha')
  })

  it('no lista los campos que oculta una regla condicional', () => {
    const sections = centerSummary(makeCenter(), makeCenterOptions())

    expect(labelsOf(sections, 2)).not.toContain(f.tipologia_especificar)
    expect(labelsOf(sections, 5)).not.toContain(f.nombre_centro_salud)
    expect(labelsOf(sections, 7)).not.toContain(f.tiempo_meses)
    expect(labelsOf(sections, 4)).not.toContain(f.cantidad(es.centers.professions.enfermero.plural))

    const otros = centerSummary(
      makeCenter({ tipologia: ['otros'], tipologia_especificar: 'Salud mental' }),
      makeCenterOptions()
    )
    expect(valueOf(otros, 2, f.tipologia_especificar)).toBe('Salud mental')
  })

  it('sin catálogo todavía, muestra los slugs y los vacíos como guion', () => {
    const sections = centerSummary(makeCenter({ direccion: null }), undefined)

    expect(valueOf(sections, 1, f.gestion)).toBe('privada')
    expect(valueOf(sections, 1, f.direccion)).toBe(es.common.empty)
  })
})
