'use client'

import 'leaflet/dist/leaflet.css'

import { Box } from '@mui/material'
import { divIcon, type LeafletEvent, type Marker as LeafletMarker } from 'leaflet'
import { useEffect } from 'react'
import { MapContainer, Marker, TileLayer, useMap, useMapEvents } from 'react-leaflet'

export type LatLng = { lat: number; lng: number }

export const OSM_TILES = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'
export const OSM_ATTRIBUTION = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'
/** Centro de la península: punto de partida cuando el centro aún no tiene ubicación. */
export const DEFAULT_CENTER: LatLng = { lat: 40.4168, lng: -3.7038 }

// Marcador en SVG: el icono por defecto de Leaflet usa imágenes que el empaquetador no resuelve sin configuración.
const PIN = divIcon({
  className: '',
  html: '<svg xmlns="http://www.w3.org/2000/svg" width="32" height="40" viewBox="0 0 24 30" aria-hidden="true"><path fill="#0F766E" stroke="#fff" stroke-width="1.5" d="M12 1C6.5 1 2 5.4 2 10.8 2 18 12 29 12 29s10-11 10-18.2C22 5.4 17.5 1 12 1z"/><circle cx="12" cy="11" r="3.5" fill="#fff"/></svg>',
  iconSize: [32, 40],
  iconAnchor: [16, 40],
})

function ClickToPlace({ onPlace }: { onPlace: (position: LatLng) => void }) {
  // `wrap()` devuelve la longitud al rango ±180: tras dar la vuelta al mapa, Leaflet la entrega fuera de él.
  useMapEvents({
    click: event => {
      const point = event.latlng.wrap()
      onPlace({ lat: point.lat, lng: point.lng })
    },
  })

  return null
}

/** Centra el mapa en el punto cuando cambia (resultado de la búsqueda, clic o arrastre). */
function FollowPosition({ position }: { position: LatLng | null }) {
  const map = useMap()
  const lat = position?.lat
  const lng = position?.lng

  useEffect(() => {
    if (lat !== undefined && lng !== undefined) map.setView([lat, lng], Math.max(map.getZoom(), 15))
  }, [map, lat, lng])

  return null
}

type Props = {
  position: LatLng | null
  editable: boolean
  onChange?: (position: LatLng) => void
  /** Nombre accesible de la región del mapa. */
  label: string
}

/** Mapa de OpenStreetMap. Importarlo solo con `next/dynamic` y `ssr: false`: Leaflet usa `window` al cargarse. */
export function LocationMap({ position, editable, onChange, label }: Props) {
  const start = position ?? DEFAULT_CENTER

  return (
    <Box
      role="region"
      aria-label={label}
      sx={{ height: 320, borderRadius: 2, overflow: 'hidden', border: 1, borderColor: 'divider' }}
    >
      <MapContainer
        center={[start.lat, start.lng]}
        zoom={position ? 15 : 6}
        scrollWheelZoom={false}
        style={{ height: '100%', width: '100%' }}
      >
        <TileLayer url={OSM_TILES} attribution={OSM_ATTRIBUTION} />
        <FollowPosition position={position} />
        {editable && onChange && <ClickToPlace onPlace={onChange} />}
        {position && (
          <Marker
            position={[position.lat, position.lng]}
            icon={PIN}
            draggable={editable}
            eventHandlers={{
              dragend: (event: LeafletEvent) => {
                const marker = event.target as LeafletMarker
                const point = marker.getLatLng().wrap()
                onChange?.({ lat: point.lat, lng: point.lng })
              },
            }}
          />
        )}
      </MapContainer>
    </Box>
  )
}
