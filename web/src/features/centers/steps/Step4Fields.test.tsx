import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { CenterFormHarness, formValues } from '@/test/CenterFormHarness'
import { makeCenterOptions } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { emptyCenterForm } from '../schemas/form'
import { step4Payload } from '../schemas/step4'

import { Step4Fields } from './Step4Fields'

const f = es.centers.fields
const medico = es.centers.professions.medico
const professionals = () => within(screen.getByRole('group', { name: startsWith(f.miembros_equipo_profesional) }))

describe('Step4Fields', () => {
  beforeEach(() => {
    render(
      <CenterFormHarness values={emptyCenterForm()}>
        <Step4Fields mode="internal" options={makeCenterOptions()} />
      </CenterFormHarness>
    )
  })

  it('cada profesión marcada pide su cantidad y tantas filas como indica (regla 4)', async () => {
    expect(screen.queryByRole('textbox', { name: f.cantidad(medico.plural) })).not.toBeInTheDocument()

    await userEvent.click(professionals().getByRole('checkbox', { name: 'Médico' }))
    await userEvent.type(screen.getByRole('textbox', { name: f.cantidad(medico.plural) }), '2')
    await userEvent.type(
      screen.getByRole('textbox', { name: startsWith(f.row(medico.singular, 1, f.rowParts.nombre)) }),
      'Dra. Sanz'
    )

    expect(
      screen.getByRole('textbox', { name: startsWith(f.row(medico.singular, 2, f.rowParts.nombre)) })
    ).toBeInTheDocument()

    // Vaciar el campo y escribir 1 no descarta lo ya escrito.
    await userEvent.clear(screen.getByRole('textbox', { name: f.cantidad(medico.plural) }))
    await userEvent.type(screen.getByRole('textbox', { name: f.cantidad(medico.plural) }), '1')

    expect(formValues().medicos[0]).toEqual({ nombre: 'Dra. Sanz', telefono: '', email: '' })
    expect(
      screen.queryByRole('textbox', { name: startsWith(f.row(medico.singular, 2, f.rowParts.nombre)) })
    ).not.toBeInTheDocument()
  })

  it('al bajar la cantidad las filas sobrantes se ocultan sin perderse (3 → 1 → 3)', async () => {
    const count = () => screen.getByRole('textbox', { name: f.cantidad(medico.plural) })
    const row = (n: number) =>
      screen.getByRole('textbox', { name: startsWith(f.row(medico.singular, n, f.rowParts.nombre)) })

    await userEvent.click(professionals().getByRole('checkbox', { name: 'Médico' }))
    await userEvent.type(count(), '3')
    await userEvent.type(row(2), 'Segundo')
    await userEvent.type(row(3), 'Tercero')

    await userEvent.clear(count())
    await userEvent.type(count(), '1')
    expect(formValues().medicos).toHaveLength(3)
    expect(
      screen.queryByRole('textbox', { name: startsWith(f.row(medico.singular, 2, f.rowParts.nombre)) })
    ).not.toBeInTheDocument()

    await userEvent.clear(count())
    await userEvent.type(count(), '3')
    expect(row(2)).toHaveValue('Segundo')
    expect(row(3)).toHaveValue('Tercero')
  })

  it('«Otros» profesionales pide la descripción (regla 5)', async () => {
    await userEvent.click(professionals().getByRole('checkbox', { name: 'Otros' }))

    expect(screen.getByRole('textbox', { name: f.otros_profesionales_descripcion })).toBeInTheDocument()
    expect(screen.getByRole('textbox', { name: f.cantidad(es.centers.professions.otros.plural) })).toBeInTheDocument()
  })

  it('periodicidad «Otras» pide especificarla y oculta los días (regla 7)', async () => {
    expect(screen.getByRole('group', { name: f.dias_semana })).toBeInTheDocument()

    await userEvent.click(
      within(screen.getByRole('radiogroup', { name: startsWith(f.periodicidad_reuniones) })).getByLabelText('Otras')
    )

    expect(screen.getByRole('textbox', { name: f.periodicidad_otras })).toBeInTheDocument()
    expect(screen.queryByRole('group', { name: f.dias_semana })).not.toBeInTheDocument()
  })
})

describe('Step4Fields: filas al desmarcar', () => {
  it('desmarcar una profesión oculta sus filas sin perderlas y el payload la envía vacía', async () => {
    render(
      <CenterFormHarness values={emptyCenterForm()}>
        <Step4Fields mode="internal" options={makeCenterOptions()} />
      </CenterFormHarness>
    )
    const rowName = () =>
      screen.getByRole('textbox', { name: startsWith(f.row(medico.singular, 1, f.rowParts.nombre)) })

    await userEvent.click(professionals().getByRole('checkbox', { name: 'Médico' }))
    await userEvent.type(screen.getByRole('textbox', { name: f.cantidad(medico.plural) }), '1')
    await userEvent.type(rowName(), 'Dra. Sanz')

    await userEvent.click(professionals().getByRole('checkbox', { name: 'Médico' }))

    expect(screen.queryByRole('textbox', { name: f.cantidad(medico.plural) })).not.toBeInTheDocument()
    expect(formValues().medicos).toHaveLength(1)
    expect(step4Payload(formValues())).toMatchObject({ cantidad_medicos: null, medicos: [] })

    await userEvent.click(professionals().getByRole('checkbox', { name: 'Médico' }))

    expect(rowName()).toHaveValue('Dra. Sanz')
  })
})
