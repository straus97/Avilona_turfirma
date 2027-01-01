# NOV-PUBLIC-LEGAL-01 S1-B — Remaining scope: consolidated Gate 1–5 design record (2026-12-31)

**Documentation only.** This is the detailed canonical design record for the remaining S1-B scope. Status of every stage, gate and risk stays authoritative in [`roadmap.md`](roadmap.md). An independent review of the first candidate verified its package and required a targeted amendment (`REVIEWER_REPORTED`); this text includes that amendment (FIX-01). **Final independent acceptance of this documentation candidate is pending**, and it is not committed or pushed.

**Design acceptance is not implementation, operational acceptance or execution authorization.** Gates 1–5 are **DESIGN ACCEPTED / OWNER_APPROVED**. They are **not** closed and **not** implemented. Gates 6–10 are open and unauthorized. Nothing here is a legal opinion or legal approval.

Related: [builder composition closure](NOV-PUBLIC-LEGAL-01-s1b-builder-composition-closure-2026-12-30.md) · [S1B-PKG-PREP-01 closure](NOV-PUBLIC-LEGAL-01-s1b-pkg-prep-01-closure-2026-12-29.md) · [S1B-RT-PREP-01 closure](NOV-PUBLIC-LEGAL-01-s1b-rt-prep-01-closure-2026-12-27.md) · [B1b-R closure](NOV-PUBLIC-LEGAL-01-b1br-closure-2026-12-27.md) · [B1b-V closure](NOV-PUBLIC-LEGAL-01-b1bv-closure-2026-12-21.md) · [prerequisites](NOV-PUBLIC-LEGAL-01-s0-legal-evidence-prerequisites-2026-11-24.md) · [decision register](NOV-PUBLIC-LEGAL-01-s0-decision-register-2026-11-24.md).

## 1. Sources and evidence labels

| Label | Meaning |
|---|---|
| `OWNER_APPROVED` | The consolidation of §4–§8, supplied and approved by the owner in task `S1B-REMAINING-SCOPE-DOCS-01` (2026-12-31). It **supersedes conflicting proposals in earlier planning reports** |
| `REVIEWER_REPORTED` | Accepted **design** review of the plans and of the consolidation, as stated to the author. Not re-verified, and **not** final independent acceptance of this documentation candidate |
| `OWNER_CONSOLE` | Earlier owner-reported console results. Accepted historical evidence, not a fresh observation |
| `VERIFIED_IN_REPO` | Checked by the author, read-only, while preparing this record |
| `PROPOSED` | A future file scope, order or mechanism. Not implemented and not authorized |
| `OPEN` | Not decided, not accepted or not established |

| Gate | Source plan (outside Git) | Stated outcome |
|---|---|---|
| 1 | `S1B-LEDGER-PLAN-01` and `FIX-01` | Accepted |
| 2 | `S1B-TIME-PLAN-01` | Accepted with reviewer amendments |
| 3 | `S1B-PREPARED-BASELINE-PLAN-01` | Accepted with amendments |
| 4 | `S1B-RUNTIME-WIRING-PLAN-01` | Accepted with amendments |
| 5 | `S1B-REHEARSAL-MECHANISM-PLAN-01` | Accepted with amendments |

For FIX-01 the Gate 1 contracts of §4 were taken from the `S1B-LEDGER-PLAN-01` and `FIX-01` reports, read from this project's local session records (outside Git; their retention is not guaranteed), with `FIX-01` taking precedence over earlier proposals. The other plan reports were **not** re-read; the consolidation and the FIX-01 task are the authoritative input for Gates 2–5. The Gate 4 `D1–D10` numbering is separate from the B1b-R `D1–D10` and from `DR-01…DR-18`.

## 2. Baseline

| Item | Value |
|---|---|
| Branch | `db-rebuild-stage3` |
| Documentation HEAD at preparation | `fab91758ef682414fc089c5c79abbb0ee9f158c2`, local equal to tracking (`VERIFIED_IN_REPO`). The earlier live remote verification and the owner-confirmed push are accepted historical evidence (`OWNER_CONSOLE`); the live remote was not observed again |
| Application checkpoint | `235e14076b50558d74f5049e2d8eec9331ae131d`, an ancestor of that HEAD (`VERIFIED_IN_REPO`) |
| Accepted application baseline | 2889 tests / 28774 assertions on each of PHP 8.3.36, 8.4.13 and 8.5.12; 0 failures and errors; 2 historical skips; 1 existing XML-schema deprecation |
| Accepted QA | Pre-commit QA, exact-commit QA and committed-package verification independently accepted; payload delta zero (`REVIEWER_REPORTED`; [closure](NOV-PUBLIC-LEGAL-01-s1b-builder-composition-closure-2026-12-30.md) §5–§7) |

