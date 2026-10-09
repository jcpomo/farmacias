'use client'

import { Button, FormControl, FormHelperText, FormLabel, Stack, styled } from '@mui/material'
import SignaturePadLib from 'signature_pad'
import { useEffect, useId, useRef } from 'react'

import { es } from '@/i18n/es'

const d = es.shipments.dialogs

/** `canvas` con `sx` y una ref tipada como `HTMLCanvasElement`. */
const Canvas = styled('canvas')({})

type Props = {
  label: string
  /** Data URI PNG (`data:image/png;base64,…`) al terminar cada trazo; `''` al borrar. */
  onChange: (dataUrl: string) => void
  error?: string
}

/**
 * Firma con el dedo o el ratón sobre `signature_pad`. El lienzo ocupa todo el ancho y se ajusta a la densidad de
 * píxeles; al cambiar de tamaño (girar el móvil) se redibuja lo firmado. Se crea una sola vez: `onChange` se lee de
 * una ref para no recrear el lienzo (y perder la firma) en cada render.
 */
export function SignaturePad({ label, onChange, error }: Props) {
  const canvasRef = useRef<HTMLCanvasElement>(null)
  const padRef = useRef<SignaturePadLib | null>(null)
  const onChangeRef = useRef(onChange)
  const labelId = useId()
  const helpId = useId()

  useEffect(() => {
    onChangeRef.current = onChange
  }, [onChange])

  useEffect(() => {
    const canvas = canvasRef.current

    if (!canvas) return

    const pad = new SignaturePadLib(canvas, { penColor: '#111111' })
    padRef.current = pad

    const emit = () => onChangeRef.current(pad.isEmpty() ? '' : pad.toDataURL('image/png'))

    const resize = () => {
      const ratio = Math.max(window.devicePixelRatio || 1, 1)
      const strokes = pad.toData()
      canvas.width = canvas.offsetWidth * ratio
      canvas.height = canvas.offsetHeight * ratio
      canvas.getContext('2d')?.scale(ratio, ratio)
      // Cambiar el tamaño del lienzo lo borra: se vuelve a pintar lo firmado.
      pad.clear()
      pad.fromData(strokes)
    }

    resize()
    pad.addEventListener('endStroke', emit)
    window.addEventListener('resize', resize)

    return () => {
      window.removeEventListener('resize', resize)
      pad.removeEventListener('endStroke', emit)
      pad.off()
      padRef.current = null
    }
  }, [])

  const clear = () => {
    padRef.current?.clear()
    onChange('')
  }

  return (
    <FormControl error={error !== undefined} fullWidth>
      <FormLabel id={labelId} component="span">
        {label}
      </FormLabel>
      <Stack spacing={1} mt={1}>
        <Canvas
          ref={canvasRef}
          tabIndex={0}
          aria-labelledby={labelId}
          aria-describedby={helpId}
          aria-invalid={error !== undefined ? true : undefined}
          sx={{
            width: '100%',
            height: 200,
            display: 'block',
            touchAction: 'none',
            bgcolor: 'common.white',
            border: 1,
            borderColor: error !== undefined ? 'error.main' : 'divider',
            borderRadius: 1,
          }}
        />
        <Stack direction="row" justifyContent="space-between" alignItems="center" spacing={1}>
          <FormHelperText id={helpId} sx={{ m: 0 }}>
            {error ?? d.signatureHelp}
          </FormHelperText>
          <Button size="small" onClick={clear}>
            {d.clearSignature}
          </Button>
        </Stack>
      </Stack>
    </FormControl>
  )
}
