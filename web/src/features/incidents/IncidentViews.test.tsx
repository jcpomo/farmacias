import { render, screen } from '@testing-library/react'

import { es } from '@/i18n/es'
import { makeIncident, NO_INCIDENT_ABILITIES } from '@/test/fixtures'

import { IncidentEditView } from './IncidentEditView'
import { NewIncidentView } from './NewIncidentView'
import type { IncidentFormValues } from './schemas'

const useCenterChoices = vi.fn()
const useCenter = vi.fn()
const useIncident = vi.fn()
const formProps = vi.fn()
const idle = { data: undefined, fetchStatus: 'idle' }

vi.mock('@/features/centers/api', () => ({
  useCenterChoices: (enabled: boolean) => useCenterChoices(enabled),
  useCenter: (id: number, enabled: boolean) => useCenter(id, enabled),
}))
vi.mock('./api', () => ({
  useIncident: (id: number, enabled: boolean, options: unknown) => useIncident(id, enabled, options),
}))
vi.mock('./IncidentForm', () => ({
  IncidentForm: (props: { defaultValues: IncidentFormValues; centers?: unknown[] }) => {
    formProps(props)
    return <div>formulario</div>
  },
}))

const t = es.incidents
const centers = (data: { id: number; nombre_centro: string }[]) => ({
  data,
  isPending: false,
  isSuccess: true,
  isError: false,
  error: null,
  refetch: vi.fn(),
})

describe('NewIncidentView', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    useCenter.mockReturnValue(idle)
    vi.useFakeTimers({ now: new Date('2026-10-12T10:00:00Z'), toFake: ['Date'] })
  })
  afterEach(() => vi.useRealTimers())

  const lastDefaults = () => (formProps.mock.lastCall?.[0] as { defaultValues: IncidentFormValues }).defaultValues

  it('usa el centro de la URL si es uno de los visibles, y la fecha de hoy', () => {
    useCenterChoices.mockReturnValue(
      centers([
        { id: 4, nombre_centro: 'A' },
        { id: 5, nombre_centro: 'B' },
      ])
    )
    render(<NewIncidentView initialCenterId={5} />)

    expect(lastDefaults()).toMatchObject({ center_id: '5', incident_date: '2026-10-12' })
  })

  it('si el centro de la URL no está entre los 100 primeros, pide su ficha y lo añade elegido', () => {
    useCenterChoices.mockReturnValue(centers([{ id: 4, nombre_centro: 'A' }]))
    useCenter.mockReturnValue({ data: { id: 150, nombre_centro: 'Residencia 150' }, fetchStatus: 'idle' })
    render(<NewIncidentView initialCenterId={150} />)

    expect(useCenter).toHaveBeenLastCalledWith(150, true)
    expect(lastDefaults().center_id).toBe('150')
    expect((formProps.mock.lastCall?.[0] as { centers: unknown[] }).centers).toEqual([
      { id: 4, nombre_centro: 'A' },
      { id: 150, nombre_centro: 'Residencia 150' },
    ])
  })

  it('ignora un centro de la URL que no ve (404); con un solo centro, ese', () => {
    useCenterChoices.mockReturnValue(centers([{ id: 4, nombre_centro: 'A' }]))
    useCenter.mockReturnValue({ data: undefined, fetchStatus: 'idle', isError: true })
    render(<NewIncidentView initialCenterId={99} />)

    expect(lastDefaults().center_id).toBe('4')
  })

  it('un centro de la URL que ya está en la lista no se vuelve a pedir', () => {
    useCenterChoices.mockReturnValue(centers([{ id: 4, nombre_centro: 'A' }]))
    render(<NewIncidentView initialCenterId={4} />)

    expect(useCenter).toHaveBeenLastCalledWith(4, false)
  })

  it('sin centros visibles, avisa en lugar del formulario', () => {
    useCenterChoices.mockReturnValue(centers([]))
    render(<NewIncidentView initialCenterId={null} />)

    expect(screen.getByText(t.noCenters)).toBeInTheDocument()
    expect(screen.queryByText('formulario')).not.toBeInTheDocument()
  })
})

describe('IncidentEditView', () => {
  it('sin abilities.update explica que no se puede editar y enlaza a la ficha', () => {
    useIncident.mockReturnValue({
      data: makeIncident({ abilities: NO_INCIDENT_ABILITIES }),
      isPending: false,
      error: null,
      refetch: vi.fn(),
    })
    render(<IncidentEditView id={12} />)

    expect(screen.getByText(t.notEditable)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: t.backToDetail })).toHaveAttribute('href', '/incidencias/12')
  })

  it('con abilities.update pinta el formulario con el título de edición, sin refrescar al volver a la pestaña', () => {
    useIncident.mockReturnValue({ data: makeIncident(), isPending: false, error: null, refetch: vi.fn() })
    render(<IncidentEditView id={12} />)

    expect(useIncident).toHaveBeenCalledWith(12, true, { refetchOnWindowFocus: false })

    expect(screen.getByRole('heading', { level: 1, name: t.editTitle('INC-2026-0003') })).toBeInTheDocument()
    expect(screen.getByText('formulario')).toBeInTheDocument()
  })

  it('si falla un refresco con la ficha ya cargada, el formulario sigue montado', () => {
    useIncident.mockReturnValue({ data: makeIncident(), isPending: false, error: new Error('red'), refetch: vi.fn() })
    render(<IncidentEditView id={12} />)

    expect(screen.getByText('formulario')).toBeInTheDocument()
  })
})
