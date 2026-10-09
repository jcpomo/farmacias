import type { ReactNode } from 'react'

/** Props de accesibilidad de una `Tab` cuyo panel es un `TabPanel` con el mismo `idPrefix`. */
export function tabProps(idPrefix: string, value: string) {
  return { id: `${idPrefix}-tab-${value}`, 'aria-controls': `${idPrefix}-tabpanel-${value}` }
}

/** Todos los paneles existen (para que `aria-controls` apunte a algo), pero solo el activo monta su contenido. */
export function TabPanel({
  idPrefix,
  value,
  current,
  children,
}: {
  idPrefix: string
  value: string
  current: string
  children: ReactNode
}) {
  return (
    <div
      role="tabpanel"
      id={`${idPrefix}-tabpanel-${value}`}
      aria-labelledby={`${idPrefix}-tab-${value}`}
      hidden={value !== current}
    >
      {value === current && children}
    </div>
  )
}
