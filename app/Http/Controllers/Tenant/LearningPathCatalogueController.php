<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Services\LearningPathReadModel;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LearningPathCatalogueController extends Controller
{
    public function __invoke(Request $request, LearningPathReadModel $readModel): Response
    {
        return Inertia::render('Tenant/LearningPaths/Index', ['paths' => $readModel->activeForTenant($request->user())]);
    }
}
