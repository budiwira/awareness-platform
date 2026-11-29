<?php

namespace App\Support\Scoring;

use Illuminate\Support\Collection;

class AwarenessScore
{
    // Bobot 6 sinyal â€” didokumentasikan agar explainable
    public const WEIGHTS = [
        'completion' => 0.20,
        'quiz' => 0.20,
        'case' => 0.15,
        'ctf' => 0.15,
        'ttx' => 0.15,
        'phishing_awareness' => 0.15,
    ];

    // Pemetaan signal key -> feature key
    public const SIGNAL_FEATURES = [
        'completion' => 'training',
        'quiz' => 'training',
        'case' => 'case_studies',
        'ctf' => 'ctf',
        'ttx' => 'ttx',
        'phishing_awareness' => 'phishing',
    ];

    /**
     * Hitung awareness score yang explainable dari 6 sinyal.
     * $entitledFeatures: array fitur yang aktif untuk tenant (null = full features).
     *
     * @return array{status: string, assessed: bool, overall: int, display: string, breakdown: array<int, array<string, mixed>>}
     */
    public function compute(
        Collection $assignments,
        Collection $quizAttempts,
        Collection $caseParticipations,
        Collection $ctfAwarenessContributions,
        Collection $ttxScores,
        int $totalCtfAwarenessWeight = 0,
        ?array $entitledFeatures = null,
        ?Collection $phishingTargets = null
    ): array {
        $signals = [
            'completion' => $this->completion($assignments),
            'quiz' => $this->quizPerformance($quizAttempts),
            'case' => $this->casePerformance($caseParticipations),
            'ctf' => $this->ctfEngagement($ctfAwarenessContributions, $totalCtfAwarenessWeight),
            'ttx' => $this->ttxPerformance($ttxScores),
            'phishing_awareness' => $this->phishingAwareness($phishingTargets ?? collect()),
        ];

        // Tentukan sinyal yang ter-entitle
        $entitledSignals = $this->getEntitledSignals($entitledFeatures);
        $lockedSignals = array_diff(array_keys(self::WEIGHTS), $entitledSignals);

        // Hitung bobot ternormalisasi untuk sinyal ter-entitle
        $entitledWeightSum = 0;
        foreach ($entitledSignals as $key) {
            $entitledWeightSum += self::WEIGHTS[$key];
        }

        $overall = 0;
        $breakdown = [];
        $assessed = false;

        foreach (self::WEIGHTS as $key => $weight) {
            $isLocked = in_array($key, $lockedSignals, true);
            $evaluated = ! $isLocked && $signals[$key]['evaluated'];

            if ($isLocked) {
                $breakdown[] = [
                    'key' => $key,
                    'label' => $this->labelForKey($key),
                    'score' => 0,
                    'weight' => (int) (self::WEIGHTS[$key] * 100),
                    'locked' => true,
                    'evaluated' => false,
                    'note' => 'Tidak termasuk dalam Package',
                ];
            } else {
                $normalizedWeight = $entitledWeightSum > 0 ? $weight / $entitledWeightSum : 0;
                $overall += $signals[$key]['score'] * $normalizedWeight;
                $assessed = $assessed || $evaluated;

                $breakdown[] = [
                    'key' => $key,
                    'label' => $this->labelForKey($key),
                    'score' => (int) round($signals[$key]['score']),
                    'weight' => (int) round($normalizedWeight * 100),
                    'locked' => false,
                    'evaluated' => $evaluated,
                    ...($evaluated ? [] : ['note' => 'Belum ada bukti evaluatif']),
                ];
            }
        }

        $overall = $assessed ? (int) round($overall) : 0;

        return [
            'status' => $assessed ? 'assessed' : 'unassessed',
            'assessed' => $assessed,
            'overall' => $overall,
            'display' => $assessed ? (string) $overall : 'Belum Dinilai',
            'breakdown' => $breakdown,
        ];
    }

    private function getEntitledSignals(?array $entitledFeatures): array
    {
        if ($entitledFeatures === null) {
            return array_keys(self::WEIGHTS);
        }

        $signals = [];
        foreach (self::SIGNAL_FEATURES as $signal => $feature) {
            if (in_array($feature, $entitledFeatures, true)) {
                $signals[] = $signal;
            }
        }

        return $signals;
    }

    private function labelForKey(string $key): string
    {
        return match ($key) {
            'completion' => 'Training Completion',
            'quiz' => 'Quiz Performance',
            'case' => 'Case Study Performance',
            'ctf' => 'CTF Engagement',
            'ttx' => 'TTX Performance',
            'phishing_awareness' => 'Phishing Awareness',
            default => 'Unknown Signal',
        };
    }

    /** @return array{score: float, evaluated: bool} */
    private function completion(Collection $assignments): array
    {
        $completed = $assignments->where('status', 'completed')->count();
        if ($completed === 0) {
            return $this->signal(0, false);
        }

        return $this->signal(($completed / $assignments->count()) * 100, true);
    }

    /** @return array{score: float, evaluated: bool} */
    private function quizPerformance(Collection $quizAttempts): array
    {
        $submitted = $quizAttempts
            ->whereNull('course_assignment_id')
            ->where('status', 'submitted')
            ->whereNotNull('score');
        $bestPerQuiz = $submitted->groupBy('quiz_id')->map(fn ($g) => $g->max('score'));

        if ($bestPerQuiz->count() === 0) {
            return $this->signal(0, false);
        }

        return $this->signal((float) $bestPerQuiz->avg(), true);
    }

    /** @return array{score: float, evaluated: bool} */
    private function casePerformance(Collection $caseParticipations): array
    {
        $scored = $caseParticipations
            ->where('status', 'completed')
            ->whereNotNull('score');

        if ($scored->count() === 0) {
            return $this->signal(0, false);
        }

        return $this->signal((float) $scored->avg('score'), true);
    }

    /** @return array{score: float, evaluated: bool} */
    private function ctfEngagement(Collection $ctfAwarenessContributions, int $totalCtfAwarenessWeight): array
    {
        if ($totalCtfAwarenessWeight <= 0 || $ctfAwarenessContributions->isEmpty()) {
            return $this->signal(0, false);
        }

        $earned = $ctfAwarenessContributions->sum('awareness_score_weight');

        return $this->signal(min(100, ($earned / $totalCtfAwarenessWeight) * 100), true);
    }

    /** @return array{score: float, evaluated: bool} */
    private function ttxPerformance(Collection $ttxScores): array
    {
        $scored = $ttxScores->whereNotNull('score');
        if ($scored->count() === 0) {
            return $this->signal(0, false);
        }

        return $this->signal((float) $scored->avg('score'), true);
    }

    /** @return array{score: float, evaluated: bool} */
    private function phishingAwareness(Collection $phishingTargets): array
    {
        $clicked = $phishingTargets
            ->where('status', 'clicked')
            ->whereNotNull('clicked_at');

        // V1 only has trustworthy negative evidence. A click must never add
        // readiness credit, while sent/no-interaction rows remain unevaluated.
        return $this->signal(0, $clicked->isNotEmpty());
    }

    /** @return array{score: float, evaluated: bool} */
    private function signal(float $score, bool $evaluated): array
    {
        return ['score' => $score, 'evaluated' => $evaluated];
    }
}
