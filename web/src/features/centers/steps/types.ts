import type { CenterOptions } from '@/lib/api/types'

import type { CenterFormMode } from '../schemas/form'

/**
 * Farmacia elegible en el paso 6. `foreign`: la tiene el centro pero no está en la sesión (sesión desfasada; la API solo
 * devuelve las farmacias que ve quien consulta y conserva las demás): se muestra desactivada y se reenvía.
 */
export type PharmacyOption = { id: number; name: string; foreign?: boolean }

/**
 * Props de todos los pasos. No consultan nada: el asistente interno pasa las opciones de `useCenterOptions()` y la
 * invitación pública (4C) las de su respuesta. Con `mode="public"` no hay estado ni farmacias y sí consentimiento.
 */
export type StepFieldsProps = {
  mode: CenterFormMode
  options: CenterOptions
  pharmacyOptions?: PharmacyOption[]
}
