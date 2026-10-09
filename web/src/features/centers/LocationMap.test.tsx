import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { act, type ReactNode } from 'react'

import { LocationMap, OSM_ATTRIBUTION, OSM_TILES } from './LocationMap'

type ClickEvent = { latlng: { lat: number; lng: number } }

const setView = vi.fn()
const mapEvents: { click?: (event: ClickEvent) => void } = {}

vi.mock('leaflet', () => ({ divIcon: () => ({}) }))
vi.mock('react-leaflet', () => ({
  MapContainer: ({ children }: { children: ReactNode }) => <div data-testid="map">{children}</div>,
  TileLayer: ({ url, attribution }: { url: string; attribution: string }) => (
    <div data-testid="tiles" data-url={url} data-attribution={attribution} />
  ),
  Marker: ({
    draggable,
    eventHandlers,
  }: {
    draggable?: boolean
    eventHandlers?: { dragend?: (event: { target: { getLatLng: () => { lat: number; lng: number } } }) => void }
  }) => (
    <button
      type="button"
      data-draggable={String(draggable)}
      onClick={() => eventHandlers?.dragend?.({ target: { getLatLng: () => ({ lat: 39.5, lng: -0.4 }) } })}
    >
      marcador
    </button>
  ),
  useMap: () => ({ setView, getZoom: () => 6 }),
  useMapEvents: (handlers: typeof mapEvents) => {
    Object.assign(mapEvents, handlers)

    return null
  },
}))

describe('LocationMap', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    delete mapEvents.click
  })

  it('usa las teselas de OpenStreetMap con su atribución', () => {
    render(<LocationMap position={null} editable={false} label="Mapa" />)

    expect(screen.getByRole('region', { name: 'Mapa' })).toBeInTheDocument()
    expect(screen.getByTestId('tiles')).toHaveAttribute('data-url', OSM_TILES)
    expect(screen.getByTestId('tiles').getAttribute('data-attribution')).toContain('OpenStreetMap')
    expect(OSM_ATTRIBUTION).toContain('https://www.openstreetmap.org/copyright')
    expect(screen.queryByRole('button', { name: 'marcador' })).not.toBeInTheDocument()
  })

  it('al editar coloca el punto con un clic y al arrastrar el marcador', async () => {
    const onChange = vi.fn()
    render(<LocationMap position={{ lat: 39.47, lng: -0.376 }} editable onChange={onChange} label="Mapa" />)

    act(() => mapEvents.click?.({ latlng: { lat: 40, lng: -3 } }))
    expect(onChange).toHaveBeenCalledWith({ lat: 40, lng: -3 })

    expect(screen.getByRole('button', { name: 'marcador' })).toHaveAttribute('data-draggable', 'true')
    await userEvent.click(screen.getByRole('button', { name: 'marcador' }))
    expect(onChange).toHaveBeenLastCalledWith({ lat: 39.5, lng: -0.4 })
  })

  it('en solo lectura no atiende clics ni arrastres y centra el mapa en el punto', () => {
    render(<LocationMap position={{ lat: 39.47, lng: -0.376 }} editable={false} label="Mapa" />)

    expect(mapEvents.click).toBeUndefined()
    expect(screen.getByRole('button', { name: 'marcador' })).toHaveAttribute('data-draggable', 'false')
    expect(setView).toHaveBeenCalledWith([39.47, -0.376], 15)
  })
})
