<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\LearningPath;
use App\Services\LearningPathReadModel;
use App\Services\LearningPathService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LearningPathController extends Controller
{
    public function __construct(
        private readonly LearningPathService $service,
        private readonly LearningPathReadModel $readModel,
    ) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Platform/LearningPaths/Index', ['paths' => $this->readModel->platformIndex($request->user())]);
    }

    public function create(Request $request): Response
    {
        abort_unless($request->user()->isSuperAdmin() && $request->user()->is_active, 403);

        return Inertia::render('Platform/LearningPaths/Create');
    }

    public function store(Request $request): RedirectResponse
    {
        $path = $this->service->create($request->user(), $request->validate($this->createRules()));

        return redirect()->route('platform.learning-paths.edit', $path)->with('success', 'Draft Learning Path berhasil dibuat. Tambahkan Course sebelum aktivasi.');
    }

    public function edit(Request $request, LearningPath $learningPath): Response
    {
        return Inertia::render('Platform/LearningPaths/Edit', $this->readModel->platformDetail($request->user(), $learningPath));
    }

    public function update(Request $request, LearningPath $learningPath): RedirectResponse
    {
        $this->service->updateMetadata($request->user(), $learningPath, $request->validate($this->updateRules()));

        return back()->with('success', 'Detail Learning Path berhasil diperbarui.');
    }

    public function syncCourses(Request $request, LearningPath $learningPath): RedirectResponse
    {
        $validated = $request->validate([
            'courses' => ['present', 'array'],
            'courses.*.course_id' => ['required', 'integer', 'distinct'],
            'courses.*.is_required' => ['required', 'boolean'],
        ]);
        $this->service->syncCourses($request->user(), $learningPath, $validated['courses']);

        return back()->with('success', 'Urutan Course berhasil disimpan.');
    }

    public function activate(Request $request, LearningPath $learningPath): RedirectResponse
    {
        $this->service->activate($request->user(), $learningPath);

        return back()->with('success', 'Learning Path aktif dan tersedia untuk penugasan berikutnya.');
    }

    public function deactivate(Request $request, LearningPath $learningPath): RedirectResponse
    {
        $this->service->deactivate($request->user(), $learningPath);

        return back()->with('success', 'Learning Path dinonaktifkan tanpa menghapus identitas atau riwayat.');
    }

    /** @return array<string, mixed> */
    private function createRules(): array
    {
        return ['code' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'], ...$this->updateRules()];
    }

    /** @return array<string, mixed> */
    private function updateRules(): array
    {
        return ['name' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string']];
    }
}
