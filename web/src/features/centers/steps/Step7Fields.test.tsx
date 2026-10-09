import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { CenterFormHarness, formValues } from '@/test/CenterFormHarness'
import { makeCenterOptions } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { emptyCenterForm } from '../schemas/form'

import { CenterStepFields } from './CenterStepFields'

const f = es.centers.fields
const radios = (label: string) => within(screen.getByRole('radiogroup', { name: startsWith(label) }))

function renderStep(mode: 'internal' | 'public') {
  render(
    <CenterFormHarness values={emptyCenterForm()}>
      <CenterStepFields step={7} mode={mode} options={makeCenterOptions()} />
    </CenterFormHarness>
  )
}

describe('Step7Fields', () => {
  it('muestra cada «especificar» con su condición (reglas 11, 17, 18 y 21)', async () => {
    renderStep('internal')

    await userEvent.click(radios(f.periodicidad_solicitud).getByLabelText('Cada cierta cantidad de días'))
    expect(screen.getByRole('textbox', { name: startsWith(f.cada_cuantos_dias) })).toBeInTheDocument()

    expect(screen.queryByRole('radiogroup', { name: startsWith(f.especificar_registro_admin) })).not.toBeInTheDocument()
    await userEvent.click(radios(f.registro_admin).getByLabelText(es.common.yes))
    await userEvent.click(radios(f.especificar_registro_admin).getByLabelText('Otros'))
    expect(screen.getByRole('textbox', { name: f.especificar_registro_admin_valor })).toBeInTheDocument()
    expect(screen.getByRole('group', { name: f.info_registro_admin })).toBeInTheDocument()

    await userEvent.click(radios(f.procedimiento).getByLabelText(/^Se archivan las órdenes médicas/))
    expect(screen.getByRole('textbox', { name: f.tiempo_meses })).toBeInTheDocument()
  })

  it('el consentimiento solo aparece en la invitación pública (regla 22)', async () => {
    renderStep('public')

    await userEvent.click(screen.getByRole('checkbox', { name: startsWith(f.consentimiento) }))

    expect(formValues().consentimiento).toBe(true)
    expect(screen.getByRole('link', { name: f.privacyLink })).toHaveAttribute('href', '/legal/privacidad')
  })

  it('en el asistente interno no se pide el consentimiento', () => {
    renderStep('internal')

    expect(screen.queryByRole('checkbox', { name: startsWith(f.consentimiento) })).not.toBeInTheDocument()
  })
})
