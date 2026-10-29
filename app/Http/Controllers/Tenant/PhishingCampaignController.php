<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Mail\PhishingSimMail;
use App\Models\Course;
use App\Models\PhishingCampaign;
use App\Models\PhishingTarget;
use App\Models\User;
use App\Services\CourseAssignmentService;
use App\Services\ExpiredTrialAccess;
use App\Services\TenantEntitlement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class PhishingCampaignController extends Controller
{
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

        $users = User::where('tenant_id', $tenant->id)
            ->select('id', 'name', 'email')
            ->orderBy('name')
            ->get();

        return Inertia::render('Tenant/Phishing/Create', [
            'users' => $users,
            'remediation_courses' => $this->remediationCourseOptions($request),
        ]);
    }

    public function store(Request $request)
    {
        $tenant = $request->user()->tenant;
        $entitlement = app(TenantEntitlement::class);

        if (! $tenant || ! $entitlement->hasFeature($tenant, 'phishing')) {
            abort(403, 'Fitur tidak tersedia');
        }

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'sender_name' => 'required|string|max:255',
            'subject' => 'required|string|max:255',
            'body_template' => 'required|string',
            'remediation_course_id' => ['required', 'integer'],
            'target_user_ids' => 'required|array|min:1',
            'target_user_ids.*' => [
                'integer',
                Rule::exists('users', 'id')->where(fn ($query) => $query
                    ->where('tenant_id', $tenant->id)
                    ->where('role', 'user')
                    ->where('is_active', true)
                    ->whereNull('deleted_at')),
            ],
        ]);

        $remediationCourse = $this->assertRemediationCourse($request, (int) $validated['remediation_course_id']);

        $campaign = PhishingCampaign::create([
            'tenant_id' => $tenant->id,
            'title' => $validated['title'],
            'sender_name' => $validated['sender_name'],
            'subject' => $validated['subject'],
            'body_template' => $validated['body_template'],
            'status' => 'draft',
            'created_by' => $request->user()->id,
            'remediation_course_id' => $remediationCourse->id,
        ]);

        // Create targets
        foreach ($validated['target_user_ids'] as $userId) {
            PhishingTarget::create([
                'campaign_id' => $campaign->id,
                'user_id' => $userId,
                'token' => Str::random(64),
                'status' => 'sent',
            ]);
        }

        return redirect()->route('tenant.phishing.show', $campaign->id)
            ->with('success', 'Kampanye berhasil dibuat');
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

        if ($campaign->status !== 'draft') {
            return back()->withErrors(['status' => 'Kampanye sudah dikirim']);
        }

        if ($campaign->remediation_course_id === null) {
            return back()->withErrors(['remediation_course_id' => 'Pilih Course remediasi sebelum kampanye dikirim.']);
        }
        $this->assertRemediationCourse($request, (int) $campaign->remediation_course_id);

        // Save email snapshot
        $campaign->update([
            'status' => 'running',
            'email_snapshot' => [
                'subject' => $campaign->subject,
                'body' => $campaign->body_template,
            ],
        ]);

        // Send emails
        $targets = $campaign->targets;
        foreach ($targets as $target) {
            Mail::to($target->user->email)->send(
                new PhishingSimMail(
                    $target,
                    $campaign->sender_name,
                    $campaign->subject,
                    $campaign->body_template
                )
            );
        }

        return back()->with('success', 'Email simulasi berhasil dikirim');
    }

    /** @return array<int, array{id: int, title: string, version_number: int}> */
    private function remediationCourseOptions(Request $request): array
    {
        $subscription = $request->user()->tenant?->currentSubscription();
        if (! $subscription) {
            return [];
        }

        return Course::query()
            ->whereIn('id', $subscription->package->courses()->pluck('courses.id'))
            ->whereNull('retired_at')
            ->whereNotNull('current_published_version_id')
            ->with('currentPublishedVersion:id,course_id,title,version_number')
            ->orderBy('code')
            ->get()
            ->map(fn (Course $course): array => [
                'id' => $course->id,
                'title' => (string) $course->currentPublishedVersion?->title,
                'version_number' => (int) $course->currentPublishedVersion?->version_number,
            ])
            ->filter(fn (array $course): bool => $course['title'] !== '')
            ->values()
            ->all();
    }

    private function assertRemediationCourse(Request $request, int $courseId): Course
    {
        $course = Course::query()->whereKey($courseId)->whereNull('retired_at')->first();
        if (! $course || ! $course->currentPublishedVersion()->where('state', 'published')->exists()) {
            throw ValidationException::withMessages(['remediation_course_id' => 'Course remediasi harus memiliki versi terbit yang aktif.']);
        }

        try {
            app(CourseAssignmentService::class)->assertTenantCourseEligible((string) $request->user()->tenant_id, $course);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages([
                'remediation_course_id' => $exception->errors()['course_id'][0] ?? 'Course remediasi tidak tersedia untuk organisasi Anda.',
            ]);
        }

        return $course;
    }
}
