<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Livewire\Crm\Kpi\Export;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Kpi\KpiExport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * GET /crm/kpi/export/{month}/{file} (S15a spec §2, K18): one CSV of a closed month (summary | entries), UTF-8 with
 * BOM, ";" separated; every download is logged (KpiExport::download). kpi.close + admin / finance, else 403; an open
 * month goes back to the export page, which explains the refusal.
 */
class KpiExportController extends Controller
{
    public function __invoke(string $month, string $file, KpiExport $export): Response|RedirectResponse
    {
        abort_unless(Export::allowed(), 403);

        try {
            $csv = $export->download($month, $file, auth()->user());
        } catch (TransitionNotAllowed) {
            return redirect()->route('crm.kpi.export', ['month' => $month]);
        }

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.self::filename($month, $file).'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public static function filename(string $month, string $file): string
    {
        return 'kpi-'.$month.'-'.__("kpi_ui.export.file_{$file}").'.csv';
    }
}
