# SECURAWARE PRODUCT BASELINE

Version: 0.1

Status: DRAFT — Product Rebaseline

Product: SecurAware

## Purpose

This document defines the current product direction for SecurAware while preserving validated architecture and security foundations from the existing application.

It does not authorize a rewrite of the existing product.

This baseline reconciles approved product decisions with the official SecurAware direction and the application's existing foundations. Where prior documentation or implementation uses different terminology or positioning, this document records the difference instead of silently treating it as resolved.

## 1. Product Identity

**Product Name:** SecurAware

**Full Meaning:** Security Understanding, Response & Evaluation for Adaptive Workforce Assessment & Risk Exercise

**Tagline:** “Transforming Human Awareness into Incident-Ready Defense.”

**Product Category:** Security Awareness & Incident Readiness Platform

### Product intent

SecurAware moves cybersecurity awareness beyond passive or compliance-oriented training toward measurable learning, interactive simulation, incident readiness, and actionable improvement.

SecurAware is an evolution of the existing Cybersecurity Awareness & Readiness Platform. It is not a greenfield rebuild.

**Status: LOCKED**

## 2. Product Values

### Adaptive Learning

Learning experiences SHOULD increasingly adapt to learner understanding, context, and relevant role. Adaptation must remain explainable, authorized, privacy-aware, and grounded in reliable product data.

### Immersive Simulation

Security readiness SHOULD include realistic scenarios and decision-making, not only passive learning material. Simulation depth must not compromise authorization, lifecycle integrity, or participant safety.

### Actionable Resilience

Training and simulation outcomes SHOULD produce measurable findings, recommendations, remediation, or improvement opportunities. Outcomes should help people and organizations decide what to improve next.

### Engineering principles

- Security > visual complexity
- Correctness > feature count
- Maintainability > unnecessary complexity

**Status: LOCKED**

## 3. Product Experience Model

```text
LEARN
  ↓
SIMULATE
  ↓
EVALUATE
  ↓
IMPROVE
  ↓
REPEAT
```

### LEARN

Security awareness learning and assessment. Learners build understanding through assigned modules, learning content, and controlled assessments.

### SIMULATE

Practical exposure to risky situations, attacks, or incident decisions. Simulations can include safe phishing experiences, tabletop exercises, and other approved readiness exercises.

### EVALUATE

Measure understanding, behavior, decisions, and readiness evidence. Evaluation must use defined semantics and must not imply a metric that has not been approved.

### IMPROVE

Translate outcomes into recommendations, action items, remediation, or targeted learning. Improvement should be traceable to evidence and understandable to the relevant audience.

**Important:** This is a product experience model. It does **not** define database architecture, service boundaries, table structure, or a mandatory one-to-one mapping between stages and features.

**Status: PROVISIONAL PRODUCT MODEL**

## 4. Users and Global Roles

SecurAware preserves exactly three global application roles for the current product version.

| Global role | Product responsibility |
| --- | --- |
| Platform Admin | Platform administration and global content management where explicitly authorized. |
| Tenant Admin | Organization administration within the administrator's authorized tenant scope. |
| Learner | End user performing learning and assigned simulations. |

Tabletop **Facilitator** and **Participant** are contextual capabilities within an authorized exercise or session. They are not additional global roles.

Audience categories such as employees, finance, HR, IT, SOC, management, and executives describe organizational context. They do not automatically become RBAC roles. A future need for executive-specific authorization must be approved before it changes the global role model.

Some existing documentation or implementation may use the terms **Super Admin** and **User**. Product-facing terminology is now **Platform Admin** and **Learner**. This nomenclature difference requires controlled reconciliation and does not authorize an implicit role migration, permission expansion, or authorization rewrite.

**Status: LOCKED FOR CURRENT PRODUCT VERSION**

## 5. Multi-Tenancy

SecurAware preserves the existing single-database, multi-tenant architecture. Tenant isolation is a security boundary, not a presentation preference.

Tenant-owned data may include:

