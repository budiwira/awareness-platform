<?php

use App\Models\ModuleAssignment;
use App\Models\Quiz;
use App\Models\Tenant;
use App\Models\TrainingModule;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

test('super admin can list training modules', function () {
    $super = User::factory()->superAdmin()->create();
    $module = TrainingModule::create(['title' => 'Phishing 101', 'content' => 'Materi...', 'duration_minutes' => 10]);
    $tenant = Tenant::factory()->create();
    ModuleAssignment::create([
        'tenant_id' => $tenant->id,
        'user_id' => User::factory()->create(['tenant_id' => $tenant->id])->id,
        'training_module_id' => $module->id,
        'status' => 'assigned',
    ]);

    $this->actingAs($super)
        ->get(route('platform.modules.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Platform/TrainingModules/Index')
            ->where('modules.0.is_frozen', true));
});

test('super admin cannot create a new legacy training module after cutover', function () {
    $super = User::factory()->superAdmin()->create();

    $this->actingAs($super)->get(route('platform.modules.create'))->assertStatus(409);
    $this
        ->post(route('platform.modules.store'), [
            'title' => 'Password Security',
            'content_html' => 'Gunakan password kuat...',
            'duration_minutes' => 15,
            'status' => 'published',
        ])
        ->assertStatus(409);

    $this->assertDatabaseMissing('training_modules', ['title' => 'Password Security']);
    $this->assertDatabaseHas('audit_logs', ['action' => 'legacy_module.creation_blocked']);
});

test('platform module preview receives sanitized rich content', function () {
    $super = User::factory()->superAdmin()->create();
    $module = TrainingModule::create([
        'title' => 'Rich preview', 'content' => 'Plain derivative',
        'content_html' => '<h2>Rich heading</h2><script>alert(1)</script>',
        'duration_minutes' => 10,
    ]);

    $this->actingAs($super)->get(route('platform.modules.show', $module))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Platform/TrainingModules/Show')
            ->where('isFrozen', false)
            ->where('module.content_html', '<h2>Rich heading</h2>')
            ->where('module.content', 'Rich heading')
        );
});

test('tenant admin cannot access platform modules', function () {
    $admin = User::factory()->tenantAdmin()->create();

    $this->actingAs($admin)->get(route('platform.modules.index'))->assertForbidden();
});

test('module wizard only offers quizzes belonging to the edited module', function () {
    $super = User::factory()->superAdmin()->create();
    $module = TrainingModule::create(['title' => 'Module', 'content' => 'Materi', 'duration_minutes' => 10]);
    $other = TrainingModule::create(['title' => 'Other', 'content' => 'Materi', 'duration_minutes' => 10]);
    $quiz = Quiz::create(['training_module_id' => $module->id, 'title' => 'Pretest', 'purpose' => 'pretest', 'passing_score' => 50]);
    Quiz::create(['training_module_id' => $other->id, 'title' => 'Other pretest', 'purpose' => 'pretest', 'passing_score' => 50]);

    $this->actingAs($super)->get(route('platform.modules.edit', $module))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Platform/TrainingModules/Wizard')
            ->has('quizzes', 1)->where('quizzes.0.id', $quiz->id)->where('quizzes.0.purpose', 'pretest'));
});

test('module creation cutoff rejects existing quiz IDs even in a forged request', function () {
    $super = User::factory()->superAdmin()->create();
    $module = TrainingModule::create(['title' => 'Other', 'content' => 'Materi', 'duration_minutes' => 10]);
    $quiz = Quiz::create(['training_module_id' => $module->id, 'title' => 'Pretest', 'purpose' => 'pretest', 'passing_score' => 50]);
    $this->actingAs($super)->postJson(route('platform.modules.store'), [
        'title' => 'New', 'content_html' => '<p>Materi</p>', 'duration_minutes' => 10, 'status' => 'draft',
        'pretest_quiz_id' => $quiz->id, 'posttest_quiz_id' => $quiz->id,
    ])->assertStatus(409);
    $this->assertDatabaseMissing('training_modules', ['title' => 'New']);
});