No test, build or application run was performed for this record. Completed stages were not reopened or retested.

### 2.1 What exists in code and what is design only (`VERIFIED_IN_REPO`)

| Subject | Existing | Design only |
|---|---|---|
| Publication ledger, time-observation procedure | Nothing | Gates 1 and 2 |
| Candidate verifier `scripts/release/verify-legal-candidate.php` with modes `prepared`, `first-activation`, `update`, `rebuild`; offline, not wired | Yes, including the date inputs of §5 | Unchanged by the design |
| PREPARED baseline producer and its test | Not present | Gate 3 |
| `config/legal.php`, `PersonalDataConsentController`, runtime wiring test | Not present | Gate 4 |
| Loader `LegalCurrentConsent` and response `LegalConsentPageResponse` | Yes, unwired | Gate 4 adds one boundary constant |
| Public route `/personal-data-consent` | Still `Route::view` of `legal.personal-data-consent` | Changes only at real activation |
| `ClearAllCache` command (`cache:clear-all`) calling `config:clear` | Yes | Gate 4 prerequisite to resolve |
| Rehearsal kit | Nothing | Gate 5 |
| Legal archive | Absent; `legal_archive=NOT_ACTIVE` | Real activation |

## 3. Gate structure

| # | Gate | State |
|---|---|---|
| 1 | Registry pin provenance and publication ledger | **DESIGN ACCEPTED / OWNER_APPROVED**; not implemented |
| 2 | Trusted time and publication-day procedure | **DESIGN ACCEPTED / OWNER_APPROVED**; not implemented |
| 3 | PREPARED baseline producer and verifier inputs | **DESIGN ACCEPTED / OWNER_APPROVED**; not implemented |
| 4 | Runtime wiring and trusted inputs | **DESIGN ACCEPTED / OWNER_APPROVED**; not implemented |
| 5 | Rehearsal mechanism preparation and independent acceptance | **DESIGN ACCEPTED / OWNER_APPROVED**; no mechanism exists |
| 6 | Separate rehearsal execution authorization | OPEN, unauthorized |
| 7 | Independent acceptance of rehearsal results | OPEN, unauthorized |
| 8 | Actual legal approval | OPEN, unauthorized |
| 9 | Coordinated real activation and publication | OPEN, unauthorized |
| 10 | Separately authorized deployment | OPEN, unauthorized |

**Gate 7 must never be merged into Gate 6.**

## 4. Gate 1 — publication ledger and registry pin

Source: `S1B-LEDGER-PLAN-01` + `FIX-01`; `OWNER_APPROVED`.

### 4.1 Storage and custody

- Immutable JSON records, one record per file, each with a sequence number and the SHA-256 of the previous record.
- A separate, externally retained head anchor; the head hash is also retained separately.
- Owner-controlled encrypted removable medium, or a separate device that development-environment writes cannot reach.
- Two backups, one of them offline in a separate location.
- Signatures are deferred.
- Separate `REAL` and `SYNTHETIC` chains with no cross-links.
- Records carry roles instead of personal data.
- The owner performs real ledger operations and supplies pins. ChatGPT independently reviews the presented evidence, and the actual bytes when they are available.

### 4.2 Common envelope

One immutable file per record, named `NNNN-<TYPE>.json`, ASCII with LF endings. Every record carries:

| Field | Meaning |
|---|---|
| `record_id` | Approved ledger compatibility constraint, so that the registry can cite it: the `LegalRegistry` reference pattern `~^[A-Za-z0-9](?:[A-Za-z0-9._:/-]{0,126}[A-Za-z0-9])?$~D` (at most 128 characters). No ledger validator is implemented |
| `sequence` | Position in the chain |
| `record_type` | One of the types of §4.3 |
| `domain` | `REAL` or `SYNTHETIC` |
| `previous_record_sha256` | SHA-256 of the previous record file |
| `recorded_date` | Ledger metadata; neither a registry value nor an observation time |
| `recorded_by_role` | Role, not a person |
| `links[]` | Relation and `record_id` |
| `evidence[]` | File name, bytes, SHA-256 |

