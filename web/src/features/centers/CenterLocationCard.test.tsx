import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { GeocodeResult } from '@/lib/api/types'
import { makeCenter } from '@/test/fixtures'

import { CenterLocationCard } from './CenterLocationCard'

type Point = { lat: number; lng: number }

const saveLocation = vi.fn()
const enqueueSnackbar = vi.fn()
const geocode = {
  mutate: vi.fn(),
  reset: vi.fn(),
  data: undefined as GeocodeResult[] | undefined,
  isPending: false,
  isError: false,
  error: null as unknown,
}

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar }) }))
vi.mock('./api', () => ({
  useUpdateCenterLocation: () => ({ mutateAsync: saveLocation, isPending: false }),
  useGeocode: () => geocode,
}))
vi.mock('next/dynamic', () => ({
  default: () =>
    function FakeMap({
      position,
      editable,
      onChange,
    }: {
      position: Point | null
      editable: boolean
      onChange?: (p: Point) => void
    }) {
      return (
        <div>
          <span>{position ? `punto:${position.lat},${position.lng}` : 'sin punto'}</span>
          {editable && (
            <button type="button" onClick={() => onChange?.({ lat: 39.47, lng: -0.37 })}>
              colocar
            </button>
          )}
        </div>
      )
    },
}))

const t = es.centers.location

describe('CenterLocationCard', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    Object.assign(geocode, { data: undefined, isPending: false, isError: false, error: null })
  })

  it('sin ubicación permite añadirla colocando el punto y guardando', async () => {
    saveLocation.mockResolvedValue(makeCenter())
    render(<CenterLocationCard center={makeCenter()} />)

    expect(screen.getByText(t.none)).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: t.add }))

    expect(screen.getByRole('textbox', { name: t.searchLabel })).toHaveValue(
      'Calle Mayor 10, 46001, Valencia, Valencia, España'
    )
    expect(screen.getByRole('button', { name: t.save })).toBeDisabled()

    await userEvent.click(screen.getByRole('button', { name: 'colocar' }))
    await userEvent.click(screen.getByRole('button', { name: t.save }))

    expect(saveLocation).toHaveBeenCalledWith({ latitude: 39.47, longitude: -0.37 })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.saved, { variant: 'success' })
  })

  it('busca la dirección en la API y un resultado coloca el punto', async () => {
    geocode.data = [{ label: 'Calle Mayor 10, Valencia', latitude: 39.4699, longitude: -0.3763 }]
    render(<CenterLocationCard center={makeCenter()} />)

    await userEvent.click(screen.getByRole('button', { name: t.add }))
    await userEvent.click(screen.getByRole('button', { name: t.search }))
    expect(geocode.mutate).toHaveBeenCalledWith('Calle Mayor 10, 46001, Valencia, Valencia, España')

    await userEvent.click(screen.getByRole('button', { name: 'Calle Mayor 10, Valencia' }))
    expect(screen.getByText('punto:39.4699,-0.3763')).toBeInTheDocument()
  })

  it('pulsar Intro dos veces mientras busca lanza una sola petición', async () => {
    const center = makeCenter()
    const { rerender } = render(<CenterLocationCard center={center} />)

    await userEvent.click(screen.getByRole('button', { name: t.add }))
    await userEvent.type(screen.getByRole('textbox', { name: t.searchLabel }), '{Enter}')
    expect(geocode.mutate).toHaveBeenCalledTimes(1)

    geocode.isPending = true
    rerender(<CenterLocationCard center={center} />)
    await userEvent.type(screen.getByRole('textbox', { name: t.searchLabel }), '{Enter}')

    expect(geocode.mutate).toHaveBeenCalledTimes(1)
  })

  it('si el geocodificador no responde, muestra el mensaje de la API', async () => {
    Object.assign(geocode, {
      isError: true,
      error: new ApiError(
        503,
        'GEOCODER_UNAVAILABLE',
        'No se ha podido buscar la dirección. Coloca el punto en el mapa.'
      ),
    })
    render(<CenterLocationCard center={makeCenter()} />)

    await userEvent.click(screen.getByRole('button', { name: t.add }))

    expect(screen.getByRole('alert')).toHaveTextContent('No se ha podido buscar la dirección.')
  })

  it('con ubicación muestra el mapa de solo lectura y permite quitarla', async () => {
    saveLocation.mockResolvedValue(makeCenter())
    render(<CenterLocationCard center={makeCenter({ latitude: 39.4699075, longitude: -0.3762881 })} />)

    expect(screen.getByText('punto:39.4699075,-0.3762881')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'colocar' })).not.toBeInTheDocument()
    expect(screen.getByText(t.coordinates(39.4699075, -0.3762881))).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.remove }))

    expect(saveLocation).toHaveBeenCalledWith({ latitude: null, longitude: null })
    expect(enqueueSnackbar).toHaveBeenCalledWith(t.removed, { variant: 'success' })
  })

  it('sin centers.update es solo lectura', () => {
    render(
      <CenterLocationCard
        center={makeCenter({ can: { update: false, delete: false, manage_documents: false, download_report: false } })}
      />
    )

    expect(screen.getByText(t.none)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.add })).not.toBeInTheDocument()
  })
})