test('module update validates quiz module and purpose server side', function ($selection) {
    $super = User::factory()->superAdmin()->create();
    $module = TrainingModule::create(['title' => 'Module', 'content' => 'Materi', 'duration_minutes' => 10]);
    $other = TrainingModule::create(['title' => 'Other', 'content' => 'Materi', 'duration_minutes' => 10]);
    $quizModule = $selection === 'other module' ? $other : $module;
    $pre = Quiz::create(['training_module_id' => $quizModule->id, 'title' => 'Pretest', 'purpose' => 'pretest', 'passing_score' => 50]);
    $post = Quiz::create(['training_module_id' => $quizModule->id, 'title' => 'Posttest', 'purpose' => 'posttest', 'passing_score' => 50]);
    $response = $this->actingAs($super)->patchJson(route('platform.modules.update', $module), [
        'title' => 'Module', 'content_html' => '<p>Materi</p>', 'duration_minutes' => 10, 'status' => 'draft', 'is_active' => true,
        'pretest_quiz_id' => $selection === 'wrong purpose' ? $post->id : $pre->id,
        'posttest_quiz_id' => $selection === 'wrong purpose' ? $pre->id : $post->id,
    ]);
    if ($selection === 'valid') {
        $response->assertRedirect();
        expect($module->fresh()->pretest_quiz_id)->toBe($pre->id)->and($module->fresh()->posttest_quiz_id)->toBe($post->id);
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors(['pretest_quiz_id', 'posttest_quiz_id']);
        expect($module->fresh()->pretest_quiz_id)->toBeNull()->and($module->fresh()->posttest_quiz_id)->toBeNull();
    }
})->with(['valid', 'other module', 'wrong purpose']);

test('tenant admin cannot use module wizard or change quiz links across tenants', function () {
    $admin = User::factory()->tenantAdmin()->create();
    $module = TrainingModule::create([
        'tenant_id' => Tenant::factory()->create()->id,
        'title' => 'Other tenant', 'content' => 'Materi', 'duration_minutes' => 10,
    ]);
    $this->actingAs($admin)->get(route('platform.modules.create'))->assertForbidden();
    $this->get(route('platform.modules.edit', $module))->assertForbidden();
    $this->postJson(route('platform.modules.store'), [])->assertForbidden();
    $this->patchJson(route('platform.modules.update', $module), [])->assertForbidden();
});

test('module with invalid historical quiz bindings cannot be published', function () {
    $super = User::factory()->superAdmin()->create();
    $module = TrainingModule::create([
        'title' => 'Invalid binding', 'content' => 'Materi', 'duration_minutes' => 10, 'status' => 'draft',
    ]);
    $other = TrainingModule::create(['title' => 'Other', 'content' => 'Materi', 'duration_minutes' => 10]);
    $wrongPretest = Quiz::create([
        'training_module_id' => $other->id, 'title' => 'Wrong pretest',
        'purpose' => 'posttest', 'passing_score' => 50,
    ]);
    $module->update(['pretest_quiz_id' => $wrongPretest->id]);

    $this->actingAs($super)->post(route('platform.modules.publish', $module))
        ->assertSessionHasErrors('pretest_quiz_id');

    expect($module->fresh()->status)->toBe('draft')
        ->and($module->fresh()->pretest_quiz_id)->toBe($wrongPretest->id);
});