Identity and provenance are separate blocks. `identity` states what the object is (hashes, sizes, Git IDs); `provenance` states `origin`, `derived_by_role`, `method`, `source`, `compared_with` and `accepted_by_role`.

**Measured identities alone do not establish trust.** A hash computed from a candidate is an observation. It becomes a trusted pin only after the registry content is shown to match records that existed before the candidate. The builder's printed registry hash is never copied back as the pin.

### 4.3 Record types: essential identity and links

| Type | Essential identity and content | Required links or prerequisite |
|---|---|---|
| `ARTIFACT_APPROVAL` | Document key, version ID, links to target versions. Required `public_artifact` block: content type, byte size and SHA-256 of the exact public PDF or HTML fragment. Optional `source_master` block: private master reference and an optional separate hash. `source_master` is never used for public artifact identity verification; verification uses the required `public_artifact` identity | Owner approval of the exact public bytes; the registry `approval_reference` cites this record. Approval of a master does not approve an export; any change of public bytes requires a new identity and approval |
| `ACTIVATION_DECISION` | `version_id`, `reference`, `effective_from`, for one document key | Owner decision; cited by the registry `reference` |
| `RESTRICTION_DECISION` | `version_id`, `reference`, for one document key; no `effective_from` and no intended date | Owner decision; cited by the registry `reference` |
| `REGISTRY_PIN` | State (`PREPARED` or `ACTIVE`), registry SHA-256 and bytes, commit, review evidence | Every constituent approval and decision record; the registry matches each of them |
| `PREPARED_BASELINE` | Commit, tree, TAR SHA-256 and bytes, prefix, producer identity, verifier `prepared` report | The `PREPARED` pin. Implies no `ACTIVE` publication |
| `CANDIDATE` | Kind (`FIRST_ACTIVATION`, `UPDATE`, `REBUILD`), commit, tree; publication date (Europe/Moscow) except for `REBUILD` | Pin and baseline record: the PREPARED baseline for first activation, otherwise the last accepted publication |
| `PACKAGE_VERIFICATION` | TAR and GZIP SHA-256 and bytes, prefix, listing and checksum hashes, build output, verifier report, tool blob IDs and file hashes, PHP and Git versions | The candidate; build and matching verifier command both succeeded |
| `EVIDENCE_ACCEPTANCE` | Review result and limitations | The package record; independent review |
| `PUBLICATION_AUTHORIZATION` | Registry SHA-256, GZIP SHA-256, date | Explicit link to the independent `EVIDENCE_ACCEPTANCE` record, binding the identity of the package that record accepted; owner decision |
| `PUBLICATION_ATTEMPT` | Written **before** any publication action | **Both** the publication authorization and the separate deployment authorization reference (same GZIP SHA-256 and a target label) |
| `PUBLICATION` | Published package and registry hashes, observed live evidence | The attempt; observed and independently accepted |
| `OUTCOME_UNCERTAIN` | What is known and unknown, evidence | The attempt |
| `NOT_PUBLISHED` | Positive evidence covering the **entire relevant exposure interval** | The attempt |
| `ABANDONMENT` | Reason | A candidate that was never attempted, or is confirmed `NOT_PUBLISHED` |
| `CORRECTION` | Corrected record, field, old and new values, reason, evidence | Recorded by the owner; the original record stays |

The ledger only cites the deployment authorization; its form and workflow are not designed here.

### 4.4 Lifecycle rules

State is derived from linked records and never edited: `CANDIDATE → VERIFIED → ACCEPTED → AUTHORIZED → ATTEMPTED → PUBLISHED | NOT_PUBLISHED | UNCERTAIN`.

