# Learning Legacy Retirement Manifest

Status: LEARNING-CANON-E reporting reconciliation. This manifest records retirement dependencies only; it does not authorize deletion.

Canonical learning source: `CourseAssignment` plus `CourseLearningGainProjection`.

Legacy learning source: `ModuleAssignment`, assignment-scoped legacy `QuizAttempt`, and associated TrainingModule media. Legacy evidence must remain labeled `legacy_training` and must never be aggregated into Course Learning Gain.

## KEEP_LONG_TERM_HISTORY

- `module_assignments` terminal rows (`completed`, `cancelled`) and their frozen module identity/evidence.
- Legacy assignment-scoped `quiz_attempts`, result/review evidence, and historical scores. A legacy pretest/posttest pair is not exposed as authoritative Course Learning Gain.
- Authorized private media referenced by retained historical TrainingModule content.
- Tenant learner-detail Legacy Training History and learner Historical Training projections.
- `legacy_history` CSV export through `SecureCsvExporter`, including formula neutralization.
- Existing earned `user_badges`; historical awards must remain explainable after the runtime is retired.
- Audit records related to legacy assignment, quiz, media, report export, and cancellation activity.

Retention condition: preserve according to the product retention policy even after active legacy assignments reach zero. Removal requires an approved archive/export and evidence-access strategy.

## KEEP_UNTIL_ACTIVE_ZERO

- Learner compatibility routes under `/me/training/*` and `/me/quiz/*` that permit a pre-cutover active assignment to finish.
- Tenant cancellation mutation at `PATCH /tenant/assignments/{assignment}` for a pre-cutover active assignment.
- Active-assignment authorization in `GET /platform/media/{filename}`.
- `AssessmentLifecycle`, `LegacyLearningCompatibility`, and assignment/attempt lifecycle guards required by active compatibility.
- `ModuleAssignmentObserver` and legacy module/quiz badge checks while an eligible active assignment can still complete.
- Active compatibility visibility on tenant and learner pages.

Exit condition: verified `active_legacy_assignments = 0`, with no retained in-progress attempt or media authorization depending on an active assignment.

## SAFE_TO_RETIRE_AFTER_EXPORT

- Platform legacy cohort aggregates and the explicitly labeled historical Module + phishing risk indicator.
- Legacy cross-user summary/trend/tier methods in `TenantReportService` that are no longer routed by the canonical Course report page.
- Compatibility-only tenant legacy assignment listing after active-zero and after required history has been exported or moved to the long-term history projection.
- Legacy module/quiz authoring inspection pages after content, media references, and audit evidence have been archived.

Exit condition: authorized export is complete, row counts are reconciled, formula-neutralized CSV is retained where required, and the replacement history surface has been accepted.

## SAFE_TO_RETIRE_NOW

- No route, table, media object, or historical row is approved for immediate deletion in LEARNING-CANON-E.
- Unrouted `TenantReportService::exportCsv()` is superseded by `SecureCsvExporter`; deletion is deferred to a dedicated cleanup change with regression proof.

## Remaining dependency checks

Before any retirement change:

1. Count active legacy assignments and active legacy attempts per tenant under the runtime application identity.
2. Reconcile completed/cancelled assignment counts against tenant detail, learner history, platform legacy cohort, and CSV export.
3. Inventory every `module-media` object referenced by retained content and verify authorized historical reads.
4. Reconcile legacy-earned badges and observer side effects.
5. Preserve tenant isolation, IDOR denial, export authorization, and CSV formula protection.
6. Confirm Course metrics remain sourced only from canonical Course evidence and that `needs_attention` is not counted as completed.
