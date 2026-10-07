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
use App\Support\Tenant\CurrentTenant;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(CurrentTenant::class);
    }

    public function boot(): void
    {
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
