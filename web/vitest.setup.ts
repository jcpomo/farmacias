import '@testing-library/jest-dom/vitest'

// Las pruebas de fechas (cambio de hora) dependen de la zona horaria: se fija la de los usuarios.
process.env.TZ = 'Europe/Madrid'

// ProseMirror (editor de incidencias, Tiptap) mide la selección para desplazarse y para los clics: jsdom no tiene
// geometría. Sin estas piezas el editor lanza errores no capturados al escribir o pulsar dentro de él.
const emptyRect = (): DOMRect => new DOMRect(0, 0, 0, 0)
const emptyRects = (): DOMRectList => {
  const list: DOMRect[] = []

  return Object.assign(list, { item: (index: number) => list[index] ?? null }) as unknown as DOMRectList
}

if (typeof Range !== 'undefined') {
  Range.prototype.getBoundingClientRect ??= emptyRect
  Range.prototype.getClientRects ??= emptyRects
}

if (typeof document !== 'undefined') document.elementFromPoint ??= () => null

// El widget de Cloudflare Turnstile no funciona en jsdom: todas las pruebas usan el sustituto de `src/test/turnstile`.
vi.mock('@marsidev/react-turnstile', () => import('./src/test/turnstile'))

beforeEach(async () => {
  const { fakeTurnstile } = await import('./src/test/turnstile')
  fakeTurnstile.clear()
})