- An accepted PREPARED baseline authorizes no release.
- Only an independently accepted **actual** `PUBLICATION` moves the published baseline.
- Updates and rebuilds use the last actually accepted publication, including accepted rebuild publications.
- For `UPDATE` and `REBUILD`, the baseline TAR is derived from the retained GZIP of the last independently accepted actual publication. A baseline is never rebuilt and assumed equivalent.
- A publication authorization identifies the accepted package, the registry SHA-256 and the GZIP SHA-256.
- A separate deployment authorization identifies the same GZIP SHA-256 and a target label.
- A `PUBLICATION_ATTEMPT` requires both references before any action.
- `AUTHORIZED` means publication-authorized only.
- A changed commit, package or pin means a new candidate and invalidates both authorizations.
- An attempt without an established outcome is `UNCERTAIN`; it blocks all new candidates until new records resolve it.
- `NOT_PUBLISHED` requires positive evidence covering the entire relevant exposure interval.
- `ABANDONMENT` applies only to a never-attempted candidate or one confirmed `NOT_PUBLISHED`.
- No automatic retry, no silent fallback and no publication inferred from a build, verification, commit or push.

### 4.5 Corrections, custody checks and retention

- A material `CORRECTION` suspends all **direct and indirect** dependents. Restoration requires newly accepted verification evidence, and new authorizations where the authorized identity or scope changed. If the actual artifact, registry or package is wrong, a new candidate is needed.
- A historical `PUBLICATION` record remains immutable. A correction touching the accepted publication makes the baseline **disputed**: new candidates are blocked, and there is no fallback to an earlier publication.
- After **each appended record**, verify the ledger chain against the separately held head and restore-read a backup.
- Retain the publication baseline GZIP, the approved public bytes, the registry and the dependency records. **No expiry period has been approved.**

### 4.6 Consumer-input traceability

| Ledger value | Builder | Verifier | Runtime loader |
|---|---|---|---|
| Registry SHA-256 | `--legal-registry-sha256` | `--*-registry-sha256` | `$registrySha256Pin` |
| Full commit ID | `--rev` (pass the full ID) | `--*-commit` | none |
| TAR SHA-256 | none | `--*-tar-sha256` | none |
| Prefix | derives `avilona-public-<first 12>/` | `--*-prefix` | none |
| TAR location (not identity) | removed after build | `--*-tar` | none |
| GZIP SHA-256 and bytes | checksum file and success line | none | none |
| Publication date | none | `--publication-date` (first activation, update) | none |
| Current instant | system clock | system clock | `$now` |
| Archive and asset roots (not trust identity) | none | none | `$archiveRoot`, `$assetRoot` |
| Tool identities | none | `tools` in the report | none |
| Tree ID, approvals | none | none | none; approvals appear only as registry references |

**Still open:** T01 and T05 are **operationally open**. Custody, the denial of development writes, backup restoration and the actual ledger procedures still need acceptance.

## 5. Gate 2 — trusted time and publication day

Source: `S1B-TIME-PLAN-01` with reviewer amendments; `OWNER_APPROVED`.

### 5.1 Observation

- Two independent reference devices using different time sources, compared with the relevant host clock.
- Maximum pairwise deviation: **30 seconds**. Moscow midnight guard: **15 minutes**.
- Record UTC, Moscow datetime and date, deviations, uncertainty, observer and evidence hashes.
- Observe before and after critical steps.
- Manual observations are **consistency evidence**, not cryptographic or continuous proof of time.
- No clock is changed to make a check pass.
- Clock uncertainty, a missing source, date expiry or a missed cut-off causes STOP. No automatic retry.

### 5.2 Verifier date contracts

| Mode | Publication-date input |
|---|---|
| `prepared` | None |
| `first-activation`, `update` | Required; Moscow today |
| `rebuild` | None; the registry is byte-identical to the baseline, including the historical `effective_from` |

A restriction-only update still requires a publication date.

### 5.3 Publication day and expiry

- Preparation before publication day may be allowed, but the actual activation commit, push and publication require separately approved planning and authorization.
- The intended publication date is an agreed verifier input **before** verification. It is not the final publication authorization.
- **First activation and update:** build, verification, technical acceptance, publication and deployment authorizations and the actual authorized publication attempt must satisfy the agreed publication-day procedure.
- A date-gated step must neither **start nor finish** within the 15-minute Moscow midnight guard.
- **Before an attempt**, an expired candidate is abandoned.
- **During or after an attempt**, an uncertain outcome is recorded as `OUTCOME_UNCERTAIN` and blocks new candidates.
- An expired candidate is never re-dated or silently retried.
- Publication evidence must establish **same-day exposure**; later independent acceptance of the retained evidence is permitted.
- **REBUILD** has no publication-date input and no date expiry, but future-dated activations remain rejected.
- Time observations are mandatory at the applicable critical checkpoints. `recorded_date` and the observation time remain distinct.
- Initially one full authorized rehearsal; further repetitions only when justified.
- Final operational cut-offs depend on measured durations and on the unresolved deployment duration. The **18:00 Moscow** session-B start cut-off (G5-09) is provisional.

