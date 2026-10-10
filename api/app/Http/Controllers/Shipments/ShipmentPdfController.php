<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shipments;

use App\Http\Controllers\Controller;
use App\Models\Shipment;
use App\Services\Shipments\ShipmentReport;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

class ShipmentPdfController extends Controller
{
    public function __invoke(Shipment $shipment, ShipmentReport $report): Response
    {
        return Pdf::loadView('reports.shipment', $report->data($shipment))
            ->setPaper('a4', 'portrait')
            ->download($report->filename($shipment));
    }
}
