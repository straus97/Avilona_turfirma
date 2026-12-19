# NOV-PUBLIC-LEGAL-01 S1-B / B1a — Prepared legal registry preflight: closure and evidence record (2026-12-19)

**Documentation only.** This is the detailed canonical evidence record for B1a. Status of every stage, gate and risk stays authoritative in [`roadmap.md`](roadmap.md). At the time this record was prepared, it had not been reviewed, committed or pushed; Git is authoritative for the documentation HEAD, and no documentation commit hash is stated.

Related: [S1-A closure](NOV-PUBLIC-LEGAL-01-s1a-closure-2026-11-25.md) · [prerequisites](NOV-PUBLIC-LEGAL-01-s0-legal-evidence-prerequisites-2026-11-24.md) · [decision register](NOV-PUBLIC-LEGAL-01-s0-decision-register-2026-11-24.md).

Nothing here is a legal opinion. Technical acceptance of B1a is **not** legal approval of any document, date, authority, wording or retention period, and it does not authorize publication.

## 1. Evidence labels

| Label | Meaning |
|---|---|
| `QA_EVIDENCE` | Produced by the Claude Code QA runs (B1a, B1a-QA-01-R1, B1a-QA-02); logs and files retained outside Git. |
| `OWNER_CONSOLE` | Owner-run console results, supplied to the documentation author. Not re-verified by the author. |
| `REVIEWER_REPORTED` | Independent reviewer's result or decision, supplied to the author. Not re-verified. |
| `VERIFIED_IN_REPO` | Read by the author from the local repository while preparing this record. The live remote was not contacted. |

The documentation task ran no test and opened no private directory, environment file, database or VPS.

## 2. Checkpoint and status

| Item | Value |
|---|---|
| Branch | `db-rebuild-stage3` |
| Application checkpoint | **`b27157ac9cf479083aa18ff0545d9e6b6575d264`** — `feat: add prepared legal registry preflight` |
| Direct parent | `b20df9f3687f339db232c17b0206622b91f6e603` |
| Local commit | B1a-COMMIT-01, owner-console guarded, accepted (`REVIEWER_REPORTED`) |
| Push | Owner-console guarded push PASS; local HEAD, remote-tracking ref and live origin equal to the checkpoint (`OWNER_CONSOLE`). Local HEAD and remote-tracking ref also read as equal (`VERIFIED_IN_REPO`) |
| Independent acceptance | B1a-QA-02 accepted **including its documented deviations and limitations** (`REVIEWER_REPORTED`) |

**B1a is CLOSED AND PUSHED. S1 stays OPEN. B1b is the next separate planning/authorization gate. B2-P, B2-A and S2–S9 are not authorized. ORG-RKN-01 stays OPEN. Production NOT DEPLOYED / NO-GO.**

## 3. Accepted scope

A strictly validated **PREPARED** registry state and its offline verification, tested with synthetic data only.

Out of scope and **not implemented**: a real or placeholder application registry, `resources/legal-archive/`, a runtime loader, an activation tool, a publication-day gate, history or ledger tooling, any change to application behavior, routes, views or public PDFs, and removal of the builder's `NOT_ACTIVE` guard.

## 4. Implementation (`VERIFIED_IN_REPO`)

Six modified files, 999 insertions and 34 deletions; no file added.

| File | +/− | SHA-256 (working bytes, LF) | Git blob |
|---|---|---|---|
| `.gitattributes` | 8/0 | `57417504cfa13fc8f9384ce7c66414762e325e9744fb40aea2ecee29c755f847` | `b085602e49d0403268782147b1db452104c793e2` |
| `app/Services/Legal/LegalRegistry.php` | 87/11 | `d15b910931e56d260e15cf7a614ad766caa7eddd83748f93b9bbb86854c27d6b` | `429a362ba13d58056c31431a93fc9f65ff4a5268` |
| `scripts/release/legal-package-check.php` | 89/17 | `fe0507d2184d9192e5051cfd31cde140b5e24016f093b64442e5334860e2b56c` | `82821c7765681edbabbdec84459dfe4da38bf7e5` |
| `tests/Unit/LegalRegistryTest.php` | 314/0 | `d91b0594635e226e026dd41db8e01e6bc5cf273b40c0ba66b729b47aa957102a` | `2ab7c32ed23fe9ee0bd2fe2de1224d3828faac55` |
| `tests/Unit/LegalPackageCheckTest.php` | 346/5 | `e26833fe4a6ff27656a04fb634a5c8f246fa7ce1ba9b6a0d4f64e3488a71ff4f` | `b953f895a4e18362a7443555b64f0240a8c3b043` |
| `tests/Feature/PublicDocumentExposureTest.php` | 155/1 | `ff9d1cf8fbe4e2e23fd57ce4e116106d5ccd8dd9f79d07b19b1565cb5594e4dc` | `c6852d741e16756982b579e2149c55cf6c90208a` |

