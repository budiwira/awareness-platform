# SecurAware Maturity Baseline

## Checkpoint

- Tag: `v1.0-maturity-baseline`
- Product/source baseline commit: `90a5c9560928b7835a83c05cadc1c354cba92639`
- Tag policy: the annotated tag is created after this document is committed, so it points to the documentation-only checkpoint commit that contains the product baseline above.
- Awareness maturity: **CLOSED**
- CTF maturity: **CLOSED**
- Tabletop maturity: **CLOSED**
- Awareness automated real-case: **MENTOR_DEMO_READY**
- CTF automated real-case: **MENTOR_DEMO_READY**
- Tabletop automated real-case: **MENTOR_DEMO_READY**
- Integrated multi-tenant flagship demo: **READY**
- Isolated flagship database: `awareness_flagship_demo`

The checkpoint contains the fail-closed flagship safety gate, deterministic fixtures for three tenants and four learners per tenant, and the supported setup/serve/browser-smoke flow. FLAGSHIP-DEMO-1 introduced no schema migration or dependency change. Existing automated real-case environments remain unchanged.

## Known non-blocking findings

- Some terminology remains mixed Indonesian/English.
- Tabletop debrief/result pages remain long on mobile.
- Facilitator pending-inject visibility remains intentional and currently accepted.
- Manual human validation remains pending.

## Explicitly not now

This checkpoint does not add flagship content, AI, Human Risk Score, or Phishing Simulation expansion. It does not alter product behavior, authorization, tenancy, RLS, migrations, or dependencies.

## Next phase: FLAGSHIP DEMO CONTENT

Locked target:

- 3 tenants and 4 learners per tenant
- Awareness: 5 flagship Courses
- CTF: 10 flagship Labs and 2 Events
- Tabletop: 4 flagship Scenarios
- YouTube: minimum 3 real, embeddable videos from trusted sources
- No AI, Human Risk Score, or Phishing Simulation expansion

## Showcase repository plan

Repository: `securaware-showcase`  
Development branch: `showcase/flagship-demo`

Create an empty GitHub repository, then create a dedicated Git clone from the canonical history. Do not copy the working tree with Windows Explorer. Replace `<GITHUB_OWNER>` before running these commands:

```powershell
gh repo create <GITHUB_OWNER>/securaware-showcase --private --description "SecurAware engineering showcase"
git clone C:\Users\budii\awareness-lab-canonical C:\Users\budii\securaware-showcase
Set-Location C:\Users\budii\securaware-showcase
git remote rename origin canonical
git remote add origin git@github.com:<GITHUB_OWNER>/securaware-showcase.git
git switch -c showcase/flagship-demo v1.0-maturity-baseline
git push origin v1.0-maturity-baseline
git push -u origin showcase/flagship-demo
```

No command above is part of this checkpoint execution; commits, tags, branches, remotes, and repository contents are not pushed by this task.

The showcase retains source, tests, documentation, and useful Git history. It excludes local `.env` files (while retaining `.env.example`), databases and dumps, caches, generated build dependencies, browser authentication/session state, test results, Playwright reports, local screenshots, and protected report artifacts unless a later review explicitly curates them. Existing tracked evidence remains historical canonical content and must be reviewed deliberately before any showcase-specific removal or curation.

## Divergence rule

For a product or security defect discovered in the showcase:

1. Reproduce it against canonical.
2. Fix it in canonical.
3. Run the canonical tests.
4. Merge, cherry-pick, or otherwise sync the validated fix into showcase.

Showcase-only security fixes must not become permanent. Flagship/demo content may remain showcase-specific where appropriate.