- users;
- assignments;
- training progress;
- assessment results;
- simulation results;
- reports;
- tabletop sessions;
- CTF participation; and
- phishing activity.

### Access rules

- A **Platform Admin** MAY access platform or cross-tenant capabilities only where explicitly authorized.
- A **Tenant Admin** MUST operate within the administrator's own authorized tenant scope.
- A **Learner** MUST access only resources assigned or otherwise authorized to that learner.
- Contextual capabilities MUST NOT bypass global role, tenant, session, or resource authorization.
- Frontend hiding is never sufficient authorization.

The existing defense-in-depth approach—including tenant context, application authorization, query scoping where applicable, and database Row-Level Security—SHOULD be preserved. Product rebaseline does not weaken these controls.

**Status: LOCKED**

## 6. Awareness / Learning Domain

### Concepts to preserve

- Module Assignment
- Pretest baseline
- Learning Content
- Posttest
- Best Posttest Score
- Learning Gain
- Completion
- Deadline
- Tenant reporting

### Current lifecycle

```text
Assigned Module
      ↓
   Pretest
      ↓
   Learning
      ↓
  Posttest
      ↓
    Result
      ↓
Learning Gain
```

The following validated semantic rules remain in force unless an approved requirement explicitly changes them:

- Pretest establishes the baseline.
- Learning content MAY be gated by server-authoritative prerequisites.
- Posttest attempts are controlled.
- The best valid Posttest score is retained according to the approved assessment contract.
- Learning Gain compares the best valid Posttest result against the baseline.
- Reporting MUST preserve the meaning of assignment state, attempt state, completion, and valid score data.

### Product direction under evaluation

```text
Module
├── Pretest
├── Lesson 1
├── Lesson 2
├── ...
├── Posttest
└── Result
```

Module remains the primary assignment and assessment boundary. Lessons are candidate structured learning units within that boundary. This baseline does not define a `ModuleLesson` table, migration, schema, relationship cardinality, storage strategy, or exact backend implementation.

The existing Module Pre/Post capability is technically hardened. That assessment does not make its current product flow fully mature: terminology, navigation, prerequisite communication, state transitions, and end-to-end usability still require product and UX reconciliation.

**CORE ASSESSMENT LIFECYCLE: LOCKED**

**MODULE → LESSON MODEL: PROVISIONAL**

**CURRENT UX: REQUIRES RECONCILIATION**

### Course-native Case Study decision

The canonical Case Study model is:

```text
Course
  -> CourseVersion
     -> CourseModule
        -> LearningItem(type=case_study)
```

Platform authoring and new learner activity MUST use this Course-native model. Published
Course versions and submitted learner decisions are immutable. Scoring is derived by the
server, answer metadata remains hidden before submission, and tenant/user ancestry is
enforced by application authorization and PostgreSQL RLS.

The standalone `CaseStudy` domain is retained only for compatibility and history. New
standalone authoring, definition mutation, and learner starts are retired. Existing
in-progress participation may finish through its established path while access remains
active, and completed history remains readable by its learner owner. Legacy content may be
copied manually into a Course Draft, but participation, decisions, scores, completion, and certificate history are never
migrated or fabricated.

Legacy standalone scores retain their existing Awareness Score contribution. Course-native
Case Study scores are informational and do not enter that legacy signal, preventing double
counting.

**COURSE-NATIVE CASE STUDY: LOCKED CANONICAL MODEL**

**STANDALONE CASE STUDY: LEGACY COMPATIBILITY / HISTORY ONLY**

## 7. Tabletop Exercise

### Deterministic foundation

```text
Scenario
   ↓
Exercise
   ↓
Session
   ↓
Preparation
   ↓
Teams / Participants
   ↓
Injects
   ↓
Team Decisions / Responses
   ↓
Debrief
   ↓
AAR
   ↓
Result
```

The deterministic lifecycle remains valuable and SHOULD be preserved. It provides an auditable foundation for state transitions, team participation, responses, debrief, findings, action items, and results.