- `LegalRegistry::parsePrepared()` accepts exactly the six documents with one locked `rev-0001` each and no activation or restriction; there is no current version (`currentVersion()` throws). Active `parse()` behavior is unchanged and rejects prepared input.
- `LegalPackageCheck::checkPreparedTar()` / `verifyPrepared()` are separate entry points; the result states `PREPARED` and `releasable=false`. The active entry points keep their API and result.
- `.gitattributes` adds exact-byte rules for the public PDFs and the future legal archive; the three existing `export-ignore` rules are kept.
- The exposure test replaces a blanket extension pattern with an explicit attribute contract and an effective-attribute check.
- Nothing in the application calls the prepared entry points. The release builder, TAR reader and release manifest are unchanged.

## 5. Review and QA sequence

| Step | Result |
|---|---|
| B1a implementation and pre-commit QA | Candidate 2757 tests / 22013 assertions; PHP 8.4.13 and 8.5.12 full runs PASS; no 8.3.36 runtime available |
| Independent static review | Conditionally accepted, no implementation correction requested; PHP lint 5/5 PASS on 8.4.24 (`REVIEWER_REPORTED`) |
| B1a-QA-01 | **STOP** — the pinned 8.3.36 runtime no longer existed; no test run |
| B1a-QA-01-R1 | 8.3.36 pre-commit run PASS with an owner-restored, hash-verified runtime |
| B1a-COMMIT-01 | Guarded local commit |
| B1a-QA-02 | Post-commit matrix and committed-package verification PASS |
| Guarded push | PASS (`OWNER_CONSOLE`) |

## 6. Test evidence (`QA_EVIDENCE`; PHPUnit 11.5.56)

| Full matrix | PHP 8.3.36 | PHP 8.4.13 | PHP 8.5.12 |
|---|---|---|---|
| Pre-commit | 2757 / 22013 PASS | 2757 / 22013 PASS | 2757 / 22013 PASS |
| Post-commit at `b27157ac` | 2757 / 22013 PASS | 2757 / 22013 PASS | 2757 / 22013 PASS |

Every full run: 0 failures, 0 errors, exit code 0, **1 historical skip** and **1 existing PHPUnit XML-schema deprecation**.

- **Skip:** `Tests\Feature\PublicDocumentExposureTest::test_release_archives_exclude_editable_sources_but_keep_pdfs_and_assets` — «archive listing unavailable (tar/git)».
- **Deprecation:** "Your XML configuration validates against a deprecated schema".
- **Committed-package tests:** all five `PublicReleasePackagingTest` tests passed on all three versions post-commit, including `test_build_is_validated_and_byte_reproducible`. Pre-commit, that test built the then-committed parent, not the candidate.
- **Baseline change:** S1-A 2731 / 21592 → 2757 / 22013 (+26 tests, +421 assertions).
- **Isolation:** SQLite `:memory:`, synthetic `.env.testing`, array cache/session/mail, synchronous queue; the booted configuration was verified before each post-commit run.

## 7. Committed package (`QA_EVIDENCE`, PHP 8.5.12)

Two candidate builds of `b27157ac`:

| Item | Value |
|---|---|
| GZIP bytes (A and B) | 112219455 |
| GZIP SHA-256 (A and B) | `d158ff12faac13d5ba0fb1b16bdfd514ef28cc0bd3a9f0e29f70c1fdb3f9867d` |
| Expanded TAR bytes / SHA-256 | 115793920 / `cba22780d18c3f2251a24a8db6627a581256adf7575ae7784460e2b5a3b43587` |
| Regular files | 796 |
| `legal_archive` | `NOT_ACTIVE` |

