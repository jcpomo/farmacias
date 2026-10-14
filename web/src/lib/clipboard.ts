/** Copia al portapapeles. `false` sin permiso, sin contexto seguro (http) o sin la API: quien llama avisa. */
export async function copyText(text: string): Promise<boolean> {
  try {
    await navigator.clipboard.writeText(text)

    return true
  } catch {
    return false
  }
}