Manual product testing has shown that some flows remain unclear and some UX transitions need reconciliation. Technical test success alone does not prove product maturity.

### Future SecurAware direction

Future capabilities MAY include:

- AI-assisted scenario creation;
- dynamic or branching injects;
- an AI Scenario Game Master;
- multi-role collaboration;
- automated AAR assistance; and
- readiness or posture evaluation.

AI MUST extend the deterministic lifecycle. It MUST NOT replace security, authorization, tenant isolation, authoritative lifecycle state, or result integrity. Generative output must remain reviewable and constrained by validated domain state.

**DETERMINISTIC FOUNDATION: KEEP**

**CURRENT USER FLOW: REQUIRES PRODUCT/UX RECONCILIATION**

**GENERATIVE TTX: FUTURE PRODUCT DIRECTION**

## 8. Phishing

SecurAware preserves the current safe foundation: **In-App Phishing Simulation**. The experience should teach recognition and response without relying on credential capture or unsafe behavior.

Future product direction MAY include:

- contextual phishing;
- role-aware scenarios;
- adaptive simulation; and
- deepfake or social-engineering scenarios designed within approved safety boundaries.

This baseline does **not** declare real phishing email delivery, deepfake generation infrastructure, or external campaign infrastructure as current requirements. Older architecture or security material that describes campaign/email mechanisms represents an implementation or historical direction that must be reconciled with the final Phishing MVP scope before expansion.

**IN-APP FOUNDATION: KEEP**

**ADVANCED ADAPTIVE PHISHING: FUTURE**

## 9. CTF / Security Lab

There is an explicit product-positioning contradiction:

- **Previous direction:** CTF was positioned as a flagship product pillar and participates in existing architecture, entitlement, and scoring concepts.
- **New SecurAware guideline:** CTF is not listed among the three main product capabilities.

Until a product decision resolves the contradiction, SecurAware MUST:

- preserve the existing CTF foundation;
- not delete or degrade it;
- not significantly expand it;
- not call it a flagship capability; and
- avoid making broader product hierarchy dependent on an unapproved position.

Possible future positioning includes a supporting Security Lab, a technical readiness exercise, an advanced learner capability, or an optional SecurAware pillar. These are options, not decisions.

**Status: OPEN PRODUCT DECISION**

## 10. Evaluation & Human Risk

Existing application metrics and concepts may include:

- Pretest baseline;
- Best Posttest;
- Learning Gain;
- Completion;
- pass/fail;
- attempts; and
- AwarenessScore.

The new SecurAware guideline introduces **Human Risk Score (HRS)** as a future product capability.

| Concept | Current meaning |
| --- | --- |
| AwarenessScore | Existing application metric with its own current scoring foundation. |
| Human Risk Score | Future product capability requiring an approved semantic, evidence, weighting, governance, and calculation contract. |

This baseline does not define an HRS formula. It does not rename AwarenessScore and does not claim that AwarenessScore equals Human Risk Score. Existing AwarenessScore inputs—including any CTF or other capability signal—must not be silently reinterpreted as human-risk semantics.

**Status: OPEN PRODUCT DECISION**

## 11. AI / LLM Strategy

AI/LLM is a strategic SecurAware capability.

### Potential applications

- Adaptive Awareness Tutor
- contextual learning recommendations
- role-aware learning scenarios
- scenario generation assistance
- Tabletop inject assistance
- AAR drafting
- finding recommendations
- remediation recommendations

### Trust boundaries

AI MUST NOT become:

- an authorization authority;
- a tenant isolation authority;
- a security-policy authority; or
- a source of truth for lifecycle state.

AI-generated content must remain subordinate to:

- server-side authorization;
- tenant isolation;
- validated domain state;
- validation and sanitization;
- auditability; and
- human approval where appropriate.

Privacy boundaries, provider behavior, retention, model selection, prompt/input controls, output validation, and incident handling require explicit approval before production use. Generated recommendations MUST be distinguishable from authoritative product state.