No actual publication timing or deployment feasibility has been established.

**Still open:** the time-observation record procedure is not implemented; server time verification is operationally open.

## 6. Gate 3 — PREPARED baseline producer

Source: `S1B-PREPARED-BASELINE-PLAN-01` with amendments; `OWNER_APPROVED`.

### 6.1 Contract

- A separate, isolated evidence Git repository **without a remote**.
- No change to the production builder and no production PREPARED mode. The existing verifier, checker and builder contracts stay unchanged.
- An exact **13-file** TAR: `registry.json`, six archived `rev-0001` artifacts, five matching public PDFs and the committed `.gitattributes`. Strict full TAR inventory.
- The uncompressed PREPARED TAR is retained evidence, **not** a deployable package.
- The registry is a reviewed input; the producer never generates it.
- `ARTIFACT_APPROVAL` binds the exact public bytes. The pin of the **entire exact approved registry** is established independently.
- Reuse `LegalRegistry` and the existing package validation.
- Preserve exact bytes and Git provenance.
- Distinct `REAL` and `SYNTHETIC` IDs and prefixes.
- Isolate Git configuration, hooks, environment, paths and output creation; prevent overwrite and contamination.
- Independent acceptance of the complete baseline TAR. Reliance only after owner acceptance and a ledger anchor.
- Retain the exact TAR and its provenance; a regenerated archive is not assumed to be the accepted original.

### 6.2 Activation linkage

- For first activation, preserve all six `rev-0001` version records and append exactly one activation per document on the shared valid date, with no initial restrictions.
- After an actual publication, `first-activation` is forbidden.
- The release GZIP is linked to the exact decompressed TAR using the existing GZIP validation and independently measured identities.

### 6.3 Proposed future file scope (`PROPOSED`; no implementation authorized)

| File | Change |
|---|---|
| `scripts/release/produce-legal-baseline.php` | New |
| `tests/Unit/LegalBaselineProducerTest.php` | New |
| `tests/Unit/LegalRegistryTest.php` | One narrowly bounded allowlist amendment |

## 7. Gate 4 — runtime wiring

Source: `S1B-RUNTIME-WIRING-PLAN-01` with amendments; `OWNER_APPROVED`.

### 7.0 Approved decisions

| ID | Decision |
|---|---|
| D1 | Per-release cached configuration provisioning |
| D2 | Fixed archive root |
| D3 | Explicit asset-root semantics; the deployed value is open |
| D4 | One current instant per request |
| D5 | Controller plus a minimal `lastResort()` response boundary |
| D6 | Five-file Stage 4A, route unchanged |
| D7 | Existing framework behavior outside the controller |
| D8 | Deployment prerequisites and consistency controls |
| D9 | Consent submission during a legal-page 503 remains an **unresolved mandatory activation prerequisite** |
| D10 | Independent synthetic test input principle accepted; post-activation test implementation remains open |

The statements below, including the reviewer amendments, are preserved.

### 7.1 Trusted inputs and response

- An independent per-release registry pin supplied through **release-local Laravel cached configuration**. A real pin is never put in the shared `.env`, Git or the request, and is never derived from the loaded archive.
- Fixed archive root: `resource_path('legal-archive')`.
- Explicit trusted asset root: unset means failure; an explicit empty value means root-relative links. The actual deployment value is **open**.
- One current instant is read per request. Reading it does **not** establish trusted time.
- Invokable `PersonalDataConsentController`.
- A minimal additive constant `lastResort()` response boundary; the existing loader and response verification are preserved.
- No runtime PREPARED mode, no dual serving, no fallback.
- Generic 503 and `no-store` within the accepted response boundary; class-only logging. Limitations for bootstrap, middleware and uncatchable fatal errors remain explicit.
- Preparatory wiring leaves the public route unchanged; no premature change of public behaviour.

### 7.2 Proposed Stage 4A file scope (`PROPOSED`; not authorized)

| File | Change |
|---|---|
| `config/legal.php` | New |
| `app/Http/Controllers/Legal/PersonalDataConsentController.php` | New |
| `tests/Feature/LegalConsentRuntimeWiringTest.php` | New |
| `app/Services/Legal/LegalConsentPageResponse.php` | Additive change |
| `tests/Feature/LegalConsentPageResponseTest.php` | Change |

