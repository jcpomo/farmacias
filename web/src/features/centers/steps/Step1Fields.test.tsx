import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { CenterFormHarness, formValues } from '@/test/CenterFormHarness'
import { makeCenterOptions } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { emptyCenterForm } from '../schemas/form'

import { Step1Fields } from './Step1Fields'

const f = es.centers.fields
const options = makeCenterOptions()

describe('Step1Fields', () => {
  it('en el asistente interno elige el estado con las etiquetas del catálogo', async () => {
    render(
      <CenterFormHarness values={emptyCenterForm()}>
        <Step1Fields mode="internal" options={options} />
      </CenterFormHarness>
    )

    await userEvent.click(screen.getByRole('combobox', { name: startsWith(f.status) }))
    await userEvent.click(screen.getByRole('option', { name: 'Pendiente' }))

    expect(formValues().status).toBe('pending')
  })

  it('en la invitación pública no hay estado', () => {
    render(
      <CenterFormHarness values={emptyCenterForm()}>
        <Step1Fields mode="public" options={options} />
      </CenterFormHarness>
    )

    expect(screen.queryByRole('combobox', { name: startsWith(f.status) })).not.toBeInTheDocument()
    expect(screen.getByRole('textbox', { name: startsWith(f.nombre_centro) })).toBeInTheDocument()
  })

  it('guarda tipos, gestión y sí/no como slugs y booleanos', async () => {
    render(
      <CenterFormHarness values={emptyCenterForm()}>
        <Step1Fields mode="internal" options={options} />
      </CenterFormHarness>
    )

    await userEvent.click(screen.getByRole('combobox', { name: startsWith(f.tipos_centro) }))
    await userEvent.click(screen.getByRole('option', { name: 'Residencia' }))
    await userEvent.click(screen.getByRole('option', { name: 'Centro de Día' }))
    await userEvent.keyboard('{Escape}')
    await userEvent.click(
      within(screen.getByRole('radiogroup', { name: startsWith(f.gestion) })).getByLabelText('Pública')
    )
    await userEvent.click(
      within(screen.getByRole('radiogroup', { name: startsWith(f.servicio_farmacia) })).getByLabelText(es.common.no)
    )

    expect(formValues()).toMatchObject({
      tipos_centro: ['residencia', 'centro_dia'],
      gestion: 'publica',
      servicio_farmacia: false,
    })
    expect(screen.getByText(es.centers.help.actividad_sanitaria)).toBeInTheDocument()
  })
})
