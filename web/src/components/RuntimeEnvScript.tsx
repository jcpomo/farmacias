import { runtimeEnvScript, serverPublicEnv } from '@/lib/runtimeEnv'

/**
 * Define `window.__GESFAR_ENV__` en el navegador con los valores públicos del servidor (spec §4.2). Va en el `<head>`
 * del layout raíz, antes de que el código del cliente lea la configuración; lleva el nonce de la CSP.
 */
export function RuntimeEnvScript({ nonce }: { nonce?: string }) {
  return <script nonce={nonce} dangerouslySetInnerHTML={{ __html: runtimeEnvScript(serverPublicEnv()) }} />
}