Stage 4A modifies no route, view, loader, manifest or builder. Expected package inventory after it: **802 files / 155 directories**, `NOT_ACTIVE`. This is a **prediction**, not verified evidence.

### 7.3 Real activation (a later, separately authorized change set)

It changes the route, removes the old view, adds the approved artifacts and the `ACTIVE` manifest changes, and removes the `NOT_ACTIVE` builder branch.

### 7.4 Deployment and activation prerequisites

- A stable, local, read-only release archive.
- The web process cannot modify the archive or the trusted configuration.
- Protected cached configuration.
- Resolution of the conflict between cached configuration and `cache:clear-all` ([`ClearAllCache.php`](../app/Console/Commands/ClearAllCache.php)), which invokes `config:clear`.
- Release consistency and prevention of stale workers.
- Independent server-time checks.
- No automatic rollback to an older legal publication.

**Still open, mandatory before activation:** what happens to a consent submission while the legal page returns 503. S3 is **not** authorized by this record and the risk is **not** silently accepted.

**Also open:** the design of post-activation test inputs. Fixtures use independent synthetic data and pins only; no real pins or documents.

## 8. Gate 5 — rehearsal mechanism

Source: `S1B-REHEARSAL-MECHANISM-PLAN-01` with amendments (`G5-01…G5-12`); `OWNER_APPROVED`. **No rehearsal mechanism exists yet. No preparation or test execution is authorized.**

### 8.0 Approved decisions

| ID | Decision |
|---|---|
| G5-01 | Isolated clone and external kit |
| G5-02 | Application-level isolation; a stronger OS boundary when required |
| G5-03 | Tracked public files may be copied, not used as synthetic fixtures |
| G5-04 | Content- and date-independent activation patch |
| G5-05 | Independent synthetic pins; no self-trust |
| G5-06 | Component and patched-throwaway-copy checks during separately authorized mechanism preparation |
| G5-07 | One full rehearsal in two sessions |
| G5-08 | Claude produces; an independent reviewer accepts; the owner holds the anchor, observes time and authorizes |
| G5-09 | Provisional 18:00 Moscow session-B start cut-off, subject to measured feasibility |
| G5-10 | Full first-activation rehearsal plus a REBUILD verifier smoke check; no claim of a separate full rebuild publication rehearsal |
| G5-11 | PHP 8.5.12 rehearsal execution |
| G5-12 | Evidence retention, dependency preservation, identity-checked cleanup after acceptance |

The statements below, including the reviewer amendments, are preserved.

### 8.1 Isolation and binding

- A disposable, remote-less, isolated clone with its own objects. No shared Git object store and no writes to the original repository.
- An external, hash-manifested kit whose steps are invoked separately.
- Application-level isolation; stronger OS isolation if required. OS-level isolation is not claimed without verification.
- Tracked public files may be copied by Git but must **not** be used as synthetic fixtures.
- The exact accepted **future** base commit and tree.
- An independently reviewed, content- and date-independent patch **P**, plus per-run synthetic content **S**.
- Synthetic data, isolated application configuration, SQLite `:memory:`, no real external integrations.
- Existing runtime and vendor identities are reused and verified. No Composer operation.
- The activation patch is bounded to: route switch, old view removal, `ACTIVE` manifest, removal of the `NOT_ACTIVE` builder branch and narrowly necessary test adaptations. Strict validation is preserved.
- The exact patch, base and kit identities are reviewed and bound. Any incompatible change of base or patch invalidates the binding.
- Tests must not establish trust by hashing the artifact under test and copying that value into its expected pin.

### 8.2 Proposed external kit (`PROPOSED`)

`runbook.md`, `binding.json`, `activation.patch`, `prepare-workspace.php`, `make-synthetic-content.php`, `unpack-gzip.php`, `runtime-probe.php`, `guard-snapshot.php`, record templates.

### 8.3 Stages

| Stage | Content |
|---|---|
| A | Accepted design (this record) |
| B | Separately authorized mechanism preparation |
| C | Independent acceptance of the prepared mechanism |
| D | Gate 6: separate execution authorization |
| E | Gate 7: independent acceptance of execution evidence |

