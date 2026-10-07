<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Exceptions\TrialProvisioningException;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TrialProvisioningService
{
    public function __construct(private TrialAuditLogger $audit) {}

    /** @param array{name: string, email: string, password: string} $attributes */
    public function provision(array $attributes): User
    {
        $package = $this->resolvePackage();
        $this->durationDays();

        $tenantId = (string) Str::uuid();
        $slug = 'workspace-'.str_replace('-', '', $tenantId);

        try {
            return DB::transaction(function () use ($attributes, $package, $tenantId, $slug): User {
                DB::statement("SELECT set_config('app.tenant_id', ?, true), set_config('app.auth_email', ?, true)", [
                    $tenantId,
                    $attributes['email'],
                ]);

                if (User::where('email', $attributes['email'])->exists()) {
                    throw ValidationException::withMessages([
                        'email' => $this->duplicateMessage(),
                    ]);
                }

                $tenant = Tenant::forceCreate([
                    'id' => $tenantId,
                    'name' => 'SecurAware Workspace',
                    'slug' => $slug,
                    'status' => 'active',
                ]);

                $user = User::create([
                    'tenant_id' => $tenant->id,
                    'name' => $attributes['name'],
                    'email' => $attributes['email'],
                    'password' => $attributes['password'],
                    'role' => UserRole::TenantAdmin,
                    'is_active' => true,
                ]);

                $subscription = Subscription::create([
                    'tenant_id' => $tenant->id,
                    'package_id' => $package->id,
                    'kind' => 'trial',
                    'status' => 'pending_verification',
                    'started_at' => null,
                    'ends_at' => null,
                ]);

                $this->audit->provisioned($tenant, $subscription);

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'email' => $this->duplicateMessage(),
            ]);
        }
    }

    public function durationDays(): int
    {
        $duration = config('securaware.trial.duration_days');

        if (! is_int($duration) || $duration < 1 || $duration > 365) {
            throw new TrialProvisioningException('Konfigurasi durasi trial tidak valid.');
        }

        return $duration;
    }

    private function resolvePackage(): Package
    {
        $slug = config('securaware.trial.package_slug');

        if (! is_string($slug) || trim($slug) === '') {
            throw new TrialProvisioningException('Konfigurasi paket trial tidak valid.');
        }

        $packages = Package::where('slug', $slug)->get();

        if ($packages->count() !== 1 || ! $packages->first()?->is_active) {
            throw new TrialProvisioningException('Paket trial belum tersedia.');
        }

        return $packages->first();
    }

    private function duplicateMessage(): string
    {
        return 'Pendaftaran tidak dapat diproses. Gunakan email lain atau masuk ke akun yang sudah ada.';
    }
}