The retained archives were read with the reviewed `read-tar.php` and, independently, with Python `tarfile`/`zlib`; both gave identical inventories. 216 packaged files equal their committed blobs and 580 are the CRLF text export produced by `core.autocrlf=true`; no PDF was converted. Manifest rules passed; no editable source, `.env`, vendor, test, script, `public/dist`, `public/plugins` or legal-archive entry is present. The prepared-registry checker is not in the package.

**Payload delta against a new build of the parent:** no file added or removed, 795 unchanged; only `app/Services/Legal/LegalRegistry.php` differs (exported 27514 bytes → 31212 bytes, SHA-256 `29fb944902a1f31c83339e8456ef0a4f49c6df7fcd6f6d2637e311f99d6f8f3e`).

The five historical public PDFs are byte-identical to the pins of [prerequisites §8.3](NOV-PUBLIC-LEGAL-01-s0-legal-evidence-prerequisites-2026-11-24.md) (920852 bytes total).

## 8. Retained evidence and what was verified by whom

- QA-02 evidence folder (outside Git): `C:\Tools\Avilona-QA\evidence\B1a-QA-02-20261219-225330\`.
- **REVIEW ZIP SHA-256:** `5048396EDD9D3A12241886E1E2378AE8D82BE75F9F322A363FFBE480B9A3DDAF`.
- `REVIEWER_REPORTED`: the independent reviewer verified the 53 internal evidence files against the manifest, all three JUnit reports, the TAR inventory reports and the payload comparisons.
- The large `.tar.gz` archives were **not** uploaded to the independent reviewer. Their local hashes, listings and sidecars were re-verified by the owner immediately before the guarded push (`OWNER_CONSOLE`).

## 9. Accepted deviations and limitations

The independent reviewer accepts the following (`REVIEWER_REPORTED`). QA is not rerun.

**Post-commit QA**

- PHP 8.4.13 and 8.5.12 ran with **process-local derived `php.ini` files**: the installed WAMP ini loads Xdebug and the task required it not loaded. Two lines differ (Xdebug loader disabled; `memory_limit` 128M → 3G). Excluding Xdebug, extensions and ini directives matched the installed file run with `-d memory_limit=3G`. Installed files were not modified; the derived copies were removed after QA, with hashes and changed lines retained.
- Consequently the pre-commit runs on those two versions had Xdebug loaded, mode off.
- **No historical executable pins** exist for PHP 8.4.13 and 8.5.12.
- `--log-junit` was added; package builds and inspections ran in parallel, PHPUnit runs did not.
- The parent reference was a new build.

**Pre-commit**

- The top level of the private evidence directory was listed once while looking for test harnesses, although the task forbade enumerating it; no file content was read.
- A full run on the vulnerable PHP 8.3.32 was made when 8.3.36 was missing. It is **not accepted** evidence.

**Limitations**

- Reproducibility is for the same environment and Git configuration only.
- The archive-listing PHPUnit test still skips; the TAR inspection covered the packaged files it would check.
- Isolation is application-level, **not** OS-level; there was no network monitoring.
- One registry is validated at a time: append-only history across revisions is not checked. The S1-A limitations of [S1-A closure §4.8](NOV-PUBLIC-LEGAL-01-s1a-closure-2026-11-25.md) remain, except that exact-byte attribute rules now exist.

## 10. Open after B1a

S1 **OPEN**; B1b needs its own planning and authorization; B2-P, B2-A and S2–S9 **not authorized**. No legal archive, registry, approved legal text, runtime rendering or consent receipt exists. DR-08, R-LG2, R-L1/N-4, the G7 legal part and the other R-LG risks stay **OPEN**; R-T1 stays tracked. ORG-RKN-01 stays **OPEN** ([progress 2026-12-20](ORG-RKN-01-progress-checkpoint-2026-12-20.md)). Project Sources were not refreshed by this task. Production **NOT DEPLOYED / NO-GO**.