Stage B preparation may later test individual components and apply the patch to a throwaway clone using past-dated fixtures, **without** a same-day activation candidate, ledger writes or a `first-activation` execution.

### 8.4 Rehearsal content

- One full rehearsal in two sessions: a date-independent synthetic PREPARED baseline, then a same-day synthetic `first-activation`.
- Covered: ledger custody, independent pins, the candidate commit, mandatory `ACTIVE` package validation, GZIP-to-TAR verification, the pristine verifier, the packaged runtime, both release profiles, the expected fail-closed cases, separate synthetic publication and deployment authorizations, and isolated simulated publication evidence.
- PHP **8.5.12** for rehearsal execution, after independently accepted QA of the prerequisites.
- An additional `rebuild` verifier check is permitted in the future separately authorized plan. Reusing an identical package is a smoke check, not a separate full rebuild publication rehearsal.
- No full update rehearsal is presently required; the residual operational uncertainty is recorded.

### 8.5 Outcomes and retention

- A simulated publication is neither a real publication nor a deployment.
- An uncertain simulated outcome is `OUTCOME_UNCERTAIN` and is never automatically treated as an accepted publication.
- Evidence, dependencies and a STOP workspace are preserved.
- Cleanup is identity-checked, only after independent acceptance and, where required, explicit release of retained artifacts.
- The producer reports completion, **not** an independent PASS.

## 9. Proposed implementation sequence (`PROPOSED`)

1. Gate 1 ledger mechanism, and the independently reviewed Gate 2 time-observation / runbook procedure.
2. Gate 3 PREPARED baseline producer.
3. Gate 4 Stage 4A preparatory runtime wiring.
4. Pin the accepted prerequisite base.
5. Gate 5 mechanism preparation.
6. Independent acceptance of the prepared mechanism.
7. Gate 6 separate authorization and execution.
8. Gate 7 independent evidence acceptance.
9. Gates 8–10 under separate authorization.

Every implementation slice requires an explicit scope, appropriate QA and independent acceptance. Shared QA or documentation may be proposed for efficiency, but it must not merge authorizations or claim individual acceptance without applicable evidence.

**Estimate, not a committed deadline:** 5–7 working days through Gate 7, subject to review availability and the absence of blockers. The actual deployment duration is unknown. No roadmap target date changes.

Legal preparation may proceed separately and in parallel. The owner requires ChatGPT-assisted legal research and drafting, with **actual company approval of the exact documents**. This is neither legal approval nor a legal guarantee, and it closes neither DR-08 / DR-09 nor any organizational obligation.

## 10. Open items

| # | Item | Gate |
|---|---|---|
| 1 | Ledger custody, denied development writes, backup restoration, actual procedures (T01, T05) | 1 |
| 2 | Time-observation record procedure; server time verification | 2 |
| 3 | Deployment duration and final cut-offs (18:00 Moscow provisional) | 2, 10 |
| 4 | Approved registry and artifacts; first real pin | 3, 8 |
| 5 | Deployment value of the asset root | 4 |
| 6 | Consent submission during a legal-page 503 (mandatory activation prerequisite) | 4, 9 |
| 7 | Post-activation test input design | 4 |
| 8 | `cache:clear-all` invokes `config:clear`; protected configuration, read-only archive, stale workers | 4, 10 |
| 9 | Need for stronger OS isolation; residual uncertainty without a full update rehearsal | 5–7 |
| 10 | Legal approval authority, approved texts, references and effective dates | 8 |

## 11. Status preserved

| Item | Status |
|---|---|
| S1 and S1-B | **OPEN** |
| Legal archive | `NOT_ACTIVE` |
| Runtime wiring | **NONE** |
| T01, T05 | Operationally open |
| T10 | Builder validation implemented and synthetically tested, **not** operationally complete |
| Synthetic `ACTIVE` integration tests | Not a rehearsal |
| B1c, B2-P, B2-A, S2–S9 | **NOT AUTHORIZED** |
| DR-08 and unresolved DR-09 requirements | **OPEN** |
| ORG-RKN-01 | **OPEN** |
| R-LG1–R-LG5 | **OPEN** |
| BK-4A | **PAUSED** |
| Production | **NOT DEPLOYED / NO-GO** |

All earlier accepted stages, T01–T13, Evidence C and the builder composition decisions remain accepted. No legal or organizational risk is closed by this record.
