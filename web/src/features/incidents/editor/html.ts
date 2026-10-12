/** Igual que `IncidentRules::MAX_HTML` de la API: el HTML de una descripción, comentario o notas. */
export const MAX_HTML = 20_000

/**
 * Texto visible de un HTML del editor (las menciones cuentan: llevan «@Nombre»). La API considera vacío lo que queda
 * sin texto tras sanear (spec §4.3): un `<p></p>` o solo espacios no se envía.
 */
export function htmlText(html: string): string {
  if (html === '') return ''

  return new DOMParser().parseFromString(html, 'text/html').body.textContent?.trim() ?? ''
}
