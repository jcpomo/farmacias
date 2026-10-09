import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { CenterFormHarness, formValues } from '@/test/CenterFormHarness'
import { makeCenterOptions } from '@/test/fixtures'
import { startsWith } from '@/test/queries'

import { emptyCenterForm } from '../schemas/form'

import { Step6Fields } from './Step6Fields'
import type { PharmacyOption } from './types'

const f = es.centers.fields
const options = makeCenterOptions()
const pharmacies: PharmacyOption[] = [
  { id: 10, name: 'Farmacia Centro' },
  { id: 11, name: 'Farmacia Norte' },
  { id: 12, name: 'Farmacia Sur', foreign: true },
]

describe('Step6Fields', () => {
  it('en el asistente interno elige farmacias visibles; las ajenas no se pueden añadir', async () => {
    render(
      <CenterFormHarness values={emptyCenterForm()}>
        <Step6Fields mode="internal" options={options} pharmacyOptions={pharmacies} />
      </CenterFormHarness>
    )

    await userEvent.click(screen.getByRole('combobox', { name: startsWith(f.pharmacy_ids) }))
    expect(screen.getByRole('option', { name: `Farmacia Sur (${es.centers.foreignPharmacy})` })).toHaveAttribute(
      'aria-disabled',
      'true'
    )
    await userEvent.click(screen.getByRole('option', { name: 'Farmacia Norte' }))

    expect(formValues().pharmacy_ids).toEqual([11])
  })

  it('en la invitación pública no hay selector de farmacias', () => {
    render(
      <CenterFormHarness values={emptyCenterForm()}>
        <Step6Fields mode="public" options={options} />
      </CenterFormHarness>
    )

    expect(screen.queryByRole('combobox', { name: startsWith(f.pharmacy_ids) })).not.toBeInTheDocument()
  })

  it('con espacio de farmacia ofrece solo las plantas del centro (regla 9)', async () => {
    render(
      <CenterFormHarness
        values={{ ...emptyCenterForm(), numero_plantas: '1', camas_por_planta: { planta_baja: '', planta_1: '' } }}
      >
        <Step6Fields mode="internal" options={options} pharmacyOptions={pharmacies} />
      </CenterFormHarness>
    )

    expect(screen.queryByRole('group', { name: startsWith(f.ubicacion_farmacia) })).not.toBeInTheDocument()

    await userEvent.click(
      within(screen.getByRole('radiogroup', { name: startsWith(f.tiene_espacio_farmacia) })).getByLabelText(
        es.common.yes
      )
    )

    const ubicacion = within(screen.getByRole('group', { name: startsWith(f.ubicacion_farmacia) }))
    expect(ubicacion.getAllByRole('checkbox').map(box => box.closest('label')?.textContent)).toEqual([
      'Planta Baja',
      'Planta 1',
    ])
    expect(screen.getByRole('radiogroup', { name: startsWith(f.acceso_sanitario) })).toBeInTheDocument()
    expect(screen.getByRole('radiogroup', { name: startsWith(f.senalizado) })).toBeInTheDocument()
  })
})
