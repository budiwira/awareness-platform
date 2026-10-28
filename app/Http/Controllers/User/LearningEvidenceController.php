<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Services\LearnerEvidenceReadModel;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LearningEvidenceController extends Controller
{
    public function __construct(private readonly LearnerEvidenceReadModel $readModel) {}

    public function certificates(Request $request): Response
    {
        return Inertia::render('User/Progress/Certificates', $this->readModel->certificates($request->user()) + ['error' => null]);
    }

    public function history(Request $request): Response
    {
        return Inertia::render('User/Progress/LearningHistory', $this->readModel->history($request->user()) + ['error' => null]);
    }
}
