<?php

namespace App\Http\Controllers;

use App\Services\Reporting\PlatformAnalyticsService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PlatformReportController extends Controller
{
    public function __construct(
        private PlatformAnalyticsService $analyticsService
    ) {}

    public function dashboard(Request $request)
    {
        $summary = $this->analyticsService->getPlatformSummary();
        $tenantIndicators = $this->analyticsService->getTenantOperationalIndicators();
        $planDistribution = $this->analyticsService->getPlanDistribution();
        $phishingAdoption = $this->analyticsService->getPhishingAdoption();

        return Inertia::render('Platform/Dashboard', [
            'summary' => $summary,
            'tenant_operational_indicators' => $tenantIndicators,
            'plan_distribution' => $planDistribution,
            'phishing_adoption' => $phishingAdoption,
        ]);
    }

    public function reports(Request $request)
    {
        return Inertia::render('Platform/Reports/Index', [
            'rows' => $this->analyticsService->getTenantReportRows(),
            'learning_sources' => $this->analyticsService->platformLearningSources(),
        ]);
    }
}
