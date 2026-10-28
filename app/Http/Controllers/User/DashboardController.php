<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Services\LearnerDashboardReadModel;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class DashboardController extends Controller
{
    public function __invoke(Request $request, LearnerDashboardReadModel $readModel): Response
    {
        try {
            return Inertia::render('User/Dashboard', [
                'dashboard' => $readModel->forLearner($request->user()),
                'error' => null,
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return Inertia::render('User/Dashboard', [
                'dashboard' => null,
                'error' => 'Dashboard belum dapat dimuat. Silakan coba lagi.',
            ]);
        }
    }
}
