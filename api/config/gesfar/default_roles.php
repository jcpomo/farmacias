<?php

declare(strict_types=1);

return [
    'Titular' => ['protected' => true, 'permissions' => '*'],
    'Farmacéutico' => ['protected' => false, 'permissions' => [
        'dashboard.view', 'pharmacies.view', 'users.view',
        'centers.view', 'centers.create', 'centers.update', 'centers.manage_documents', 'centers.download_report',
        'shipments.view', 'shipments.create', 'shipments.update', 'shipments.delete', 'shipments.restore',
        'shipments.publish', 'shipments.depart', 'shipments.deliver', 'shipments.cancel', 'shipments.fail', 'shipments.return',
        'shipments.add_photo', 'shipments.add_temperature', 'shipments.download_pdf',
        'incidents.view', 'incidents.create', 'incidents.update', 'incidents.resolve', 'incidents.comment',
    ]],
    'Técnico' => ['protected' => false, 'permissions' => [
        'dashboard.view',
        'centers.view', 'centers.view_assigned_only', 'centers.manage_documents', 'centers.download_report',
        'incidents.view', 'incidents.create', 'incidents.comment',
    ]],
    'Conductor' => ['protected' => false, 'permissions' => [
        'dashboard.view',
        'shipments.view', 'shipments.view_assigned_only', 'shipments.depart', 'shipments.deliver',
        'shipments.fail', 'shipments.return', 'shipments.add_photo', 'shipments.add_temperature', 'shipments.download_pdf',
    ]],
];
