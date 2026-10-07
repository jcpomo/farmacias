<?php

declare(strict_types=1);

return [
    'pharmacies' => ['label' => 'Farmacias', 'permissions' => [
        'pharmacies.view' => 'Ver farmacias',
        'pharmacies.create' => 'Crear farmacias',
        'pharmacies.update' => 'Editar farmacias',
        'pharmacies.delete' => 'Eliminar farmacias',
        'pharmacies.access_all' => 'Acceso a todas las farmacias de la cuenta',
    ]],
    'users' => ['label' => 'Usuarios', 'permissions' => [
        'users.view' => 'Ver usuarios',
        'users.create' => 'Crear usuarios',
        'users.update' => 'Editar usuarios',
        'users.delete' => 'Eliminar usuarios',
    ]],
    'roles' => ['label' => 'Roles', 'permissions' => [
        'roles.manage' => 'Gestionar roles y permisos',
    ]],
    'centers' => ['label' => 'Centros', 'permissions' => [
        'centers.view' => 'Ver centros',
        'centers.view_assigned_only' => 'Solo centros asignados',
        'centers.create' => 'Crear centros',
        'centers.update' => 'Editar centros',
        'centers.delete' => 'Eliminar centros',
        'centers.manage_documents' => 'Gestionar documentos de centros',
        'centers.download_report' => 'Descargar informe del centro',
    ]],
    'shipments' => ['label' => 'Albaranes', 'permissions' => [
        'shipments.view' => 'Ver albaranes',
        'shipments.view_assigned_only' => 'Solo albaranes asignados',
        'shipments.create' => 'Crear albaranes',
        'shipments.update' => 'Editar albaranes',
        'shipments.delete' => 'Enviar albaranes a la papelera',
        'shipments.restore' => 'Restaurar albaranes',
        'shipments.force_delete' => 'Eliminar albaranes definitivamente',
        'shipments.publish' => 'Publicar albaranes',
        'shipments.depart' => 'Iniciar ruta',
        'shipments.deliver' => 'Confirmar entrega',
        'shipments.cancel' => 'Cancelar albaranes',
        'shipments.fail' => 'Marcar entrega fallida',
        'shipments.return' => 'Registrar devolución',
        'shipments.add_photo' => 'Añadir fotos',
        'shipments.add_temperature' => 'Registrar temperaturas',
        'shipments.download_pdf' => 'Descargar PDF',
    ]],
    'incidents' => ['label' => 'Incidencias', 'permissions' => [
        'incidents.view' => 'Ver incidencias',
        'incidents.create' => 'Crear incidencias',
        'incidents.update' => 'Editar incidencias',
        'incidents.delete' => 'Eliminar incidencias',
        'incidents.resolve' => 'Resolver incidencias',
        'incidents.comment' => 'Comentar incidencias',
    ]],
    'audit' => ['label' => 'Auditoría', 'permissions' => [
        'audit.view' => 'Ver registro de auditoría',
    ]],
    'dashboard' => ['label' => 'Panel', 'permissions' => [
        'dashboard.view' => 'Ver panel de inicio',
    ]],
    'billing' => ['label' => 'Suscripción', 'permissions' => [
        'billing.manage' => 'Gestionar la suscripción y la facturación',
    ]],
];
