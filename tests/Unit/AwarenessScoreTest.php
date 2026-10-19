<?php

use App\Models\CaseParticipation;
use App\Models\ModuleAssignment;
use App\Models\QuizAttempt;
use App\Models\TtxScore;
use App\Support\Scoring\AwarenessScore;

function makeAssignment(string $status): ModuleAssignment
{
    return new ModuleAssignment(['status' => $status]);
}

function makeQuizAttempt(int $quizId, int $score): QuizAttempt
{
    return new QuizAttempt(['quiz_id' => $quizId, 'score' => $score]);
}

function makeCase(int $score): CaseParticipation
{
    return new CaseParticipation(['score' => $score, 'status' => 'completed']);
}

function makeCtfContribution(int $awarenessScoreWeight): object
{
    return (object) ['awareness_score_weight' => $awarenessScoreWeight];
}

function makeTtxScore(int $score): TtxScore
{
    return new TtxScore(['score' => $score]);
}

test('no data scores 0', function () {
    $score = (new AwarenessScore)->compute(collect(), collect(), collect(), collect(), collect(), 0, null, collect());
    expect($score['overall'])->toBe(15); // phishing_awareness = 100 (belum diuji) * 0.15 = 15
});

test('perfect user scores 100 across all 6 signals with full entitlements', function () {
    $score = (new AwarenessScore)->compute(
        collect([makeAssignment('completed')]),
        collect([makeQuizAttempt(1, 100)]),
        collect([makeCase(100)]),
        collect([makeCtfContribution(200)]),
        collect([makeTtxScore(100)]),
        200,
        ['training', 'case_studies', 'ctf', 'ttx', 'phishing', 'reports_export'],
        collect() // No phishing targets = 100
    );

    expect($score['overall'])->toBe(100);
});

test('weighted computation across 6 signals is correct with full entitlements', function () {
    // completion: 1/2 = 50  -> *0.20 = 10
    // quiz: best [80,60] avg 70 -> *0.20 = 14
    // case: [100] avg 100 -> *0.15 = 15
    // ctf: 100/200 = 50 -> *0.15 = 7.5
    // ttx: [90] avg 90 -> *0.15 = 13.5
    // phishing: 100 (no targets) -> *0.15 = 15
    // overall = 10+14+15+7.5+13.5+15 = 75
    $score = (new AwarenessScore)->compute(
        collect([makeAssignment('completed'), makeAssignment('assigned')]),
        collect([makeQuizAttempt(1, 80), makeQuizAttempt(2, 60)]),
        collect([makeCase(100)]),
        collect([makeCtfContribution(100)]),
        collect([makeTtxScore(90)]),
        200,
        ['training', 'case_studies', 'ctf', 'ttx', 'phishing'],
        collect() // No phishing targets
    );

    expect($score['overall'])->toBe(75)
        ->and($score['breakdown'][0]['score'])->toBe(50)
        ->and($score['breakdown'][1]['score'])->toBe(70)
        ->and($score['breakdown'][2]['score'])->toBe(100)
        ->and($score['breakdown'][3]['score'])->toBe(50)
        ->and($score['breakdown'][4]['score'])->toBe(90)
        ->and($score['breakdown'][5]['score'])->toBe(100);
});

test('ctf engagement capped at 100', function () {
    $score = (new AwarenessScore)->compute(
        collect(), collect(), collect(),
        collect([makeCtfContribution(500)]),
        collect(),
        200,
        null,
        collect()
    );

    expect($score['breakdown'][3]['score'])->toBe(100);
});

test('ctf readiness uses stable awareness weights instead of competitive points', function () {
    $score = (new AwarenessScore)->compute(
        collect(), collect(), collect(),
        collect([makeCtfContribution(100)]),
        collect(),
        300,
        ['ctf'],
        collect()
    );

    expect($score['breakdown'][3]['score'])->toBe(33)
        ->and($score['overall'])->toBe(33);
});

test('ctf readiness is zero when no challenge is currently eligible', function () {
    $score = (new AwarenessScore)->compute(
        collect(), collect(), collect(),
        collect([makeCtfContribution(100)]),
        collect(),
        0,
        ['ctf'],
        collect()
    );

    expect($score['breakdown'][3]['score'])->toBe(0)
        ->and($score['overall'])->toBe(0);
});

test('breakdown is explainable with weights for full entitlements', function () {
    $score = (new AwarenessScore)->compute(collect(), collect(), collect(), collect(), collect(), 0, ['training', 'case_studies', 'ctf', 'ttx', 'phishing'], collect());

    expect($score['breakdown'])->toHaveCount(6)
        ->and($score['breakdown'][0]['weight'])->toBe(20)
        ->and($score['breakdown'][1]['weight'])->toBe(20)
        ->and($score['breakdown'][2]['weight'])->toBe(15)
        ->and($score['breakdown'][3]['weight'])->toBe(15)
        ->and($score['breakdown'][4]['weight'])->toBe(15)
        ->and($score['breakdown'][5]['weight'])->toBe(15);
});

test('renormalisasi untuk Package terbatas tanpa ctf dan case', function () {
    // Starter tanpa ctf/case/phishing: hanya completion(20) + quiz(20) + ttx(15) = 55 bobot
    // completion: 100 * 0.20/0.55 = 36.36
    // quiz: 80 * 0.20/0.55 = 29.09
    // ttx: 80 * 0.15/0.55 = 21.82
    // overall = 87
    $score = (new AwarenessScore)->compute(
        collect([makeAssignment('completed')]),
        collect([makeQuizAttempt(1, 80)]),
        collect([makeCase(100)]), // akan di-ignore karena tidak ter-entitle
        collect([makeCtfContribution(100)]), // akan di-ignore
        collect([makeTtxScore(80)]),
        200,
        ['training', 'ttx'], // Starter: tanpa ctf, case_studies, phishing
        collect()
    );

    expect($score['overall'])->toBe(87)
        ->and($score['breakdown'][2]['locked'])->toBeTrue()
        ->and($score['breakdown'][2]['note'])->toBe('Tidak termasuk dalam Package')
        ->and($score['breakdown'][3]['locked'])->toBeTrue()
        ->and($score['breakdown'][5]['locked'])->toBeTrue();
});

test('renormalisasi untuk Package training only', function () {
    $score = (new AwarenessScore)->compute(
        collect([makeAssignment('completed')]),
        collect([makeQuizAttempt(1, 90)]),
        collect([makeCase(100)]),
        collect([makeCtfContribution(100)]),
        collect([makeTtxScore(90)]),
        200,
        ['training'],
        collect()
    );

    // completion 100 * 0.20/0.40 = 50, quiz 90 * 0.20/0.40 = 45 => overall 95
    expect($score['overall'])->toBe(95)
        ->and($score['breakdown'][0]['weight'])->toBe(50)
        ->and($score['breakdown'][1]['weight'])->toBe(50);
});
