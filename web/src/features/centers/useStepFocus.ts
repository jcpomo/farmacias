'use client'

import { useCallback, useEffect, useRef, useState } from 'react'

// MUI 7 no marca el FormControl con `Mui-error` de forma fiable: los controles declaran `aria-invalid` (también cada
// radio/casilla de un grupo con error).
const INVALID = '[aria-invalid="true"]'
const FOCUSABLE =
  'input:not([aria-hidden="true"]):not([type="hidden"]), textarea, [role="combobox"], button, [tabindex]:not([tabindex="-1"])'

/** Primer control inválido de un contenedor: el que lleva `aria-invalid` o, en los grupos (radios, casillas), su primer input. */
export function findFirstInvalidControl(container: HTMLElement): HTMLElement | null {
  const invalid = container.querySelector<HTMLElement>(INVALID)
  if (!invalid) return null

  return invalid.matches(FOCUSABLE) ? invalid : invalid.querySelector<HTMLElement>(FOCUSABLE)
}

/**
 * Foco y desplazamiento de los formularios por pasos (asistente de centros y editor; el formulario público lo reutiliza).
 * `fieldsRef` va en el contenedor de los campos del paso y `headingRef` en el título del paso (un `h2` con
 * `tabIndex={-1}`). `focusFirstError()` se llama justo tras pintar los errores y `focusStep()` al cambiar de paso: ambos
 * actúan en un efecto, cuando el DOM ya refleja los errores o el paso nuevo.
 */
export function useStepFocus() {
  const fieldsRef = useRef<HTMLDivElement | null>(null)
  const headingRef = useRef<HTMLHeadingElement | null>(null)
  const [request, setRequest] = useState<{ kind: 'error' | 'step'; id: number } | null>(null)

  useEffect(() => {
    if (!request) return

    if (request.kind === 'error') {
      const control = fieldsRef.current ? findFirstInvalidControl(fieldsRef.current) : null

      control?.scrollIntoView?.({ block: 'center' })
      control?.focus({ preventScroll: true })

      return
    }

    const heading = headingRef.current

    heading?.closest('form')?.scrollIntoView?.({ block: 'start' })
    heading?.focus({ preventScroll: true })
  }, [request])

  const focusFirstError = useCallback(() => setRequest(prev => ({ kind: 'error', id: (prev?.id ?? 0) + 1 })), [])
  const focusStep = useCallback(() => setRequest(prev => ({ kind: 'step', id: (prev?.id ?? 0) + 1 })), [])

  return { fieldsRef, headingRef, focusFirstError, focusStep }
}
