<?php

declare(strict_types=1);

namespace App\Http\Controllers\Centers;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\User;
use App\Services\Centers\CenterReport;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class CenterReportController extends Controller
{
    public function __invoke(Request $request, Center $center, CenterReport $report): Response
    {
        $viewer = $request->user();
        assert($viewer instanceof User);

        return Pdf::loadView('reports.center', $report->data($center, $viewer))
            ->setPaper('a4', 'portrait')
            ->download($report->filename($center));
    }
}