test('assigned legacy Module freezes content bindings archive deletion and quiz authoring', function (string $mutation) {
    $super = User::factory()->superAdmin()->create();
    $tenant = Tenant::factory()->create();
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);
    $module = TrainingModule::create([
        'title' => 'Frozen legacy', 'content_html' => '<p>Bukti awal</p>', 'duration_minutes' => 10,
        'status' => 'published', 'is_active' => true,
    ]);
    ModuleAssignment::create([
        'tenant_id' => $tenant->id, 'user_id' => $learner->id,
        'training_module_id' => $module->id, 'status' => 'assigned',
    ]);
    $quiz = Quiz::create([
        'training_module_id' => $module->id, 'title' => 'Quiz frozen',
        'purpose' => 'posttest', 'passing_score' => 70,
    ]);

    $response = match ($mutation) {
        'update' => $this->actingAs($super)->patchJson(route('platform.modules.update', $module), [
            'title' => 'Diubah', 'content_html' => '<p>Diubah</p>', 'duration_minutes' => 20,
            'status' => 'published', 'is_active' => true,
        ]),
        'publish' => $this->actingAs($super)->postJson(route('platform.modules.publish', $module)),
        'archive' => $this->actingAs($super)->postJson(route('platform.modules.archive', $module)),
        'delete' => $this->actingAs($super)->deleteJson(route('platform.modules.destroy', $module)),
        'quiz' => $this->actingAs($super)->postJson(route('platform.quizzes.store'), [
            'training_module_id' => $module->id, 'purpose' => 'practice', 'title' => 'Quiz tambahan', 'passing_score' => 70,
        ]),
        'question' => $this->actingAs($super)->postJson(route('platform.quizzes.questions.store', $quiz), [
            'question' => 'Pertanyaan baru?', 'options' => ['A', 'B'], 'correct_index' => 0,
        ]),
    };

    $response->assertUnprocessable()->assertJsonValidationErrors('legacy_module');
    expect($module->fresh()->title)->toBe('Frozen legacy')
        ->and($module->fresh()->status)->toBe('published')
        ->and(TrainingModule::query()->whereKey($module->id)->exists())->toBeTrue()
        ->and($quiz->questions()->count())->toBe(0);
})->with(['update', 'publish', 'archive', 'delete', 'quiz', 'question']);

test('assigned legacy Module also freezes private media replacement', function () {
    Storage::fake('private');
    $super = User::factory()->superAdmin()->create();
    $tenant = Tenant::factory()->create();
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);
    $module = TrainingModule::create([
        'title' => 'Frozen media', 'content_html' => '<p>Bukti awal</p>', 'duration_minutes' => 10,
        'status' => 'published', 'is_active' => true,
    ]);
    ModuleAssignment::create([
        'tenant_id' => $tenant->id, 'user_id' => $learner->id,
        'training_module_id' => $module->id, 'status' => 'assigned',
    ]);

    $this->actingAs($super)->postJson(route('platform.modules.media.store', $module), [
        'file' => UploadedFile::fake()->create('replacement.png', 1, 'image/png'),
    ])->assertUnprocessable()->assertJsonValidationErrors('legacy_module');

    expect(Storage::disk('private')->allFiles('module-media'))->toBeEmpty();
});

test('assigned legacy Module edit and generic legacy media upload cannot bypass the transition', function () {
    Storage::fake('private');
    $super = User::factory()->superAdmin()->create();
    $tenant = Tenant::factory()->create();
    $learner = User::factory()->create(['tenant_id' => $tenant->id]);
    $module = TrainingModule::create([
        'title' => 'Assigned evidence', 'content_html' => '<p>Bukti</p>', 'duration_minutes' => 10,
        'status' => 'published', 'is_active' => true,
    ]);
    ModuleAssignment::create([
        'tenant_id' => $tenant->id, 'user_id' => $learner->id,
        'training_module_id' => $module->id, 'status' => 'assigned',
    ]);

    $this->actingAs($super)->get(route('platform.modules.edit', $module))
        ->assertRedirect()->assertSessionHasErrors('legacy_module');
    $this->postJson(route('platform.media.store'), [
        'file' => UploadedFile::fake()->create('orphan.png', 1, 'image/png'),
    ])->assertStatus(409);

    expect(Storage::disk('private')->allFiles('module-media'))->toBeEmpty();
});
