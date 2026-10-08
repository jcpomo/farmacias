import type { GridColDef } from '@mui/x-data-grid'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { ListParams } from '@/lib/api/list'

import { DataTable, type ListQueryResult } from './DataTable'
import { FilterSelect } from './FilterSelect'
import { LinkCell } from './LinkCell'
import { useServerList } from './useServerList'

type Row = { id: number; name: string; created_at: string }
type Filters = { status: '' | 'active' }

const columns: GridColDef<Row>[] = [
  {
    field: 'name',
    headerName: 'Nombre',
    flex: 1,
    renderCell: ({ row }) => <LinkCell href={`/cosas/${row.id}`}>{row.name}</LinkCell>,
  },
  { field: 'created_at', headerName: 'Alta', width: 140 },
  { field: 'extra', headerName: 'Extra', sortable: false },
]

const seen: ListParams<Filters>[] = []
const onRowClick = vi.fn()
const last = () => seen.at(-1) as ListParams<Filters>

function Harness({ query }: { query: ListQueryResult<Row> }) {
  const list = useServerList<Filters>({ filters: { status: '' } })
  seen.push(list.params)

  return (
    <DataTable
      label="Cosas"
      list={list}
      query={query}
      columns={columns}
      onRowClick={onRowClick}
      toolbar={
        <FilterSelect
          label="Estado"
          value={list.filters.status}
          options={[{ value: 'active', label: 'Activo' }]}
          onChange={value => list.setFilter('status', value)}
        />
      }
    />
  )
}

const ok: ListQueryResult<Row> = {
  data: {
    data: [{ id: 1, name: 'Uno', created_at: '2026-10-01' }],
    meta: { current_page: 1, per_page: 25, total: 60, last_page: 3 },
  },
  isFetching: false,
  error: null,
  refetch: vi.fn(),
}

describe('DataTable', () => {
  beforeEach(() => {
    seen.length = 0
    onRowClick.mockReset()
  })

  it('muestra el error con un botón para reintentar', async () => {
    const refetch = vi.fn()
    render(<Harness query={{ ...ok, data: undefined, error: new ApiError(500, 'SERVER_ERROR', 'Fallo'), refetch }} />)

    expect(screen.getByText('Fallo')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: es.common.retry }))
    expect(refetch).toHaveBeenCalledTimes(1)
  })

  it('ordena en el servidor alternando ascendente y descendente, nunca sin orden', async () => {
    render(<Harness query={ok} />)
    const header = () => within(screen.getByRole('columnheader', { name: /^Alta/ })).getByText('Alta')

    expect(last().sort).toBe('-created_at')
    await userEvent.click(header())
    expect(last().sort).toBe('created_at')
    await userEvent.click(header())
    expect(last().sort).toBe('-created_at')
    await userEvent.click(header())
    expect(last().sort).toBe('created_at')
  })

  it('filtrar vuelve a la primera página', async () => {
    render(<Harness query={ok} />)

    await userEvent.click(screen.getByRole('button', { name: /next page/i }))
    expect(last().page).toBe(2)

    await userEvent.click(screen.getByRole('combobox', { name: /^Estado/ }))
    await userEvent.click(screen.getByRole('option', { name: 'Activo' }))

    expect(last()).toMatchObject({ page: 1, filters: { status: 'active' } })
  })

  it('busca con debounce desde la caja de búsqueda', async () => {
    render(<Harness query={ok} />)

    await userEvent.type(screen.getByRole('searchbox', { name: es.common.search }), 'uno')

    expect(last().search).toBe('')
    await waitFor(() => expect(last().search).toBe('uno'))
  })

  it('la fila tiene un enlace para el teclado y el clic de ratón abre la fila', async () => {
    render(<Harness query={ok} />)

    expect(screen.getByRole('link', { name: 'Uno' })).toHaveAttribute('href', '/cosas/1')
    await userEvent.click(screen.getByText('2026-10-01'))
    expect(onRowClick).toHaveBeenCalledWith(expect.objectContaining({ id: 1 }))
  })
})
