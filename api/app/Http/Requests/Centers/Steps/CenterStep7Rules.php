<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers\Steps;

use App\Models\Center;

/**
 * Paso 7 — Procedimientos. Reglas condicionales 11 a 22.
 */
final class CenterStep7Rules extends CenterStepRules
{
    public function step(): int
    {
        return 7;
    }

    public function rules(array $data, ?Center $editing = null): array
    {
        $register = self::yes($data, 'registro_admin');
        $selfAdmin = self::yes($data, 'auto_admin');

        return [
            // 7.1 Obtención
            ...self::single('periodicidad_solicitud'),
            'cada_cuantos_dias' => self::is($data, 'periodicidad_solicitud', 'cada_cierta_cantidad_dias') ? self::integer(1, 365) : self::HIDDEN,
            ...self::yesNo('urgencia_medicacion'),
            'nombre_responsable_pedidos' => self::text(255, true),
            'cargo_responsable_pedidos' => self::text(255, true),
            ...self::single('facturacion_prestacion'),
            ...self::single('solicitud_oficina'),
            'especificar_solicitud' => self::is($data, 'solicitud_oficina', 'otros_medios') ? self::text(255) : self::HIDDEN,
            ...self::single('entrega_medicamentos'),
            'cuantos_dias_entrega' => self::is($data, 'entrega_medicamentos', 'varios_dias_semana') ? self::integer(1, 7, false) : self::HIDDEN,
            ...self::multiple('control_medicacion'),
            'especificar_control_medicacion' => self::contains($data, 'control_medicacion', 'otros_medios') ? self::text(255, true) : self::HIDDEN,
            ...self::single('almacenamiento'),
            'descripcion_almacenamiento' => self::is($data, 'almacenamiento', 'otro') ? self::text(5000) : self::HIDDEN,
            // 7.2 Distribución
            'distribucion_descripcion' => self::text(5000),
            ...self::yesNo('distribucion_sistema_correcto', 'medicamentos_identificados'),
            ...self::single('medicacion_prepara'),
            ...(self::is($data, 'medicacion_prepara', 'semanal', 'varias_veces_semana')
                ? self::multiple('dias_especificar')
                : ['dias_especificar' => self::HIDDEN]),
            ...self::single('quien_prepara'),
            ...self::single('revision_medicacion'),
            ...self::yesNo('sistemas_liquidas'),
            // 7.3 Administración
            ...self::multiple('admin_realiza'),
            ...self::yesNo('registro_admin'),
            ...($register ? self::single('especificar_registro_admin', false) : ['especificar_registro_admin' => self::HIDDEN]),
            'especificar_registro_admin_valor' => $register && self::is($data, 'especificar_registro_admin', 'otros') ? self::text(255) : self::HIDDEN,
            ...($register ? self::multiple('info_registro_admin', false) : ['info_registro_admin' => self::HIDDEN]),
            ...self::yesNo('auto_admin'),
            ...($selfAdmin ? self::single('especificar_auto_admin') : ['especificar_auto_admin' => self::HIDDEN]),
            'especificar_auto_admin_valor' => $selfAdmin && self::is($data, 'especificar_auto_admin', 'otro') ? self::text(255) : self::HIDDEN,
            // 7.4 Destrucción y 7.5 Archivo
            ...self::single('destruccion_medicacion'),
            ...self::single('procedimiento'),
            'tiempo_meses' => self::is($data, 'procedimiento', 'archivan_ordenes_meses') ? self::integer(1, 600, false) : self::HIDDEN,
            ...self::multiple('doc_archivo'),
            // 22. Opcional en el asistente interno; el flujo público (4C) lo sustituye por `accepted`.
            'consentimiento' => ['nullable', 'boolean'],
        ];
    }

    public function normalize(array $validated): array
    {
        $values = parent::normalize($validated);

        // Sin enviar, el consentimiento no cambia: false en el alta (valor por defecto del modelo) y lo guardado al editar.
        if (($validated['consentimiento'] ?? null) === null) {
            unset($values['consentimiento']);
        }

        return $values;
    }
}
