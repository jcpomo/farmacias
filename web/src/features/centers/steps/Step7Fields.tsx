'use client'

import { Checkbox, FormControl, FormControlLabel, FormHelperText, Link, Stack } from '@mui/material'
import { useId } from 'react'
import { Controller, useFormContext } from 'react-hook-form'

import { es } from '@/i18n/es'

import type { CenterForm } from '../schemas/form'
import { visible } from '../schemas/visibility'

import { CenterTextField, ChoiceRadios, OptionCheckboxes, SectionTitle, useCenterValues, YesNoRadios } from './controls'
import type { StepFieldsProps } from './types'

const f = es.centers.fields
const s = es.centers.sections

/** Regla 22: solo en la invitación pública, y obligatorio. */
function Consent() {
  const { control, clearErrors } = useFormContext<CenterForm>()
  const errorId = useId()

  return (
    <Controller
      name="consentimiento"
      control={control}
      render={({ field, fieldState }) => (
        <FormControl error={!!fieldState.error} required>
          <FormControlLabel
            label={f.consentimiento}
            control={
              <Checkbox
                slotProps={{
                  input: {
                    'aria-describedby': fieldState.error ? errorId : undefined,
                    'aria-invalid': fieldState.error ? true : undefined,
                  },
                }}
                checked={field.value}
                onChange={(_, checked) => {
                  clearErrors('consentimiento')
                  field.onChange(checked)
                }}
              />
            }
          />
          <Link href="/legal/privacidad" target="_blank" rel="noopener noreferrer">
            {f.privacyLink}
          </Link>
          {fieldState.error && <FormHelperText id={errorId}>{fieldState.error.message}</FormHelperText>}
        </FormControl>
      )}
    />
  )
}

/** Paso 7 — Procedimientos relacionados con los medicamentos y el material sanitario (reglas 11 a 22). */
export function Step7Fields({ mode, options }: StepFieldsProps) {
  const values = useCenterValues()

  return (
    <Stack spacing={3}>
      <SectionTitle>{s.obtencion}</SectionTitle>
      <ChoiceRadios
        name="periodicidad_solicitud"
        label={f.periodicidad_solicitud}
        options={options.periodicidades_solicitud}
        required
      />
      {visible.cada_cuantos_dias(values) && (
        <CenterTextField name="cada_cuantos_dias" label={f.cada_cuantos_dias} numeric required />
      )}
      <YesNoRadios name="urgencia_medicacion" label={f.urgencia_medicacion} />
      <CenterTextField name="nombre_responsable_pedidos" label={f.nombre_responsable_pedidos} required />
      <CenterTextField name="cargo_responsable_pedidos" label={f.cargo_responsable_pedidos} required />
      <ChoiceRadios
        name="facturacion_prestacion"
        label={f.facturacion_prestacion}
        options={options.facturaciones_prestacion}
        required
      />
      <ChoiceRadios name="solicitud_oficina" label={f.solicitud_oficina} options={options.medios_solicitud} required />
      {visible.especificar_solicitud(values) && (
        <CenterTextField name="especificar_solicitud" label={f.especificar_solicitud} />
      )}
      <ChoiceRadios
        name="entrega_medicamentos"
        label={f.entrega_medicamentos}
        options={options.frecuencias_entrega}
        required
      />
      {visible.cuantos_dias_entrega(values) && (
        <CenterTextField name="cuantos_dias_entrega" label={f.cuantos_dias_entrega} numeric />
      )}
      <OptionCheckboxes
        name="control_medicacion"
        label={f.control_medicacion}
        options={options.controles_medicacion}
        required
      />
      {visible.especificar_control_medicacion(values) && (
        <CenterTextField name="especificar_control_medicacion" label={f.especificar_control_medicacion} required />
      )}
      <ChoiceRadios
        name="almacenamiento"
        label={f.almacenamiento}
        options={options.criterios_almacenamiento}
        required
      />
      {visible.descripcion_almacenamiento(values) && (
        <CenterTextField name="descripcion_almacenamiento" label={f.descripcion_almacenamiento} multiline />
      )}

      <SectionTitle>{s.distribucion}</SectionTitle>
      <CenterTextField name="distribucion_descripcion" label={f.distribucion_descripcion} multiline />
      <YesNoRadios name="distribucion_sistema_correcto" label={f.distribucion_sistema_correcto} />
      <YesNoRadios name="medicamentos_identificados" label={f.medicamentos_identificados} />
      <ChoiceRadios
        name="medicacion_prepara"
        label={f.medicacion_prepara}
        options={options.frecuencias_preparacion}
        required
      />
      {visible.dias_especificar(values) && (
        <OptionCheckboxes name="dias_especificar" label={f.dias_especificar} options={options.dias_semana} required />
      )}
      <ChoiceRadios name="quien_prepara" label={f.quien_prepara} options={options.preparadores_medicacion} required />
      <ChoiceRadios
        name="revision_medicacion"
        label={f.revision_medicacion}
        options={options.revisiones_medicacion}
        required
      />
      <YesNoRadios name="sistemas_liquidas" label={f.sistemas_liquidas} />

      <SectionTitle>{s.administracion}</SectionTitle>
      <OptionCheckboxes
        name="admin_realiza"
        label={f.admin_realiza}
        options={options.administradores_medicacion}
        required
      />
      <YesNoRadios name="registro_admin" label={f.registro_admin} />
      {visible.registro_admin_detalle(values) && (
        <>
          <ChoiceRadios
            name="especificar_registro_admin"
            label={f.especificar_registro_admin}
            options={options.tipos_registro_admin}
          />
          {visible.especificar_registro_admin_valor(values) && (
            <CenterTextField name="especificar_registro_admin_valor" label={f.especificar_registro_admin_valor} />
          )}
          <OptionCheckboxes
            name="info_registro_admin"
            label={f.info_registro_admin}
            options={options.info_registro_admin}
          />
        </>
      )}
      <YesNoRadios name="auto_admin" label={f.auto_admin} />
      {visible.especificar_auto_admin(values) && (
        <ChoiceRadios
          name="especificar_auto_admin"
          label={f.especificar_auto_admin}
          options={options.tipos_auto_admin}
          required
        />
      )}
      {visible.especificar_auto_admin_valor(values) && (
        <CenterTextField name="especificar_auto_admin_valor" label={f.especificar_auto_admin_valor} />
      )}

      <SectionTitle>{s.destruccion}</SectionTitle>
      <ChoiceRadios
        name="destruccion_medicacion"
        label={f.destruccion_medicacion}
        options={options.destinos_caducada}
        required
      />

      <SectionTitle>{s.archivo}</SectionTitle>
      <ChoiceRadios name="procedimiento" label={f.procedimiento} options={options.procedimientos_archivo} required />
      {visible.tiempo_meses(values) && <CenterTextField name="tiempo_meses" label={f.tiempo_meses} numeric />}
      <OptionCheckboxes name="doc_archivo" label={f.doc_archivo} options={options.documentacion_archivo} required />

      {mode === 'public' && <Consent />}
    </Stack>
  )
}
