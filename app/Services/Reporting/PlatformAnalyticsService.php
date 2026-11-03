<?php

namespace App\Services\Reporting;

use App\Enums\UserRole;
use App\Models\Package;
use App\Models\PhishingCampaign;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PlatformAnalyticsService
{
    public function __construct(private LearningEvidenceReconciliation $learningEvidence) {}

    /**
     * Get platform-wide analytics summary
     */
    public function getPlatformSummary(): array
    {
        $totalTenants = Tenant::count();

        // Active tenants: have active subscription
        $activeTenants = Tenant::whereHas('subscriptions', function ($q) {
            $q->where('status', 'active');
        })->count();

        // Total users across all tenants
        $totalUsers = User::whereNull('deleted_at')->count();

        $learning = $this->platformLearningSources();

        return [
            'total_tenants' => $totalTenants,
            'active_tenants' => $activeTenants,
            'total_users' => $totalUsers,
            'course_learning' => $learning['course'],
            'legacy_history' => $learning['legacy'],
        ];
    }

    /** @return array{course: array<string, mixed>, legacy: array<string, mixed>} */
    public function platformLearningSources(): array
    {
        $rows = $this->getTenantReportRows();
        $course = collect($rows)->pluck('course');
        $legacy = collect($rows)->pluck('legacy');

        return [
            'course' => [
                'source' => 'canonical_course',
                'assignments' => (int) $course->sum('total_assignments'),
                'completed' => (int) $course->sum('completed'),
                'needs_attention' => (int) $course->sum('needs_attention'),
                'average_pretest' => $this->weightedAverage($course, 'average_pretest', 'pretest_evidence_count'),
                'average_best_posttest' => $this->weightedAverage($course, 'average_best_posttest', 'posttest_evidence_count'),
                'average_learning_gain' => $this->weightedAverage($course, 'average_learning_gain', 'learning_gain_evidence_count'),
            ],
            'legacy' => [
                'source' => 'legacy_training',
                'assignments' => (int) $legacy->sum('total_assignments'),
                'completed' => (int) $legacy->sum('completed'),
                'average_historical_score' => $this->weightedAverage($legacy, 'average_historical_score', 'historical_score_evidence_count'),
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getTenantReportRows(): array
    {
        $userCounts = DB::table('users')
            ->select('tenant_id')
            ->selectRaw('COUNT(*) AS users_count')
            ->whereNotNull('tenant_id')
            ->whereNull('deleted_at')
            ->groupBy('tenant_id');

        return DB::table('tenants')
            ->leftJoinSub($userCounts, 'user_counts', 'user_counts.tenant_id', '=', 'tenants.id')
            ->orderBy('tenants.name')
            ->get([
                'tenants.id',
                'tenants.name',
                DB::raw('COALESCE(user_counts.users_count, 0) AS users'),
                DB::raw("(SELECT id FROM users reporting_users WHERE reporting_users.tenant_id = tenants.id AND reporting_users.role = 'tenant_admin' AND reporting_users.is_active = true AND reporting_users.deleted_at IS NULL ORDER BY reporting_users.id LIMIT 1) AS reporting_actor_id"),
            ])
            ->map(function ($tenant): array {
                $sources = $tenant->reporting_actor_id === null
                    ? $this->emptyLearningSources()
                    : $this->readTenantEvidence((string) $tenant->id, (int) $tenant->reporting_actor_id);
                $courseAssignments = (int) $sources['course']['total_assignments'];
                $courseCompleted = (int) $sources['course']['completed'];
                $legacyAssignments = (int) $sources['legacy']['total_assignments'];
                $legacyCompleted = (int) $sources['legacy']['completed'];

                return [
                    'id' => (string) $tenant->id,
                    'name' => (string) $tenant->name,
                    'users' => (int) $tenant->users,
                    'course_data_available' => $tenant->reporting_actor_id !== null,
                    'course' => $sources['course'] + [
                        'completion_rate' => $courseAssignments > 0 ? round(($courseCompleted / $courseAssignments) * 100, 1) : null,
                    ],
                    'legacy' => $sources['legacy'] + [
                        'completion_rate' => $legacyAssignments > 0 ? round(($legacyCompleted / $legacyAssignments) * 100, 1) : null,
                    ],
                ];
            })
            ->all();
    }

    /** Return raw legacy and phishing context without a synthetic risk score. */
    public function getTenantOperationalIndicators(): array
    {
        $tenants = Tenant::withCount('users')
            ->with('subscriptions.Package')
            ->get();

        $indicators = [];

        foreach ($tenants as $tenant) {
            $totalAssignments = DB::table('module_assignments')
                ->where('tenant_id', $tenant->id)
                ->count();

            $completedAssignments = DB::table('module_assignments')
                ->where('tenant_id', $tenant->id)
                ->where('status', 'completed')
                ->count();

            $completionRate = $totalAssignments > 0
                ? round(($completedAssignments / $totalAssignments) * 100, 1)
                : 0;

            $phishingClicked = DB::table('phishing_targets')
                ->whereIn('campaign_id', function ($q) use ($tenant) {
                    $q->select('id')
                        ->from('phishing_campaigns')
                        ->where('tenant_id', $tenant->id);
                })
                ->whereNotNull('clicked_at')
                ->count();

            $avgScore = DB::table('module_assignments')
                ->where('tenant_id', $tenant->id)
                ->where('status', 'completed')
                ->whereNotNull('score')
                ->avg('score') ?? 0;

            $currentSubscription = $tenant->currentSubscription();

            $indicators[] = [
                'tenant_id' => $tenant->id,
                'tenant_name' => $tenant->name,
                'users_count' => $tenant->users_count,
                'completion_rate' => $completionRate,
                'avg_score' => round($avgScore, 1),
                'phishing_clicked' => $phishingClicked,
                'current_plan' => $currentSubscription->Package->name ?? 'No Package',
            ];
        }

        usort($indicators, fn (array $left, array $right): int => strcasecmp($left['tenant_name'], $right['tenant_name']));

        return array_slice($indicators, 0, 5);
    }

    /** @param Collection<int, array<string, mixed>> $rows */
    private function weightedAverage($rows, string $averageKey, string $countKey): ?float
    {
        $evidenceCount = (int) $rows->sum($countKey);
        if ($evidenceCount === 0) {
            return null;
        }

        $weightedTotal = $rows->sum(fn (array $row): float => (float) ($row[$averageKey] ?? 0) * (int) ($row[$countKey] ?? 0));

        return round($weightedTotal / $evidenceCount, 1);
    }

    /** @return array{course: array<string, mixed>, legacy: array<string, mixed>} */
    private function readTenantEvidence(string $tenantId, int $actorId): array
    {
        return DB::transaction(function () use ($tenantId, $actorId): array {
            $previous = DB::selectOne("SELECT current_setting('app.tenant_id', true) AS tenant_id, current_setting('app.user_id', true) AS user_id, current_setting('app.role', true) AS role");
            DB::statement("SELECT set_config('app.tenant_id', ?, true), set_config('app.user_id', ?, true), set_config('app.role', ?, true)", [
                $tenantId,
                (string) $actorId,
                UserRole::TenantAdmin->value,
            ]);

            try {
                return $this->learningEvidence->forTenant($tenantId);
            } finally {
                DB::statement("SELECT set_config('app.tenant_id', ?, true), set_config('app.user_id', ?, true), set_config('app.role', ?, true)", [
                    $previous->tenant_id ?? '',
                    $previous->user_id ?? '',
                    $previous->role ?? '',
                ]);
            }
        });
    }

    /** @return array{course: array<string, mixed>, legacy: array<string, mixed>} */
    private function emptyLearningSources(): array
    {
        return [
            'course' => ['total_assignments' => 0, 'assigned' => 0, 'in_progress' => 0, 'needs_attention' => 0, 'completed' => 0, 'cancelled' => 0, 'average_pretest' => null, 'pretest_evidence_count' => 0, 'average_best_posttest' => null, 'posttest_evidence_count' => 0, 'average_learning_gain' => null, 'learning_gain_evidence_count' => 0],
            'legacy' => ['total_assignments' => 0, 'completed' => 0, 'average_historical_score' => null, 'historical_score_evidence_count' => 0],
        ];
    }

    /**
     * Get Package distribution
     */
    public function getPlanDistribution(): array
    {
        $packages = Package::withCount(['subscriptions' => function ($q) {
            $q->where('status', 'active');
        }])->get();

        $distribution = [];
        foreach ($packages as $Package) {
            $distribution[] = [
                'plan_name' => $Package->name,
                'plan_slug' => $Package->slug,
                'tenant_count' => $Package->subscriptions_count,
            ];
        }

        return $distribution;
    }

    /**
     * Get phishing adoption metrics
     */
    public function getPhishingAdoption(): array
    {
        $tenantsWithPhishing = Tenant::whereHas('subscriptions.Package', function ($q) {
            $q->where('is_active', true)
                ->whereJsonContains('features', 'phishing');
        })->count();

        $tenantsActivelySending = Tenant::whereHas('subscriptions.Package', function ($q) {
            $q->where('is_active', true)
                ->whereJsonContains('features', 'phishing');
        })
            ->whereHas('users', function ($q) {
                $q->whereHas('phishingCampaignsCreated');
            })
            ->count();

        $totalCampaigns = PhishingCampaign::count();

        return [
            'tenants_with_phishing_feature' => $tenantsWithPhishing,
            'tenants_actively_sending' => $tenantsActivelySending,
            'total_campaigns_sent' => $totalCampaigns,
        ];
    }
}
