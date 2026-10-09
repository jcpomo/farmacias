import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { CenterFormHarness, formValues } from '@/test/CenterFormHarness'
import { makeCenterOptions } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { emptyCenterForm } from '../schemas/form'

import { Step5Fields } from './Step5Fields'

const f = es.centers.fields

describe('Step5Fields', () => {
  beforeEach(() => {
    render(
      <CenterFormHarness values={emptyCenterForm()}>
        <Step5Fields mode="internal" options={makeCenterOptions()} />
      </CenterFormHarness>
    )
  })

  it('cada día marcado pide su hora de inicio y de fin', async () => {
    expect(screen.queryByLabelText(startsWith(f.inicio('Lunes')))).not.toBeInTheDocument()

    await userEvent.click(
      within(screen.getByRole('group', { name: startsWith(f.horario) })).getByRole('checkbox', { name: 'Lunes' })
    )

    expect(screen.getByRole('heading', { name: f.horarioDia('Lunes') })).toBeInTheDocument()
    expect(screen.getByLabelText(startsWith(f.inicio('Lunes')))).toHaveAttribute('type', 'time')
    expect(screen.getByLabelText(startsWith(f.fin('Lunes')))).toHaveAttribute('type', 'time')
    expect(formValues().horario_dias).toEqual(['lunes'])
  })

  it('si las recetas son del centro de salud pide su nombre (regla 8)', async () => {
    await userEvent.click(
      within(screen.getByRole('radiogroup', { name: startsWith(f.recetas_centro_salud) })).getByLabelText(es.common.yes)
    )

    expect(screen.getByRole('textbox', { name: startsWith(f.nombre_centro_salud) })).toBeInTheDocument()
  })
})
