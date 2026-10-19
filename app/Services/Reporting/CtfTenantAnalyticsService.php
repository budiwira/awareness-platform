<?php

namespace App\Services\Reporting;

use Illuminate\Support\Facades\DB;
use RuntimeException;

class CtfTenantAnalyticsService
{
    /** @return array<string, mixed> */
    public function allTime(): array
    {
        $row = DB::selectOne('SELECT public.ctf_tenant_analytics_projection() AS projection');
        $projection = $row?->projection;

        if (is_string($projection)) {
            $projection = json_decode($projection, true, flags: JSON_THROW_ON_ERROR);
        }

        if (! is_array($projection)) {
            throw new RuntimeException('CTF tenant analytics projection returned an invalid payload.');
        }

        return $projection;
    }
}
