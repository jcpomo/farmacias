/** Igual que `config('gesfar.files.max_kb')` de la API (10240). La API vuelve a comprobarlo con el contenido real. */
export const MAX_FILE_BYTES = 10 * 1024 * 1024

export const ACCEPTED_EXTENSIONS = [
  '.pdf',
  '.jpg',
  '.jpeg',
  '.png',
  '.webp',
  '.doc',
  '.docx',
  '.xls',
  '.xlsx',
  '.odt',
  '.ods',
] as const

export const ACCEPT_ATTRIBUTE = ACCEPTED_EXTENSIONS.join(',')

export type FileProblem = 'type' | 'size' | null

export function checkFile(file: { name: string; size: number }, maxBytes: number = MAX_FILE_BYTES): FileProblem {
  const dot = file.name.lastIndexOf('.')
  const extension = dot >= 0 ? file.name.slice(dot).toLowerCase() : ''

  if (!(ACCEPTED_EXTENSIONS as readonly string[]).includes(extension)) return 'type'
  if (file.size > maxBytes) return 'size'

  return null
}
