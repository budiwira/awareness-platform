<?php

namespace App\Http\Controllers;

use App\Http\Requests\Tenant\CourseReportExportRequest;
use App\Http\Requests\Tenant\CourseReportRequest;
use App\Models\User;
use App\Services\ExpiredTrialAccess;
use App\Services\Reporting\Course\CourseReportingReadModel;
use App\Services\Reporting\Course\SecureCsvExporter;
use App\Services\Reporting\TenantReportService;
use App\Services\TenantEntitlement;
use App\Support\Audit\Audit;
use Illuminate\Http\Request;
use Inertia\Inertia;

class TenantReportController extends Controller
{
    public function __construct(
        private TenantReportService $reportService,
        private TenantEntitlement $entitlement,
        private CourseReportingReadModel $courseReporting,
        private SecureCsvExporter $csvExporter,
    ) {}

    public function index(CourseReportRequest $request)
    {
        $tenant = $request->user()->tenant;

        return Inertia::render('Tenant/Reports/Index', [
            'report' => $this->courseReporting->forTenant($tenant->id, $request->reportFilters()),
        ]);
    }

    public function export(CourseReportExportRequest $request)
    {
        $tenant = $request->user()->tenant;

        if ($redirect = app(ExpiredTrialAccess::class)->redirectBlockedGet($request)) {
            return $redirect;
        }

        // Gate: reports_export feature
        if (! $this->entitlement->hasFeature($tenant, 'reports_export')) {
            return Inertia::render('Shared/FeatureLocked', [
                'feature' => 'Export Reports',
                'message' => 'Fitur export laporan tidak tersedia di Package Anda.',
                'cta' => 'Upgrade ke Package Pro atau Enterprise untuk mengakses fitur ini.',
            ]);
        }

        $export = $this->csvExporter->export(
            $tenant->id,
            $request->reportType(),
            $request->reportFilters(),
        );
        Audit::logAs($request->user(), 'course.reporting_csv_exported', null, [
            'report_type' => $request->reportType(),
            'filters' => $export['normalized_filters'],
            'row_count' => $export['row_count'],
        ]);

        return response($export['content'])
            ->header('Content-Type', 'text/csv; charset=UTF-8')
            ->header('Content-Disposition', 'attachment; filename="'.$export['filename'].'"')
            ->header('X-Content-Type-Options', 'nosniff');
    }

    public function showUser(Request $request, User $user)
    {
        // RLS check: tenant admin can only view users from their own tenant
        if ($user->tenant_id !== $request->user()->tenant_id) {
            abort(403, 'Unauthorized access to user from another tenant.');
        }

        $report = $this->reportService->getUserDetailReport($user);

        return Inertia::render('Tenant/UserDetailReport', [
            'report' => $report,
        ]);
    }
}
