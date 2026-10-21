<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\CtfEvent;
use App\Services\CtfEventAnalyticsProjection;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CtfEventAnalyticsController extends Controller
{
    public function __invoke(Request $request, CtfEvent $event, CtfEventAnalyticsProjection $analytics): Response
    {
        $actor = $request->user();
        abort_if($actor === null, 401);

        return Inertia::render('Tenant/Ctf/Events/Analytics', [
            'analytics' => $analytics->forEvent($actor, $event),
        ]);
    }
}
