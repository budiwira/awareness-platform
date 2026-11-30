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
    return new QuizAttempt(['quiz_id' => $quizId, 'score' => $score, 'status' => 'submitted']);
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

function makePhishingTarget(string $status, bool $withClickedAt = false): object
{
    return (object) [
        'status' => $status,
        'clicked_at' => $withClickedAt ? now() : null,
    ];
}

test('no evidence is unassessed with numeric zero and no automatic phishing credit', function () {
    $score = (new AwarenessScore)->compute(collect(), collect(), collect(), collect(), collect(), 0, null, collect());
    expect($score['overall'])->toBe(0)
        ->and($score['status'])->toBe('unassessed')
        ->and($score['assessed'])->toBeFalse()
        ->and($score['display'])->toBe('Belum Dinilai')
        ->and($score['breakdown'][5]['score'])->toBe(0)
        ->and($score['breakdown'][5]['evaluated'])->toBeFalse();
});

test('missing phishing evidence contributes no positive readiness credit', function () {
    $score = (new AwarenessScore)->compute(
        collect([makeAssignment('completed')]),
        collect([makeQuizAttempt(1, 100)]),
        collect([makeCase(100)]),
        collect([makeCtfContribution(200)]),
        collect([makeTtxScore(100)]),
        200,
        ['training', 'case_studies', 'ctf', 'ttx', 'phishing', 'reports_export'],
        collect()
    );

    expect($score['overall'])->toBe(85)
        ->and($score['status'])->toBe('assessed')
        ->and($score['breakdown'][5]['evaluated'])->toBeFalse();
});

test('weighted computation across 6 signals is correct with full entitlements', function () {
    // completion: 1/2 = 50  -> *0.20 = 10
    // quiz: best [80,60] avg 70 -> *0.20 = 14
    // case: [100] avg 100 -> *0.15 = 15
    // ctf: 100/200 = 50 -> *0.15 = 7.5
    // ttx: [90] avg 90 -> *0.15 = 13.5
    // phishing: no evidence -> 0
    // overall = 10+14+15+7.5+13.5 = 60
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

    expect($score['overall'])->toBe(60)
        ->and($score['breakdown'][0]['score'])->toBe(50)
        ->and($score['breakdown'][1]['score'])->toBe(70)
        ->and($score['breakdown'][2]['score'])->toBe(100)
        ->and($score['breakdown'][3]['score'])->toBe(50)
        ->and($score['breakdown'][4]['score'])->toBe(90)
        ->and($score['breakdown'][5]['score'])->toBe(0)
        ->and($score['breakdown'][5]['evaluated'])->toBeFalse();
});

test('sent phishing target is not evidence while validated click is assessed negative evidence', function () {
    $sent = (new AwarenessScore)->compute(
        collect(), collect(), collect(), collect(), collect(), 0,
        ['phishing'],
        collect([makePhishingTarget('sent')]),
    );
    $clicked = (new AwarenessScore)->compute(
        collect(), collect(), collect(), collect(), collect(), 0,
        ['phishing'],
        collect([makePhishingTarget('clicked', true)]),
    );

    expect($sent['status'])->toBe('unassessed')
        ->and($sent['overall'])->toBe(0)
        ->and($clicked['status'])->toBe('assessed')
        ->and($clicked['overall'])->toBe(0)
        ->and($clicked['breakdown'][5]['evaluated'])->toBeTrue()
        ->and($clicked['breakdown'][5]['score'])->toBe(0);
});

test('clicked status without clicked timestamp is not evaluative evidence', function () {
    $score = (new AwarenessScore)->compute(
        collect(), collect(), collect(), collect(), collect(), 0,
        ['phishing'],
        collect([makePhishingTarget('clicked')]),
    );

    expect($score['status'])->toBe('unassessed')
        ->and($score['overall'])->toBe(0);
});

test('Course V2 quiz evidence is excluded from legacy Awareness Score', function () {
    $courseAttempt = makeQuizAttempt(1, 100);
    $courseAttempt->course_assignment_id = 42;

    $score = (new AwarenessScore)->compute(
        collect(), collect([$courseAttempt]), collect(), collect(), collect(), 0,
        ['training'],
        collect(),
    );

    expect($score['status'])->toBe('unassessed')
        ->and($score['overall'])->toBe(0)
        ->and($score['breakdown'][1]['evaluated'])->toBeFalse();
});

test('evidence from a non-entitled signal remains locked and cannot assess the learner', function () {
    $score = (new AwarenessScore)->compute(
        collect(), collect(), collect([makeCase(100)]), collect(), collect(), 0,
        ['training'],
        collect(),
    );

    expect($score['status'])->toBe('unassessed')
        ->and($score['overall'])->toBe(0)
        ->and($score['breakdown'][2]['locked'])->toBeTrue()
        ->and($score['breakdown'][2]['evaluated'])->toBeFalse();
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
        ->and($score['overall'])->toBe(0)
        ->and($score['status'])->toBe('unassessed');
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
