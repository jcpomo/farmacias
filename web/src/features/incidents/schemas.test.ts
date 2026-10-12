import { ApiError } from '@/lib/api/errors'
import { makeIncident } from '@/test/fixtures'

import {
  emptyIncidentForm,
  incidentFormSchema,
  incidentToForm,
  remapAttachmentErrors,
  toNewIncidentPayload,
  type IncidentFormValues,
} from './schemas'

const valid = (overrides: Partial<IncidentFormValues> = {}): IncidentFormValues => ({
  ...emptyIncidentForm(4, '2026-10-12'),
  title: 'Nevera sin frío',
  description: '<p>No enfría</p>',
  ...overrides,
})

const issues = (values: IncidentFormValues) =>
  incidentFormSchema.safeParse(values).error?.issues.map(issue => issue.path.join('.')) ?? []

describe('formulario de incidencia', () => {
  beforeEach(() => vi.useFakeTimers({ now: new Date('2026-10-12T10:00:00Z'), toFake: ['Date'] }))
  afterEach(() => vi.useRealTimers())

  it('acepta una incidencia completa de hoy', () => {
    expect(issues(valid())).toEqual([])
  })

  it('exige centro, título y una descripción con texto; la fecha no puede ser futura', () => {
    expect(issues(valid({ center_id: '', title: '  ', description: '<p> </p>', incident_date: '2026-10-13' }))).toEqual(
      ['center_id', 'incident_date', 'title', 'description']
    )
    expect(issues(valid({ incident_date: '12/10/2026' }))).toEqual(['incident_date'])
    expect(issues(valid({ title: 'x'.repeat(161) }))).toEqual(['title'])
  })

  it('una descripción con solo una mención cuenta como texto', () => {
    const mention = '<p><span data-type="mention" data-id="7" data-label="Luis Gil">@Luis Gil</span></p>'

    expect(issues(valid({ description: mention }))).toEqual([])
  })

  it('no admite más de 10 adjuntos', () => {
    const files = Array.from({ length: 11 }, (_, index) => new File(['x'], `f${index}.pdf`))

    expect(issues(valid({ attachments: files }))).toEqual(['attachments'])
  })

  it('el alta lleva el centro como número, el título recortado y los adjuntos', () => {
    const file = new File(['x'], 'parte.pdf')

    expect(toNewIncidentPayload(valid({ title: ' Nevera ', attachments: [file] }))).toEqual({
      center_id: 4,
      incident_date: '2026-10-12',
      title: 'Nevera',
      description: '<p>No enfría</p>',
      attachments: [file],
    })
  })

  it('la edición parte de la ficha sin adjuntos', () => {
    expect(incidentToForm(makeIncident())).toEqual({
      center_id: '4',
      incident_date: '2026-10-12',
      title: 'Nevera de la planta 2 sin frío',
      description: '<p>No enfría desde <strong>anoche</strong>.</p>',
      attachments: [],
    })
  })
})

describe('remapAttachmentErrors', () => {
  it('une en un mensaje los errores de varios archivos', () => {
    const files = [new File(['x'], 'a.exe'), new File(['x'], 'b.exe')]
    const error = new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos', {
      'attachments.0': ['El tipo no está permitido.'],
      'attachments.1': ['El tipo no está permitido.'],
    })

    expect(remapAttachmentErrors(error, files).fieldErrors).toEqual({
      attachments: ['«a.exe»: El tipo no está permitido. «b.exe»: El tipo no está permitido.'],
    })
  })

  it('reúne attachments y attachments.N en un campo, con el nombre del archivo', () => {
    const files = [new File(['x'], 'a.pdf'), new File(['x'], 'b.exe')]
    const error = new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos', {
      title: ['Obligatorio.'],
      'attachments.1': ['El tipo de archivo no está permitido.'],
    })

    expect(remapAttachmentErrors(error, files).fieldErrors).toEqual({
      title: ['Obligatorio.'],
      attachments: ['«b.exe»: El tipo de archivo no está permitido.'],
    })
  })
})