### Recommended implementation sequence

```text
Deterministic workflow
        ↓
     Stable UX
        ↓
Reliable domain data
        ↓
 AI-assisted feature
        ↓
Adaptive/generative feature
```

**AI PRODUCT DIRECTION: LOCKED**

**EXACT IMPLEMENTATION: OPEN**

## 12. Existing Foundations to Preserve

The following existing foundations MUST be preserved unless an approved requirement or concrete defect justifies a controlled change:

- Authentication
- RBAC
- Tenant isolation
- Tenant context
- Entitlements
- Quiz engine
- Quiz shuffling
- Existing scoring foundations
- Review mapping
- Audit logs
- Security headers
- Private media
- Authorized media serving
- Rich-content sanitization
- Security and invariant tests
- CI/CD
- Pest
- Pint
- PHPStan/Larastan
- Vite
- GitHub Actions

Preservation means retaining validated behavior and security properties, not freezing all implementation forever. Any change must be scoped, reviewed, tested, and compatible with the relevant product and security contracts.

**Product rebaseline is NOT authorization to rewrite stable systems.**

**Status: LOCKED**

## 13. UI / UX Principles

Every primary user flow should answer:

1. Where am I?
2. What should I do next?
3. What happens after this action?

### UX priorities

- clear information hierarchy;
- clear next action;
- lifecycle and state visibility;
- progress visibility;
- prerequisite explanation;
- understandable and consistent terminology;
- intentional empty states;
- clear loading states;
- actionable error states;
- responsive layouts; and
- accessibility.

Interfaces SHOULD expose the minimum lifecycle terminology needed for a user to make a correct decision. Internal technical states should not be surfaced where they add confusion without user value.

Frontend restrictions, hidden controls, disabled buttons, and navigation filtering MUST NOT replace server-side authorization.

**Status: LOCKED DESIGN PRINCIPLE**

## 14. Product Maturity Standard

A feature is **not** considered mature only because automated tests pass.

Product maturity requires:

1. Functional correctness
2. Authorization correctness
3. Tenant isolation
4. Validation
5. Error handling
6. Clear end-to-end user flow
7. Understandable lifecycle
8. Edge-case handling
9. Responsive UX
10. Accessibility
11. Regression protection
12. Manual usability verification
13. Audit and security review where applicable

### Current assessment

| Capability | Technical assessment | Product assessment |
| --- | --- | --- |
| Module Pre/Post | Technically hardened | Product/UX reconciliation required |
| Tabletop | Technically hardened | Product/UX reconciliation required |

“Technically hardened” means meaningful correctness and security controls exist. It is not a claim that every risk is eliminated, every workflow is intuitive, or the capability is ready for release without further verification.

**Status: LOCKED QUALITY STANDARD**

## 15. Current Delivery Priority

1. Product Rebaseline
2. UI/UX reconciliation with senior designer
3. Information Architecture
4. Awareness Module/Lesson product decision
5. Tabletop user-flow reconciliation
6. Existing bug remediation
7. Reporting/readiness reconciliation
8. Remaining capability development
9. AI-assisted capabilities
10. Product-wide QA / UAT readiness

Delivery MUST NOT prioritize feature count over product coherence. Security defects and material authorization or tenant-isolation risks remain urgent regardless of this product sequence.

**Status: CURRENT WORKING PLAN**

## 16. Open Product Decisions

The following decisions remain open:

1. CTF positioning
2. Exact Module → Lesson domain model
3. Required versus optional lessons
4. Human Risk Score definition
5. Relationship between AwarenessScore and HRS
6. Adaptive Learning input signals
7. Adaptive Learning output behavior
8. LLM provider and model
9. AI privacy and data boundaries
10. AI scenario branching contract
11. Whether executives require new RBAC capability
12. Final Phishing MVP scope
13. Final reporting hierarchy
14. Final navigation and information architecture
15. Approved square logo and favicon

These decisions must not be made independently by implementation agents. Prototypes or technical investigations MAY inform a decision only when clearly labeled non-authoritative and performed within an approved scope.

