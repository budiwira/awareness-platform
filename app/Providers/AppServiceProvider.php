<?php

namespace App\Providers;

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\ModuleAssignment;
use App\Models\QuizAttempt;
use App\Models\TtxScenarioTemplate;
use App\Models\TtxSession;
use App\Models\User;
use App\Observers\ModuleAssignmentObserver;
use App\Observers\QuizAttemptObserver;
use App\Policies\CoursePolicy;
use App\Policies\CourseVersionPolicy;
use App\Policies\TtxScenarioTemplatePolicy;
use App\Policies\TtxSessionPolicy;
use App\Support\Database\DestructiveDatabaseGuard;
use App\Support\Tenant\CurrentTenant;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(CurrentTenant::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            Event::listen(CommandStarting::class, function (CommandStarting $event): void {
                $this->app->make(DestructiveDatabaseGuard::class)->assertCommandIsSafe($event);
            });
        }

        RateLimiter::for('trial-registration', function (Request $request): array {
            $email = mb_strtolower(trim((string) $request->input('email')));
            $response = fn () => back()->withErrors([
                'email' => 'Terlalu banyak percobaan pendaftaran. Silakan coba lagi nanti.',
            ]);

            return [
                Limit::perHour((int) config('securaware.trial.registration_limits.email_per_hour', 3))
                    ->by('trial-email:'.hash('sha256', $email))
                    ->response($response),
                Limit::perHour((int) config('securaware.trial.registration_limits.ip_per_hour', 20))
                    ->by('trial-ip:'.$request->ip())
                    ->response($response),
            ];
        });

        RateLimiter::for('course-video-progress', function (Request $request): Limit {
            $assignment = $request->route('courseAssignment');
            $actor = $request->user();
            $identity = implode(':', [
                $actor === null ? 'guest' : $actor->id,
                is_object($assignment) && method_exists($assignment, 'getRouteKey') ? $assignment->getRouteKey() : ($assignment ?? 'assignment'),
                $request->route('item') ?? 'item',
                $request->input('session_id', 'session'),
            ]);

            return Limit::perMinute(30)->by('course-video:'.hash('sha256', $identity));
        });

        RateLimiter::for('ctf-submissions', function (string $tenantId, int $userId, int $versionId): Limit {
            $identity = implode(':', [$tenantId, $userId, $versionId]);

            return Limit::perMinute((int) config('ctf.submissions_per_minute', 5))
                ->by('ctf-submission:'.hash('sha256', $identity));
        });

        RateLimiter::for('ctf-event-actor-submissions', function (string $tenantId, int $eventId, int $userId, int $eventChallengeId): Limit {
            $identity = implode(':', [$tenantId, $eventId, $userId, $eventChallengeId]);

            return Limit::perMinute((int) config('ctf.event_actor_submissions_per_minute', 5))
                ->by('ctf-event-actor-submission:'.hash('sha256', $identity));
        });

        RateLimiter::for('ctf-event-team-submissions', function (string $tenantId, int $eventId, int $teamId, int $eventChallengeId): Limit {
            $identity = implode(':', [$tenantId, $eventId, $teamId, $eventChallengeId]);

            return Limit::perMinute((int) config('ctf.event_team_submissions_per_minute', 20))
                ->by('ctf-event-team-submission:'.hash('sha256', $identity));
        });

        Gate::policy(Course::class, CoursePolicy::class);
        Gate::policy(CourseVersion::class, CourseVersionPolicy::class);
        Gate::policy(TtxSession::class, TtxSessionPolicy::class);
        Gate::policy(TtxScenarioTemplate::class, TtxScenarioTemplatePolicy::class);
        // Register observers
        QuizAttempt::observe(QuizAttemptObserver::class);
        ModuleAssignment::observe(ModuleAssignmentObserver::class);

        Gate::define('access-platform-dashboard', function (User $user): bool {
            return $user->is_active && $user->role === UserRole::SuperAdmin;
        });

        Gate::define('access-tenant-dashboard', function (User $user): bool {
            return $user->is_active
                && $user->role === UserRole::TenantAdmin
                && $user->tenant_id !== null;
        });

        Gate::define('access-user-dashboard', function (User $user): bool {
            return $user->is_active
                && $user->role === UserRole::User
                && $user->tenant_id !== null;
        });
    }
}
