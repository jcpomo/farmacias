import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { FormProvider, useForm, useWatch } from 'react-hook-form'

import { es } from '@/i18n/es'
import { startsWith } from '@/test/queries'

import { emptyItem, emptyShipmentForm, type ShipmentFormValues } from './schemas/form'
import { ShipmentFormFields, type SavedChoices } from './ShipmentFormFields'

const centersFor = vi.fn()
const driversFor = vi.fn()

vi.mock('./api', () => ({
  usePharmacyCenterChoices: (pharmacyId: number | null) => centersFor(pharmacyId),
  useDriverCandidates: (pharmacyId: number | null) => driversFor(pharmacyId),
}))

const t = es.shipments
const f = t.fields
const PHARMACIES = [
  { id: 10, name: 'Farmacia Centro' },
  { id: 11, name: 'Farmacia Norte' },
]

function Values() {
  const values = useWatch<ShipmentFormValues>()

  return <output data-testid="values">{JSON.stringify(values)}</output>
}

function Harness({ values, saved }: { values: ShipmentFormValues; saved?: SavedChoices }) {
  const form = useForm<ShipmentFormValues>({ defaultValues: values })

  return (
    <FormProvider {...form}>
      <ShipmentFormFields pharmacies={PHARMACIES} saved={saved} />
      <Values />
    </FormProvider>
  )
}

const current = () => JSON.parse(screen.getByTestId('values').textContent ?? '{}') as ShipmentFormValues

describe('ShipmentFormFields', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    centersFor.mockImplementation((pharmacyId: number | null) => ({
      data:
        pharmacyId === 10
          ? [{ id: 5, nombre_centro: 'Residencia Los Olivos' }]
          : pharmacyId === 11
            ? [{ id: 6, nombre_centro: 'Clínica del Mar' }]
            : undefined,
      isError: false,
    }))
    driversFor.mockImplementation((pharmacyId: number | null) => ({
      data: pharmacyId === 10 ? [{ id: 7, name: 'Ana Ruiz' }] : pharmacyId === 11 ? [] : undefined,
      isError: false,
    }))
  })

  it('sin farmacia el centro y el conductor esperan y no se piden', () => {
    render(<Harness values={emptyShipmentForm(null)} />)

    expect(centersFor).toHaveBeenLastCalledWith(null)
    expect(driversFor).toHaveBeenLastCalledWith(null)
    expect(screen.getByRole('combobox', { name: startsWith(f.center_id) })).toHaveAttribute('aria-disabled', 'true')
    expect(screen.getAllByText(t.chooseCenterFirst)).toHaveLength(2)
  })

  it('ofrece los centros que atiende la farmacia y sus conductores, con «Sin asignar»', async () => {
    render(<Harness values={emptyShipmentForm(10)} />)

    await userEvent.click(screen.getByRole('combobox', { name: startsWith(f.center_id) }))
    await userEvent.click(screen.getByRole('option', { name: 'Residencia Los Olivos' }))
    await userEvent.click(screen.getByRole('combobox', { name: startsWith(f.driver_id) }))
    expect(screen.getByRole('option', { name: t.noDriver })).toBeInTheDocument()
    await userEvent.click(screen.getByRole('option', { name: 'Ana Ruiz' }))

    expect(current()).toMatchObject({ pharmacy_id: '10', center_id: '5', driver_id: '7' })
  })

  it('cambiar de farmacia vacía el centro y el conductor y pide los de la nueva', async () => {
    render(<Harness values={{ ...emptyShipmentForm(10), center_id: '5', driver_id: '7' }} />)

    await userEvent.click(screen.getByRole('combobox', { name: startsWith(f.pharmacy_id) }))
    await userEvent.click(screen.getByRole('option', { name: 'Farmacia Norte' }))

    expect(current()).toMatchObject({ pharmacy_id: '11', center_id: '', driver_id: '' })
    expect(centersFor).toHaveBeenLastCalledWith(11)
    expect(screen.getByText(t.noCandidates)).toBeInTheDocument()
  })

  it('en la edición ofrece el centro y el conductor guardados aunque ya no salgan en las listas', async () => {
    driversFor.mockReturnValue({ data: [], isError: false })
    render(
      <Harness
        values={{ ...emptyShipmentForm(10), center_id: '5', driver_id: '9' }}
        saved={{
          pharmacy: { id: 10, name: 'Farmacia Centro' },
          center: { id: 5, name: 'Residencia Los Olivos' },
          driver: { id: 9, name: 'Pedro Gil' },
        }}
      />
    )

    expect(screen.getByRole('combobox', { name: startsWith(f.driver_id) })).toHaveTextContent('Pedro Gil')
  })

  it('si los centros no cargan lo avisa en el campo', () => {
    centersFor.mockReturnValue({ data: undefined, isError: true })
    render(<Harness values={emptyShipmentForm(10)} />)

    expect(screen.getByText(t.centersError)).toBeInTheDocument()
  })

  it('el número de serie de cada nevera solo aparece al marcarla', async () => {
    render(<Harness values={emptyShipmentForm(10)} />)

    expect(screen.queryByRole('textbox', { name: f.room_cooler_serial })).not.toBeInTheDocument()
    await userEvent.click(screen.getByRole('switch', { name: f.has_room_cooler }))
    await userEvent.type(screen.getByRole('textbox', { name: f.room_cooler_serial }), 'R-9')

    expect(current()).toMatchObject({ has_room_cooler: true, room_cooler_serial: 'R-9' })
    expect(screen.queryByRole('textbox', { name: f.cold_chain_cooler_serial })).not.toBeInTheDocument()
  })

  it('añade y quita líneas', async () => {
    render(<Harness values={emptyShipmentForm(10)} />)

    const items = screen.getByRole('region', { name: t.sections.items })
    await userEvent.type(
      within(items).getByRole('textbox', { name: `${t.item.name} (${t.itemTitle(1)})` }),
      'Omeprazol'
    )
    await userEvent.click(within(items).getByRole('button', { name: t.addItem }))
    expect(within(items).getByRole('group', { name: t.itemTitle(2) })).toBeInTheDocument()

    await userEvent.click(within(items).getByRole('button', { name: t.removeItemAria(1) }))

    expect(current().items).toHaveLength(1)
    expect(current().items[0]).toEqual(emptyItem())
  })
})
