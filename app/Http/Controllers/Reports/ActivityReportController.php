<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\Pdf\PdfDocument;
use App\Support\Reports\ActivityPeriod;
use App\Support\Reports\ActivityReport;
use App\Support\Reports\PersonalActivity;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Rapports d'activité en PDF, pour une semaine (du mardi au lundi), un mois ou des dates libres :
 * celui de l'équipe pour le gérant et le superviseur (limité à ses sites), et le sien pour
 * l'hôtesse ou le commercial.
 */
class ActivityReportController extends Controller
{
    /** Rapport de l'équipe : présence, ventes, objectifs et points à suivre. */
    public function team(Request $request): Response
    {
        $user = $request->user();
        $company = $user->company;
        $period = ActivityPeriod::fromRequest($request, $this->timezone($request));
        $report = new ActivityReport($company, $period, $user);

        AuditLog::record('reports.exported', $company, new: [
            'format' => 'activity-pdf',
            'from' => $period->from->toDateString(),
            'to' => $period->to->toDateString(),
        ]);

        return PdfDocument::download('pdf.activity-report', [
            'title' => 'Rapport d’activité',
            'subtitle' => ucfirst($period->label()),
            'company' => $company,
            'logo' => PdfDocument::logo($company),
            'currency' => $company->currency ?: 'XAF',
            'period' => $period,
            // Un superviseur ne voit que ses sites : le document le dit
            'scope' => $user->managedSiteIds() !== null ? 'Sites suivis par '.$user->name : null,
            ...$report->build(),
        ], $report->filename());
    }

    /** Rapport personnel de l'hôtesse ou du commercial connecté. */
    public function mine(Request $request): Response
    {
        $user = $request->user();
        $company = $user->company;
        $period = ActivityPeriod::fromRequest($request, $this->timezone($request));
        $report = new PersonalActivity($user, $period);

        return PdfDocument::download('pdf.personal-activity', [
            'title' => 'Rapport d’activité',
            'subtitle' => $user->name.' · '.$period->label(),
            'company' => $company,
            'logo' => PdfDocument::logo($company),
            'currency' => $company->currency ?: 'XAF',
            'period' => $period,
            'user' => $user,
            ...$report->build(),
        ], $report->filename());
    }

    private function timezone(Request $request): string
    {
        return $request->user()->company?->timezone ?: config('app.timezone');
    }
}
