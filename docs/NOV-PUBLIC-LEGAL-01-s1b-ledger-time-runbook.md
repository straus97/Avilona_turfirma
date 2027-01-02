# NOV-PUBLIC-LEGAL-01 S1-B — Publication ledger and trusted time runbook (Gates 1 and 2)

**Status: preparation artifact.** This is not a closure record, not legal approval and not a release authorization. No real ledger exists, no custody location has been selected, no trusted pin has been established and no real time observation has been made under this document. T01 and T05 remain operationally open.

Design source: `NOV-PUBLIC-LEGAL-01-s1b-remaining-scope-design-2026-12-31.md`, sections 4 and 5.

## 1. What the tool does and does not do

`scripts/release/verify-legal-ledger.php` verifies copies. It reads the files named on the command line and prints one JSON report.

It does not create, append, update or overwrite ledger records, anchors, drafts, observation records or evidence. It computes no trusted head and no pin for you and prints no hash. It starts no process, opens no network connection, reads no clock and boots no application. It is not connected to the release builder or to any runtime, and a consistent result authorizes nothing: every report states `"authorizes_release": false`.

Run it from a repository checkout with PHP 8.3 or newer, on **copies** of the inputs that nobody changes during the run.

### 1.1 Commands

```
php scripts/release/verify-legal-ledger.php ledger --domain=<REAL|SYNTHETIC> --chain-dir=<dir> --anchor=<file> --head-sha256=<64 hex> --evidence-dir=<dir>
php scripts/release/verify-legal-ledger.php time --domain=<REAL|SYNTHETIC> --observation=<file> --evidence-dir=<dir>
php scripts/release/verify-legal-ledger.php time-start --domain=<REAL|SYNTHETIC> --observation=<file> --evidence-dir=<dir>
```

- Every option shown is required exactly once. There is no other command or option, no default and no environment or configuration input.
- `time` checks a step's `before` and `after` observations. `time-start` checks a record holding the `before` observation only, before the action is taken.
- `--head-sha256` is the head **you retained separately**. Never copy it from the anchor or from the chain being verified.

| Exit code | `result` | Meaning |
|---|---|---|
| 0 | `consistent` | The supplied inputs agree with each other under the rules below. Nothing more |
| 1 | `inconsistent` | A rule failed. There is no partial result. STOP |
| 2 | `usage_error` | The command line is wrong. Nothing was checked |
| any other, or no report | — | Not consistent. STOP |

A failure report carries a reason code and, where it applies, the record sequence or the observation phase. It carries no paths, record content or argument values. A failed `time` or `time-start`, usage errors included, also carries `required_action`, `stop`, `automatic_retry` and, where the tool cannot tell whether a publication attempt occurred, `if_attempt_occurred` (section 6.5).

### 1.2 Input rules

- Paths are absolute local paths (on Windows with a drive letter). Relative paths, network (UNC) paths, stream wrappers, `.` and `..` segments, device names, alternate data streams, links and junctions are rejected. Mapped network drives are not detected; do not use them.
- `--chain-dir` and `--evidence-dir` are flat directories of regular files. The anchor lies outside both, and neither directory contains the other. Separate paths do not prove separate custody.
- The evidence directory holds **exactly** the files the chain (or observation record) lists: a missing, changed or unlisted file is a failure. Evidence names are unique within the directory, use ASCII letters, digits, `.`, `_`, `-`, are at most 128 characters and are not Windows device names.
- Limits: record 256 KiB, anchor 4 KiB, observation record 64 KiB, evidence file 1 GiB, 4096 evidence files, 9999 records. Evidence whose **content** is read (registry, verifier report, listing, checksum, build output) is at most 1 MiB.
- Capture builder and verifier output byte for byte, as UTF-8 or ASCII. A redirection that re-encodes to UTF-16 makes the evidence fail.

## 2. Canonical JSON

Records, the anchor and observation records are canonical ASCII JSON: pretty-printed with four spaces, LF line endings, exactly one final LF, no BOM, unescaped `/`, members in the order shown, no repeated or additional members. A different spelling of the same data is rejected.

