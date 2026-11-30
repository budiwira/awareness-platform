<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\PhishingCampaign;
use App\Models\PhishingTarget;
use App\Services\ExpiredTrialAccess;
use App\Services\TenantEntitlement;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PhishingCampaignController extends Controller
{
    private const READ_ONLY_MESSAGE = 'Pembuatan dan pengiriman kampanye phishing telah dinonaktifkan. Kampanye yang sudah ada tetap tersedia sebagai catatan historis.';

    public function index(Request $request)
    {
        $tenant = $request->user()->tenant;
        $entitlement = app(TenantEntitlement::class);

        if (! app(ExpiredTrialAccess::class)->expired($tenant) && (! $tenant || ! $entitlement->hasFeature($tenant, 'phishing'))) {
            return Inertia::render('Shared/FeatureLocked', [
                'title' => 'Fitur Simulasi Phishing Terkunci',
                'message' => 'Organisasi Anda belum mengaktifkan fitur Simulasi Phishing.',
                'cta' => 'Hubungi admin organisasi untuk upgrade',
            ])->toResponse(request())->setStatusCode(403);
        }

        $campaigns = PhishingCampaign::where('tenant_id', $tenant->id)
            ->withCount('targets')
            ->with('creator:id,name')
            ->orderByDesc('created_at')
            ->get();

        return Inertia::render('Tenant/Phishing/Index', [
            'campaigns' => $campaigns,
        ]);
    }

    public function create(Request $request)
    {
        if ($redirect = app(ExpiredTrialAccess::class)->redirectBlockedGet($request)) {
            return $redirect;
        }

        $tenant = $request->user()->tenant;
        $entitlement = app(TenantEntitlement::class);

        if (! $tenant || ! $entitlement->hasFeature($tenant, 'phishing')) {
            return Inertia::render('Shared/FeatureLocked', [
                'title' => 'Fitur Simulasi Phishing Terkunci',
                'message' => 'Organisasi Anda belum mengaktifkan fitur Simulasi Phishing.',
                'cta' => 'Hubungi admin organisasi untuk upgrade',
            ])->toResponse(request())->setStatusCode(403);
        }

        return Inertia::render('Tenant/Phishing/Create', [
            'readOnlyMessage' => self::READ_ONLY_MESSAGE,
        ])->toResponse($request)->setStatusCode(403);
    }

    public function store(Request $request)
    {
        $tenant = $request->user()->tenant;
        $entitlement = app(TenantEntitlement::class);

        if (! $tenant || ! $entitlement->hasFeature($tenant, 'phishing')) {
            abort(403, 'Fitur tidak tersedia');
        }

        abort(403, self::READ_ONLY_MESSAGE);
    }

    public function show(Request $request, PhishingCampaign $campaign)
    {
        $tenant = $request->user()->tenant;
        $entitlement = app(TenantEntitlement::class);

        if (! $tenant || $campaign->tenant_id !== $tenant->id) {
            abort(403);
        }

        if (! app(ExpiredTrialAccess::class)->expired($tenant) && ! $entitlement->hasFeature($tenant, 'phishing')) {
            return Inertia::render('Shared/FeatureLocked', [
                'title' => 'Fitur Simulasi Phishing Terkunci',
                'message' => 'Organisasi Anda belum mengaktifkan fitur Simulasi Phishing.',
                'cta' => 'Hubungi admin organisasi untuk upgrade',
            ])->toResponse(request())->setStatusCode(403);
        }

        $targets = $campaign->targets()
            ->with('user:id,name,email')
            ->orderBy('clicked_at', 'desc')
            ->orderBy('created_at')
            ->get()
            ->map(fn (PhishingTarget $t, int $key) => [
                'id' => $t->id,
                'user_name' => $t->user->name,
                'user_email' => $t->user->email,
                'status' => $t->status,
                'clicked_at' => $t->clicked_at?->toIso8601String(),
            ]);
        $remediationCourse = Course::query()
            ->whereKey($campaign->remediation_course_id)
            ->with('currentPublishedVersion:id,course_id,title')
            ->first();

        $stats = [
            'total' => $targets->count(),
            'clicked' => $targets->where('status', 'clicked')->count(),
            'click_rate' => $targets->count() > 0
                ? round($targets->where('status', 'clicked')->count() / $targets->count() * 100, 1)
                : 0,
        ];

        return Inertia::render('Tenant/Phishing/Show', [
            'campaign' => [
                'id' => $campaign->id,
                'title' => $campaign->title,
                'sender_name' => $campaign->sender_name,
                'subject' => $campaign->subject,
                'body_template' => $campaign->body_template,
                'status' => $campaign->status,
                'email_snapshot' => $campaign->email_snapshot,
                'remediation_course' => $remediationCourse?->currentPublishedVersion?->title,
                'created_at' => $campaign->created_at->toIso8601String(),
            ],
            'targets' => $targets,
            'stats' => $stats,
        ]);
    }

    public function send(Request $request, PhishingCampaign $campaign)
    {
        $tenant = $request->user()->tenant;
        $entitlement = app(TenantEntitlement::class);

        if (! $tenant || $campaign->tenant_id !== $tenant->id) {
            abort(403);
        }

        if (! $entitlement->hasFeature($tenant, 'phishing')) {
            abort(403, 'Fitur tidak tersedia');
        }

        abort(403, self::READ_ONLY_MESSAGE);
    }
}