**Status: OPEN**

## 17. Not Now

The following are explicitly **NOT NOW**:

- full autonomous AI decision-making;
- uncontrolled generative scoring;
- complex nested course hierarchy;
- unnecessary real-time infrastructure;
- unnecessary microservices;
- unnecessary Kubernetes;
- excessive enterprise billing;
- deepfake-generation infrastructure;
- large CTF infrastructure expansion; and
- new global roles without approved requirements.

The governing principle is:

> simple + secure + coherent + testable + maintainable

“Not now” is a sequencing decision, not an authorization to implement later without review.

## 18. Source of Truth

When product, architecture, documentation, and implementation sources differ, use this priority order:

1. Explicit approved mentor/product decisions
2. Official SecurAware Product Guideline
3. `SECURAWARE_PRODUCT_BASELINE.md`
4. `PROJECT_MASTER_PACK.md`
5. `PRD.md`
6. `SECURITY.md` / `THREAT-MODEL.md` / `RULES.md`
7. `ARCHITECTURE.md` / `SCHEMA.md` / `DESIGN.md`
8. Existing repository implementation
9. AI assumptions

An approved product decision MUST NOT be silently overridden. Lower-priority sources remain valuable evidence, especially for validated security and architecture foundations, but do not supersede approved product direction.

When a contradiction is found:

1. Identify it.
2. Explain its impact.
3. Propose the smallest safe resolution.
4. Obtain approval if product or architecture behavior changes.

Existing secure implementation SHOULD be preserved unless an approved requirement or concrete defect requires modification.

### Reconciliation record for v0.1

| Topic | Contradiction or gap | Baseline treatment |
| --- | --- | --- |
| Product identity | Prior direction used the generic “Cybersecurity Awareness & Readiness Platform.” | Adopt SecurAware identity; preserve the existing product and avoid a rebuild. |
| Global role terminology | Existing documents may use Super Admin, Tenant Admin, and User; approved product terminology is Platform Admin, Tenant Admin, and Learner. | Lock the three-role product model; treat technical renaming or permission changes as separate controlled work. |
| Module structure | Module is established, while Module → Lessons is not finalized. | Preserve Module as assignment/assessment boundary; keep lesson structure provisional and implementation-neutral. |
| CTF positioning | Previous direction treated CTF as flagship; the new guideline omits it from the three main capabilities. | Preserve without major expansion; positioning remains open. |
| Human-risk evaluation | Existing AwarenessScore has defined application semantics; HRS is newly proposed. | Keep the concepts separate; HRS formula and relationship remain open. |
| Phishing scope | Existing material describes broader campaign/email concepts; the approved safe product foundation is in-app simulation. | Preserve the safe in-app foundation; final external/campaign scope remains an open MVP decision. |
| Technical maturity | Automated and security tests support hardened foundations, but manual product flows expose UX gaps. | Record Module Pre/Post and Tabletop as technically hardened with product/UX reconciliation required. |
| Source availability | `PROJECT_MASTER_PACK.md` and a separate official guideline were not available in the local repository when v0.1 was prepared. | Use the explicit approved decisions supplied for this baseline; re-check unavailable sources when they are provided and record any new contradiction. |

## 19. Change Control

Any change that materially affects the following requires explicit design or product approval before implementation:

- role model;
- tenancy;
- authorization;
- Module assessment semantics;
- Learning Gain;
- Tabletop result semantics;
- Human Risk Score;
- AI trust boundaries; or
- major navigation and product hierarchy.

Approval of product direction does not by itself approve a migration, policy change, route change, data rewrite, or compatibility break. Implementation work must define scope, security impact, migration and rollback considerations where relevant, test coverage, and acceptance evidence.

## Branding Note

The current SecurAware web wordmark asset requires a production-quality transparent and official brand asset improvement. This is a branding/UI defect and does not block the Product Baseline.

Branding assets are outside the scope of this task and are not modified here.