Text values are printable ASCII of 1 to 512 characters without leading or trailing space. Records carry roles, never names or other personal data. Roles: `owner`, `independent-reviewer`, `producer`.

### 2.1 Ledger record

File name `NNNN-<TYPE>.json`, where `NNNN` is the four-digit sequence starting at `0001` with no gaps.

```json
{
    "record_id": "<id>",
    "sequence": 1,
    "record_type": "ARTIFACT_APPROVAL",
    "domain": "REAL",
    "previous_record_sha256": "0000000000000000000000000000000000000000000000000000000000000000",
    "recorded_date": "<YYYY-MM-DD>",
    "recorded_by_role": "owner",
    "links": [],
    "evidence": [
        {
            "file": "<file name>",
            "bytes": 1,
            "sha256": "<sha256 of the file>"
        }
    ],
    "identity": {
        "document_key": "<document key>",
        "version_id": "rev-0001",
        "public_artifact": {
            "content_type": "application/pdf",
            "bytes": 1,
            "sha256": "<sha256 of the public bytes>"
        },
        "links": []
    },
    "provenance": {
        "origin": "<where the object comes from>",
        "derived_by_role": "owner",
        "method": "<how the identity was obtained>",
        "source": "<what it was read from>",
        "compared_with": null,
        "accepted_by_role": "owner"
    }
}
```

- `record_id`: at most 128 characters of `A-Z a-z 0-9 . _ : / -`, starting and ending with a letter or digit, unique in the chain ignoring case. `SYNTHETIC` ids start with `SYN-`; `REAL` ids must not start with `SYN`.
- `previous_record_sha256`: SHA-256 of the previous record file; 64 zeros in the first record.
- `recorded_date` is ledger metadata. It is not a registry value and not an observation time.
- `recorded_by_role` is `owner` for every `REAL` record, and for every `CORRECTION` and `PREPARED_BASELINE` record.
- A link is `{"relation": "<relation>", "record_id": "<id>"}`, each member on its own line.

### 2.2 Anchor

Held outside the chain. It names the last record.

```json
{
    "domain": "REAL",
    "sequence": 1,
    "record_id": "<id of the last record>",
    "head_sha256": "<sha256 of the last record file>"
}
```

### 2.3 Relations

The set is closed. A link must point to an **earlier** record of the **same** chain.

| Relation | Used by | Target | Count |
|---|---|---|---|
| `artifact_link_target` | `ARTIFACT_APPROVAL` | `ARTIFACT_APPROVAL` | one per linked target |
| `subject_artifact` | `ACTIVATION_DECISION`, `RESTRICTION_DECISION` | `ARTIFACT_APPROVAL` | 1 |
| `constituent` | `REGISTRY_PIN` | approvals, activation and restriction decisions | all the registry uses, no others |
| `registry_pin` | `PREPARED_BASELINE`, `CANDIDATE` | `REGISTRY_PIN` | 1 |
| `baseline` | `CANDIDATE` | `PREPARED_BASELINE` or `PUBLICATION` | 1 |
| `candidate` | `PACKAGE_VERIFICATION`, `ABANDONMENT` | `CANDIDATE` | 1 |
| `package` | `EVIDENCE_ACCEPTANCE` | `PACKAGE_VERIFICATION` | 1 |
| `evidence_acceptance` | `PUBLICATION_AUTHORIZATION` | `EVIDENCE_ACCEPTANCE` | 1 |
| `publication_authorization` | `PUBLICATION_ATTEMPT` | `PUBLICATION_AUTHORIZATION` | 1 |
| `attempt` | `PUBLICATION`, `OUTCOME_UNCERTAIN`, `NOT_PUBLISHED` | `PUBLICATION_ATTEMPT` | 1 |
| `corrects` | `CORRECTION` | any record | 1 |

## 3. Record types

### 3.1 Identity (members in this order), evidence and acceptance

