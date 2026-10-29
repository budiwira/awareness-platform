<?php

namespace App\Http\Controllers;

use App\Models\PhishingTarget;
use App\Services\PhishingCourseRemediationService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PhishingTrapController extends Controller
{
    public function show(Request $request, string $token)
    {
        $target = PhishingTarget::where('token', $token)
            ->where('status', 'sent')
            ->first();

        if (! $target) {
            abort(404);
        }

        // Mark as clicked
        $target->update([
            'status' => 'clicked',
            'clicked_at' => now(),
        ]);

        $remedialAssigned = app(PhishingCourseRemediationService::class)->assign($target);

        return Inertia::render('Public/PhishingTeaching', [
            'campaignTitle' => $target->campaign->title,
            'remedialAssigned' => $remedialAssigned,
        ]);
    }
}
