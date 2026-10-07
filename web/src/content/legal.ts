// BORRADOR: requiere revisión legal antes de producción (ver backlog hito 7).

export type LegalSection = { heading: string; body: string }

export const termsSections: LegalSection[] = [
  {
    heading: '1. Objeto',
    body: 'Estas condiciones regulan el uso de Gesfar, un servicio en la nube para la gestión de farmacias (centros, farmacias, usuarios, albaranes e incidencias). Al crear una cuenta aceptas estas condiciones.',
  },
  {
    heading: '2. Alta y prueba de 15 días',
    body: 'Al darte de alta dispones de una prueba gratuita de 15 días, sin tarjeta. Al terminar la prueba puedes activar una suscripción de pago; si no lo haces, la cuenta se bloquea.',
  },
  {
    heading: '3. Precio y facturación',
    body: 'El precio depende del número de farmacias, centros y usuarios contratados, y se muestra antes de contratar (impuestos aparte). La facturación y el cobro los gestiona Stripe de forma periódica y recurrente.',
  },
  {
    heading: '4. Cambio de plan y prorrateo',
    body: 'Puedes cambiar las cantidades de tu plan en cualquier momento. Los cambios se prorratean en la siguiente factura según el tiempo restante del periodo. No puedes contratar menos de lo que ya estás usando.',
  },
  {
    heading: '5. Impago y bloqueo',
    body: 'Si un cobro falla, se te avisará y podrás actualizar tu método de pago. Si el impago persiste o termina la prueba sin suscripción, la cuenta se bloquea y solo podrás acceder a la pantalla de pago.',
  },
  {
    heading: '6. Borrado de datos',
    body: 'Si la cuenta permanece bloqueada, sus datos se eliminan de forma definitiva a los 30 días del bloqueo. Reactivar la suscripción antes de ese plazo conserva tus datos.',
  },
  {
    heading: '7. Responsabilidades',
    body: 'El titular es responsable de la veracidad de los datos introducidos y del uso que hagan sus usuarios. Gesfar se presta tal cual, sin garantía de disponibilidad ininterrumpida, y no responde de daños indirectos en la medida permitida por la ley.',
  },
  {
    heading: '8. Legislación y jurisdicción',
    body: 'Estas condiciones se rigen por la legislación española. Para cualquier controversia serán competentes los juzgados que correspondan conforme a la normativa de consumidores y usuarios o, en su defecto, los del domicilio del prestador.',
  },
]

export const privacySections: LegalSection[] = [
  {
    heading: '1. Responsable del tratamiento',
    body: '[Razón social, NIF y domicilio del responsable]',
  },
  {
    heading: '2. Finalidad',
    body: 'Tratamos tus datos para crear y gestionar tu cuenta, prestar el servicio, facturar la suscripción, atender incidencias y enviarte comunicaciones necesarias sobre el servicio.',
  },
  {
    heading: '3. Base jurídica',
    body: 'La ejecución del contrato de servicio que aceptas al darte de alta, el cumplimiento de obligaciones legales (fiscales y contables) y nuestro interés legítimo en la seguridad del servicio.',
  },
  {
    heading: '4. Encargados y destinatarios',
    body: 'Utilizamos como encargados a Stripe, para el cobro y la facturación, y a un proveedor de hosting ubicado en la Unión Europea. No cedemos tus datos a terceros salvo obligación legal.',
  },
  {
    heading: '5. Conservación',
    body: 'Conservamos los datos mientras la cuenta esté activa. Si la cuenta queda bloqueada, se eliminan a los 30 días del bloqueo. Los datos de facturación se conservan durante los plazos exigidos por la ley.',
  },
  {
    heading: '6. Derechos',
    body: 'Puedes ejercer los derechos de acceso, rectificación, supresión, limitación, portabilidad y oposición (ARSULIPO), y reclamar ante la Agencia Española de Protección de Datos (aepd.es).',
  },
  {
    heading: '7. Contacto',
    body: 'Para ejercer tus derechos o resolver dudas sobre privacidad, escríbenos a [email de contacto del responsable].',
  },
]
