'use client'

import { CircularProgress } from '@mui/material'
import dynamic from 'next/dynamic'

import { es } from '@/i18n/es'

/** El asistente lee el borrador de `sessionStorage` en su primer render: se monta solo en el cliente. */
const CenterWizard = dynamic(() => import('./CenterWizard').then(mod => mod.CenterWizard), {
  ssr: false,
  loading: () => <CircularProgress aria-label={es.common.loading} />,
})

export function NewCenterView() {
  return <CenterWizard />
}
