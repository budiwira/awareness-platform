<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AwarenessProgram;
use App\Services\AwarenessProgramLearnerReadModel;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AwarenessProgramController extends Controller
{
    public function __construct(private readonly AwarenessProgramLearnerReadModel $readModel) {}

    public function index(Request $request): Response
    {
        return Inertia::render('User/AwarenessPrograms/Index', $this->readModel->index($request->user()) + [
            'error' => null,
        ]);
    }

    public function show(Request $request, AwarenessProgram $awarenessProgram): Response
    {
        return Inertia::render('User/AwarenessPrograms/Show', [
            'program' => $this->readModel->detail($request->user(), $awarenessProgram),
            'error' => null,
        ]);
    }
}
