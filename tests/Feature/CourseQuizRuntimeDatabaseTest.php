<?php

use Illuminate\Support\Facades\DB;

test('Course Quiz persistence is additive and keeps legacy ownership nullable-compatible', function () {
    $columns = collect(DB::select(<<<'SQL'
        SELECT column_name, is_nullable
        FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'quiz_attempts'
          AND column_name IN ('course_assignment_id', 'learning_item_id', 'attempt_number')
    SQL))->keyBy('column_name');
    $constraints = collect(DB::select("SELECT conname FROM pg_constraint WHERE conrelid = 'quiz_attempts'::regclass"))->pluck('conname');
    $indexes = collect(DB::select("SELECT indexname FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'quiz_attempts'"))->pluck('indexname');

    expect($columns)->toHaveCount(3)
        ->and($columns->pluck('is_nullable')->unique()->all())->toBe(['YES'])
        ->and($constraints)->toContain('quiz_attempts_owner_check', 'quiz_attempts_attempt_number_check', 'quiz_attempts_course_assignment_tenant_fk')
        ->and($indexes)->toContain('quiz_attempts_course_attempt_number_unique', 'quiz_attempts_one_active_course_item');
});

test('Course Quiz grants are append-only and both runtime tables have scoped RLS', function () {
    foreach (['quiz_attempts', 'course_quiz_attempt_grants'] as $table) {
        $relation = DB::selectOne('SELECT relrowsecurity FROM pg_class WHERE oid = ?::regclass', [$table]);
        expect($relation->relrowsecurity)->toBeTrue();
    }

    $grantCommands = collect(DB::select("SELECT cmd FROM pg_policies WHERE schemaname = 'public' AND tablename = 'course_quiz_attempt_grants'"))->pluck('cmd');
    $attemptPolicies = collect(DB::select("SELECT policyname, qual, with_check FROM pg_policies WHERE schemaname = 'public' AND tablename = 'quiz_attempts'"));

    expect($grantCommands)->toContain('SELECT', 'INSERT')
        ->not->toContain('UPDATE', 'DELETE', 'ALL')
        ->and($attemptPolicies->pluck('policyname'))->toContain(
            'quiz_attempts_legacy_runtime',
            'quiz_attempts_course_select',
            'quiz_attempts_course_insert',
            'quiz_attempts_course_update',
        )
        ->and($attemptPolicies->where('policyname', 'quiz_attempts_course_select')->pluck('qual')->implode(' '))->not->toContain('super_admin');
});

test('Course Quiz learner content policies retain an allowlisted assignment predicate', function () {
    foreach (['quiz_placements', 'quizzes', 'quiz_questions'] as $table) {
        $policies = collect(DB::select("SELECT policyname, cmd, qual FROM pg_policies WHERE schemaname = 'public' AND tablename = ?", [$table]));
        $runtimePolicy = $policies->firstWhere('policyname', $table.'_course_learner_select');

        expect($runtimePolicy)->not->toBeNull()
            ->and($runtimePolicy->cmd)->toBe('SELECT')
            ->and($runtimePolicy->qual)->toContain('course_quiz_runtime_allows_item');
    }
});
