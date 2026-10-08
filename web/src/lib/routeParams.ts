/** Id numérico de un segmento dinámico (`[id]`), o null si no lo es (la página responde 404). */
export function parseId(value: string): number | null {
  return /^[1-9]\d{0,9}$/.test(value) ? Number(value) : null
}