| Type | `identity` | Required evidence | `accepted_by_role` | `compared_with` |
|---|---|---|---|---|
| `ARTIFACT_APPROVAL` | `document_key`, `version_id`, `public_artifact` {`content_type`, `bytes`, `sha256`}, optional `source_master` {`reference`, `sha256` or null}, `links` [{`placeholder`, `document_key`, `version_id`}] | the exact public bytes | `owner` | optional |
| `ACTIVATION_DECISION` | `document_key`, `version_id`, `reference`, `effective_from` | the decision | `owner` | optional |
| `RESTRICTION_DECISION` | `document_key`, `version_id`, `reference` | the decision | `owner` | optional |
| `REGISTRY_PIN` | `state` (`PREPARED` or `ACTIVE`), `registry_sha256`, `registry_bytes`, `commit` | the exact registry bytes **and** separate review evidence | `independent-reviewer` | required |
| `PREPARED_BASELINE` | `commit` (equal to its `PREPARED` pin's), `tree`, `tar_sha256`, `tar_bytes`, `prefix`, `producer` {`blob_id`, `sha256`}, `verifier_report_sha256` | the TAR and its `prepared` verifier report | `independent-reviewer` | required |
| `CANDIDATE` | `kind` (`FIRST_ACTIVATION`, `UPDATE`, `REBUILD`), `commit`, `tree`, `publication_date` (**absent** for `REBUILD`) | optional | — | optional |
| `PACKAGE_VERIFICATION` | `tar_sha256`, `tar_bytes`, `gzip_sha256`, `gzip_bytes`, `prefix`, `listing_sha256`, `checksum_sha256`, `build_output_sha256`, `verifier_report_sha256`, `tools` [{`path`, `blob_id`, `sha256`}] (see 3.2), `php_version`, `git_version` | GZIP, listing, checksum file, build output, verifier report | — | required |
| `EVIDENCE_ACCEPTANCE` | `result` (`accepted` or `rejected`), `limitations`, `gzip_sha256` | the review | `independent-reviewer` | optional |
| `PUBLICATION_AUTHORIZATION` | `registry_sha256`, `gzip_sha256`, `authorization_date` | the owner's decision | `owner` | optional |
| `PUBLICATION_ATTEMPT` | `gzip_sha256`, `target`, `deployment_authorization` {`reference`, `gzip_sha256`, `target`, `date`} | optional | — | optional |
| `PUBLICATION` | `gzip_sha256`, `registry_sha256`, `exposure_date`, `live_evidence_sha256` | the observed live evidence | `independent-reviewer` | required |
| `OUTCOME_UNCERTAIN` | `known`, `unknown` | yes | — | optional |
| `NOT_PUBLISHED` | `exposure_start_utc`, `exposure_end_utc`, `evidence_start_utc`, `evidence_end_utc` (`YYYY-MM-DDTHH:MM:SSZ`) | the positive evidence | — | optional |
| `ABANDONMENT` | `reason` | yes | — | optional |
| `CORRECTION` | `field`, `old_value`, `new_value`, `reason` (all text) | yes | — | optional |

`derived_by_role` may not be `independent-reviewer` on a record that an independent reviewer must accept.

### 3.2 Rules by type

- **Artifacts.** `public_artifact` is mandatory and binds the exact public bytes; `inquiry-consent-text` is `text/html`, every other key `application/pdf` without links. `source_master` is reference metadata only: it never replaces the public bytes, and no private master is needed.
- **Decisions.** `reference` equals the decision's own `record_id`; the registry cites it. The decision names the same document and version as its approved artifact.
- **Pins.** The registry bytes pass the existing `LegalRegistry` parser for the stated state. Each version, activation and restriction in it matches an earlier constituent record, and there is no further constituent.
- **Prepared baseline.** Uses a `PREPARED` pin. A `PREPARED` pin's `commit` is the commit of the isolated evidence repository used by its baseline, **not** the application checkpoint, and the two records name the same one; the pin and the baseline stay separate records. It authorizes no `ACTIVE` publication.
- **Candidate.** Uses an `ACTIVE` pin of the same commit. `FIRST_ACTIVATION` uses a prepared baseline and is impossible after a publication. `UPDATE` and `REBUILD` use the last accepted publication; a rebuild keeps its registry bytes, an update changes them.
- **Package verification.** The GZIP evidence must expand to the recorded TAR identity. The listing starts with the candidate commit, `legal_archive ACTIVE` and the pinned registry hash; the checksum file names the GZIP; the build output holds the builder's `OK` line with the same identities; the verifier report is the matching `verified` report (below).
- **Verifier reports** (prepared baseline and package verification). The evidence is the exact standard output of `verify-legal-candidate.php`: the same bytes, members and member order, with nothing added, repeated or reformatted. `authorizes_release` is `false`, and commit, TAR and registry hashes match the records. Side states and dates:

  | Command | `baseline` | `candidate` | `moscow_date` | `publication_date` |
  |---|---|---|---|---|
  | `prepared` | absent | `PREPARED`, `releasable` false | absent | absent |
  | `first-activation` | `PREPARED`, `releasable` false | `ACTIVE` | the candidate's date | the candidate's date |
  | `update` | `ACTIVE` | `ACTIVE` | the candidate's date | the candidate's date |
  | `rebuild` | `ACTIVE` | `ACTIVE` | present | absent |

  Only a `PREPARED` side has `releasable`. `tools.sha256` names exactly the seven files the verifier reports: `scripts/release/verify-legal-candidate.php`, `legal-history-check.php`, `legal-package-check.php`, `read-tar.php` (same folder) and `app/Services/Legal/LegalArchiveException.php`, `LegalFragment.php`, `LegalRegistry.php`.
- **Tools and PHP.** The `tools` list of a package verification holds all seven of those files with the reported hashes, plus the builder `scripts/release/build-public-package.php` and its `ACTIVE` stage `scripts/release/legal-build-stage.php`. `php_version` is the PHP of that verifier run and equals the report's `tools.php`; the builder's PHP is not recorded separately. A recorded tool hash is what the run or the operator reported. It does not authenticate the executable or prove Git provenance.
- **Acceptance and authorization.** Only an `accepted` acceptance can be authorized. The authorization names the pinned registry and the accepted GZIP; its date is the candidate's publication date. For `REBUILD` it is the date of that decision and creates no expiry.
- **Attempt.** Written **before** any publication action. It needs the publication authorization and a separate deployment authorization citation for the same GZIP and target. One attempt per candidate. The deployment authorization's own form is not designed here.
- **Publication.** Records independently accepted **actual** publication (`accepted_by_role` plus the live evidence). For dated kinds `exposure_date` is the publication date; acceptance may happen later.
- **Not published.** The evidence interval must cover the whole exposure interval.
- **Abandonment.** Only for a candidate never attempted, or confirmed not published.

### 3.3 Recorded states

The report lists states derived from records: `CANDIDATE`, `VERIFIED`, `ACCEPTED` or `REJECTED`, `AUTHORIZED` (publication-authorized only), `PUBLISHED`, `NOT_PUBLISHED`, `UNCERTAIN`, `ABANDONED`, each with `superseded` and `suspended` flags. They are **recorded** states, not facts about the world.

`recorded_state` alone does not say that an authorization still applies. Each candidate also has `recorded_authorization`: `null` if it never had an authorization record, otherwise the `sequences` of all of them, `applicable_by_records` and `not_applicable_because`:

| Reason | Meaning |
|---|---|
| `authorization_suspended` | every authorization record is suspended, itself or through what it depends on |
| `candidate_superseded` | a later candidate exists |
| `pin_superseded` | a different `ACTIVE` pin was recorded after the candidate |
| `candidate_abandoned` | an abandonment is recorded |
| `attempt_recorded` | the one attempt has been used |
| `unresolved_attempt` | some attempt has no established outcome |
| `baseline_disputed` | the published baseline is disputed |
| `baseline_not_current` | the candidate's baseline is no longer the current one |

`applicable_by_records: true` means only that no record stands against it. It is never a permission to publish; the report still says `authorizes_release: false`.

- Only the latest candidate can progress. A changed commit, package or pin means a new candidate, and earlier authorizations no longer apply. A newer, different `ACTIVE` pin recorded after a candidate blocks its authorization and attempt.
- An attempt without an established outcome is `UNCERTAIN`. It blocks every new candidate, authorization and attempt until a `PUBLICATION` or `NOT_PUBLISHED` record resolves it.
- No retry, fallback or publication is ever inferred from a build, verification, commit or push.

## 4. Custody and append procedure (owner-operated)

### 4.1 Requirements before any real record exists

1. An owner-controlled encrypted removable medium, or a separate device that development-environment writes cannot reach. **Demonstrate** the denial of development writes; closing development software proves nothing.
2. The anchor held outside the chain, and the head hash retained separately again.
3. Two backups, one of them offline in a separate location.
4. Separate `REAL` and `SYNTHETIC` chains, in separate places, with no cross-links.

No location is selected by this document. Signatures are deferred.

### 4.2 Appending one record

1. Verify the **existing** chain, on copies, with the head you retained after the previous append (the **old** trusted head). Exit code other than 0: STOP; prepare nothing. The first record has no existing chain.
2. Collect the evidence files and measure their size and SHA-256 with your own tool.
3. On working copies only, write the proposed record. Its `previous_record_sha256` is the old trusted head. Add a trial anchor and compute a trial head for it.
4. Run `ledger` on the working copies with the trial anchor and trial head, and have the proposed record and its evidence independently reviewed. The trial head is **not** a trusted production anchor and replaces nothing; this trial shows structure only, not custody.
5. The owner appends the reviewed record on the custody medium. Never edit, rename or delete an existing record.
6. Compute the SHA-256 of the appended file yourself, compare the file with the reviewed bytes, write the new anchor and retain the new head separately.
7. Back up to both backups.
8. Verify: copy chain, anchor and evidence to a fresh workspace and run `ledger` with the new retained head.
9. Restore-read: restore from a backup into another fresh workspace and run `ledger` again with the new retained head.

Any exit code other than 0: STOP. Do not repair files to make the check pass.

**A structurally invalid record that has already been appended: STOP.** It cannot be repaired by a `CORRECTION`, because the chain is rejected at that record. No automatic repair, deletion, rewriting or recovery procedure is authorized. That is why steps 1 to 4 come before the append.

Development tooling may verify authorized copies only. It never writes to the real ledger.

Retain the publication baseline GZIP, the approved public bytes, the registry and the dependency records. No expiry period has been approved.

## 5. Trusted pin provenance

- A hash measured from a candidate is an observation, not a trusted pin.
- The pin is established by showing that the registry content matches approval and decision records that existed **before** the candidate, and by independent review of that comparison (`compared_with`, `accepted_by_role`).
- The registry hash printed by the builder is never copied back as the pin. The build output is only checked against a pin recorded earlier.
- The `commit` of a `PREPARED` pin identifies the isolated evidence repository's commit (3.2). This document does not create that repository; producing it is a later gate.
- The owner supplies pins to the builder (`--legal-registry-sha256`), the verifier (`--*-registry-sha256`) and, later, the runtime. No tool generates one.

## 6. Manual time observation

### 6.1 Before you observe

- Two reference devices, independent of each other and of the host, using **different** time sources.
- The 30-second limit covers every pair of host and references, including uncertainty: `difference + uncertainty + uncertainty <= 30`. State each uncertainty honestly, in whole seconds, at least 1, covering how the reading was taken. If you cannot state it, STOP.
- Never change a clock to make a check pass.

### 6.2 Record

```json
{
    "record_id": "<id>",
    "domain": "REAL",
    "step": "publication-attempt",
    "mode": "first-activation",
    "publication_date": "<YYYY-MM-DD>",
    "observations": [
        {
            "phase": "before",
            "observer_role": "owner",
            "moscow_date": "<YYYY-MM-DD>",
            "host": {
                "utc": "<YYYY-MM-DDTHH:MM:SSZ>",
                "moscow": "<YYYY-MM-DDTHH:MM:SS+03:00>",
                "uncertainty_seconds": 1
            },
            "references": [
                {
                    "device": "<device label>",
                    "source": "<time source label>",
                    "utc": "<YYYY-MM-DDTHH:MM:SSZ>",
                    "moscow": "<YYYY-MM-DDTHH:MM:SS+03:00>",
                    "uncertainty_seconds": 1
                },
                {
                    "device": "<other device label>",
                    "source": "<other source label>",
                    "utc": "<YYYY-MM-DDTHH:MM:SSZ>",
                    "moscow": "<YYYY-MM-DDTHH:MM:SS+03:00>",
                    "uncertainty_seconds": 1
                }
            ],
            "max_deviation_seconds": 0,
            "evidence": [
                {
                    "file": "<file name>",
                    "bytes": 1,
                    "sha256": "<sha256 of the file>"
                }
            ]
        }
    ]
}
```

- `step`: `build`, `verification`, `evidence-acceptance`, `publication-authorization`, `deployment-authorization`, `publication-attempt`.
- `mode`: `prepared`, `first-activation`, `update`, `rebuild`. `publication_date` exists only for `first-activation` and `update`.
- The full record adds a second observation with `"phase": "after"`, using the same devices and sources.
- `max_deviation_seconds` is the largest difference between any two of the three readings, without uncertainty.
- `moscow_date` is the Moscow date of every reading, also after widening each by its uncertainty.
- `record_id` and labels: at most 64 characters of letters, digits, `.`, `_`, `:`, `-`. `REAL` observations are made by `owner`.

### 6.3 Procedure for each critical step

1. Read host and both references, keep evidence (for example photographs or exports), write the record with the `before` observation.
2. Run `time-start`. Anything but exit 0: do not start the step.
3. Perform the step.
4. Read again, keep evidence, write a second record holding both observations. Keep both record files and do not change the `before` observation or any of its evidence after `time-start`.
5. Compare the two record files yourself: the `before` observation is identical and its evidence files are unchanged. The tool sees one record at a time and does **not** make this comparison. Then run `time`.
6. List the checked records and their evidence files as evidence of the step's ledger record. The attempt record is written before the action, so it can carry only the `before` record; the outcome record carries the full one.

Each check uses its own evidence directory holding exactly the files that record lists.

### 6.4 Date rules

| Mode | Publication date | Midnight guard | Expiry |
|---|---|---|---|
| `prepared` | none | not applied | none |
| `first-activation`, `update` (restriction-only updates included) | required, Moscow today | 23:45:00 to 00:15:00, both included | after the publication date |
| `rebuild` | none; historical `effective_from` values stay | not applied | none; future-dated activations stay rejected by the verifier |

For dated modes, build, verification, technical acceptance, both authorizations and the attempt happen on the publication date, and no step may start or finish inside the guard. The guard applies to each reading **widened by its uncertainty**: with 1 second of uncertainty the last acceptable reading before the guard is 23:44:58 and the first after it is 00:15:02.

Preparation before publication day may be allowed, but the activation commit, push and publication need their own planning and authorization. The 18:00 Moscow start cut-off for the second session is **provisional** and is not checked. No final cut-off and no deployment duration have been established.

### 6.5 STOP conditions

STOP on any rejected check, a missing source or device, uncertainty that cannot be stated, a date change, the guard, or a missed agreed cut-off. There is no automatic retry. `time-start` is the check before the action; `time` is the check after it. The report states what follows:

| `required_action` | When | What you do |
|---|---|---|
| `STOP_WITHOUT_RETRY` | any failure not listed below | Stop. Record what happened. Continuing needs a new decision |
| `ABANDON_CANDIDATE` | the date is found expired by `time-start`, or by `time` for a step before the attempt | Record `ABANDONMENT`. Never re-date the candidate |
| `RECORD_OUTCOME_UNCERTAIN_IF_OUTCOME_NOT_ESTABLISHED` | **any** failure of `time` for the step `publication-attempt`: either phase, the record itself or its evidence | Record `OUTCOME_UNCERTAIN` unless the outcome is positively established. Do not abandon. It blocks new candidates |

`if_attempt_occurred: RECORD_OUTCOME_UNCERTAIN_IF_OUTCOME_NOT_ESTABLISHED` accompanies a STOP when the tool cannot tell whether an attempt occurred: a usage error, an observation record that cannot be read or does not name a known step, unusable inputs of such a record, or a `time-start` of a `publication-attempt` record that fails as a whole. **If an attempt occurred and its outcome is not established, record `OUTCOME_UNCERTAIN`.** A broken record is never evidence that nothing happened. This also applies when there is no report at all.

## 7. Corrections, uncertainty and disputed baselines

- Records are immutable. A `CORRECTION` names the record, the field (a dot path such as `identity.effective_from` or `links.0.record_id`), its current value (text as it is; other values as compact JSON), the new value and the reason.
- **Every correction is material.** It suspends the corrected record and every record that directly or indirectly depends on it. Correcting the correction restores nothing.
- Dependence is the links **and** two lifecycle reliances that have no link. A candidate was admitted only because every earlier attempt was settled, so it relies on each `NOT_PUBLISHED` record that stood then. An abandonment of an attempted candidate relies on that candidate's `NOT_PUBLISHED`. When such a record is suspended, everything built on those candidates (verification, acceptance, authorization, attempt, publication, later candidates) is suspended with it, the attempt it settled is `UNCERTAIN` again, and an affected publication disputes the baseline.
- A later `NOT_PUBLISHED` or `PUBLICATION` record for the earlier attempt states what happened. It restores no suspended record and clears no dispute. A publication recorded for an attempt older than the baseline's is history only: the baseline never moves back to it.
- An abandonment suspended together with the outcome it relied on no longer settles anything; after new positive evidence it may be recorded again.
- No record that grants or advances trust may link to a suspended record. Outcome and abandonment records may still be appended, to record facts.
- Continuing needs new records: new verification of the **same** package, new acceptance and new authorization if the candidate itself is not suspended; otherwise new approvals, decisions, pins and baseline as far as the suspension reaches, and a new candidate. If the actual artifact, registry or package is wrong, a new candidate is required.
- A correction that reaches an accepted publication makes the baseline **disputed**. New candidates are blocked and there is no fallback to an earlier publication. No procedure for clearing a dispute is approved; the ledger stays blocked until the owner approves one.
- A `PUBLICATION` recorded on a suspended chain is kept as history, is itself suspended and disputes the baseline.

## 8. Technical and operational acceptance

| Checked by the tool | Needs a person, and is not established by the tool |
|---|---|
| Names, sequence, canonical bytes, hash chain | That the records are the only history that ever existed |
| Anchor and supplied head agree with the last record | That anchor and head were kept independently and the head was not taken from the chain |
| Listed evidence exists with that size and hash | That the evidence is genuine and shows what is claimed |
| Links, identities and lifecycle rules | That approvals, reviews and acceptances happened |
| Registry content matches earlier records | Who derived the pin and from where |
| GZIP expands to the recorded TAR; reports agree | That the build and verification ran as recorded |
| Publication records are consistent | That anything was or was not exposed to the public |
| Observation records are consistent | That the readings were taken, the sources authentic, the devices independent |

Actual custody, the independence of the time sources, the human acceptances and any real publication exposure remain operational evidence requirements: they are shown by people and their evidence, not by this tool.

Acceptance of the custody arrangement, the demonstration of write denial, a backup restore and a rehearsal of these procedures are separate operational steps that have not happened. Successful software tests do not perform them.

## 9. Limitations

- The ledger is **unsigned**. Anyone able to rewrite the whole chain, the anchor **and** the retained head can produce a consistent false history. Only independent custody of the head protects against that.
- The ledger check does not require time observations; that they exist at every critical step is a procedural duty.
- Manual observations are consistency evidence, not cryptographic or continuous proof of time.
- A consistent result is not legal approval, not publication evidence and not a release authorization.
