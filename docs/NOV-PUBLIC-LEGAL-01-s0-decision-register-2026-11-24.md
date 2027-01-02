# NOV-PUBLIC-LEGAL-01 S0 — Decision register (2026-11-24)

**Documentation-only checkpoint (S0).** No application, configuration, route, migration, dependency, test or legal-PDF change; no database, VPS, SMTP, mailbox or secret access; no regulatory submission. Status of every stage, gate and risk is authoritative in [`roadmap.md`](roadmap.md); this file keeps the detail. Companion files: [retention-rule register](NOV-PUBLIC-LEGAL-01-s0-retention-rule-register-2026-11-24.md), [Roskomnadzor registry discrepancy register](NOV-PUBLIC-LEGAL-01-s0-rkn-registry-discrepancy-register-2026-11-24.md), [legal-evidence prerequisites](NOV-PUBLIC-LEGAL-01-s0-legal-evidence-prerequisites-2026-11-24.md).

Nothing in this file is a legal opinion. No statement here says that any text, process or architecture is legally sufficient, approved or compliant.

> **Update 2026-11-25:** S0 is **CLOSED AND PUSHED** at documentation checkpoint `593d9c71f1d30835f2ac1a6ba5e8f64650548219` (owner-console evidence). §2 below is the **historical** record of the original S0 task, which read Git state only from `.git` files and ran no commands; it is not rewritten. Later owner decisions and evidence (business model and prebooking, document generation, working legal revisions, registry extract, Qui-Quo, Sources workflow) are in [closure and transition](NOV-PUBLIC-LEGAL-01-s0-closure-and-transition-2026-11-25.md). Decision statuses and IDs here are unchanged.

## 1. Evidence legend

| Label | Meaning |
|---|---|
| `VERIFIED_IN_REPO` | Seen in repository files (read-only) at the time of writing. |
| `OWNER_PROVIDED_EVIDENCE` | Stated or supplied by the owner (including owner-run console results and registry facts). **Not independently verified** here. |
| `PROPOSED` | A design or recommendation. Not a decision unless a row says `OWNER_CONFIRMED`. |
| `UNVERIFIED` | Cannot be established from the repository or the sources available to this task. |

Decision status values: `OWNER_CONFIRMED` (decided by the owner) · `RECOMMENDATION` (proposed, awaiting owner/counsel) · `UNRESOLVED` (no proposal accepted, or facts missing).

## 2. Repository baseline and guard limits

| Item | Value | Evidence |
|---|---|---|
| Branch | `db-rebuild-stage3` | `VERIFIED_IN_REPO` (`.git/HEAD` read) |
| HEAD | `67e425b5b86824631e16b1839caa0d48b924e168` | `VERIFIED_IN_REPO` (`.git/refs/heads/db-rebuild-stage3` read) |
| Application checkpoint | `59d9c2299f6428c1bd2c16ff59c79df93570ec71` (`fix: unify public office operating information`) | recorded in [`roadmap.md`](roadmap.md) §A10.O |
| Working-tree cleanliness, staging area, tracking/origin alignment | Owner-console check: local, tracking and live origin HEAD all `67e425b5b86824631e16b1839caa0d48b924e168`; staging empty; the six expected S0 documentation changes; an unrelated untracked `public/documents/documents.zip` was found and the exact-scope guard stopped correctly (the owner handles it separately; it was not read or touched by S0). The S0 task itself ran no Git command | `OWNER_PROVIDED_EVIDENCE` |
| Tests | **2656 tests / 20707 assertions per PHP version on 8.3.36, 8.4.13, 8.5.12**, 0 failures/errors, 1 skipped packaging-related test per run, 1 PHPUnit XML-schema deprecation per run, SQLite `:memory:` isolation | `OWNER_PROVIDED_EVIDENCE`; already recorded in [`roadmap.md`](roadmap.md) §A10.F and R-T1 |
| Historical results | 2646 / 20559 (`b7adafda`) and 2646 / 20567 (`72ae200d`) remain **historical** and are not merged with the figure above | `VERIFIED_IN_REPO` |
| New test results | **None.** S0 ran no PHPUnit and no other test. | — |

A grep of `tests/` found `docs/` only inside comments and one packaging fixture string; no test asserts documentation text, so a documentation-only change needs no test run.

## 3. Owner-confirmed decisions and facts (recorded, not re-decided)

### 3.1 Business decisions confirmed for this workstream (`OWNER_PROVIDED_EVIDENCE`, status `OWNER_CONFIRMED`)

| ID | Decision |
|---|---|
| OC-01 | Public website visitors can submit inquiries **without registration**. |
| OC-02 | Internal inquiry recipient stays `straus97@mail.ru`. |
| OC-03 | Public company e-mail stays `avilonatur@bk.ru`. |
| OC-04 | Personal-data consent stays **separate** from acceptance of the User Agreement. |
| OC-05 | Inquiries that do not result in a contract: maximum **12 months after the last substantive interaction**, with earlier destruction when legally required (purpose ended, etc.) and independently justified lawful retention exceptions. |
| OC-06 | Contract-related records, accounting records, consent evidence and other categories need **separate** retention rules; **no period is invented** here. |
| OC-07 | All future CRM documents must support automated generation, versioning and protected storage. |
| OC-08 | The November public-only release must not depend on completion of the full CRM. |
| OC-09 | No paid services or new paid dependencies. |
| OC-10 | Routine use of Avilona's Russian enhanced qualified electronic signature (УКЭП/UKEP) is **not** an accepted operational requirement for the contract-signing workflow (*corrected 2026-11-25: the earlier wording "UK qualified electronic signature" was erroneous*). Scanned signatures are **not** automatically deemed legally sufficient. |

### 3.2 Owner-confirmed facts added 2026-11-24 (`OWNER_PROVIDED_EVIDENCE`)

| ID | Fact | Status |
|---|---|---|
| NF-01 | Avilona has **completely discontinued MAG.Travel (Master Agent)**. | `OWNER_CONFIRMED` |
| NF-02 | No historical Avilona tourist personal data remains with MAG.Travel. | `OWNER_CONFIRMED` — **CLOSED** on the owner's statement under their responsibility; not independently verified; no destruction certificate, provider confirmation or technical verification was obtained |
| NF-03 | All business and data-processing arrangements with MAG.Travel have ended; no further contact with MAG.Travel is required. | `OWNER_CONFIRMED` — **CLOSED** on the same basis (owner-confirmed, not independently verified provider evidence) |
| NF-04 | The current formally appointed person responsible for organizing personal data processing. | **UNKNOWN** |
| NF-05 | Existence of a current appointment order. | `UNVERIFIED` |
| NF-06 | Appointing the **general director** as the responsible person is the *recommended organizational solution*. It is **not** an owner-confirmed appointment. | `RECOMMENDATION` |
| NF-07 | Avilona arranges **standalone airline tickets, accommodation and transfers** (besides tour packages). | `OWNER_CONFIRMED` |
| NF-08 | Transfers are performed by **third-party carriers**, not by Avilona's own transport. | `OWNER_CONFIRMED` |
| NF-09 | Travel-agency registry number **РТА 0013440**. | `OWNER_CONFIRMED` |
| NF-10 | Roskomnadzor personal-data operator registration number **78-20-007148**. | `OWNER_CONFIRMED` (registration); current accuracy of the entry is **not** confirmed |

Preserved without change: legal address `198302, г. Санкт-Петербург, вн. тер. г. муниципальный округ Красненькая речка, ул. Морской Пехоты, д. 10, к. 1, литера А, кв. 22` (ЕГРЮЛ-based, shown only as «Юридический адрес»; registry-extract confirmation dated 24.11.2026 is `OWNER_PROVIDED_EVIDENCE`); customer-service office `198261, Санкт-Петербург, ул. Генерала Симоняка, д. 10`, visits by prior arrangement; ООО «Авилона», ИНН 7805502454, КПП 780501001, ОГРН 1097847289803; public e-mail and internal recipient as above; payment practices and the document-automation requirement (OC-07) as recorded in [`README.md`](README.md) §9A and [`roadmap.md`](roadmap.md) §A10.L. NF-07/NF-08 are inputs to the legal-document revision (R-L1/N-4) and to the registry review (RKN-04/05); they change no public copy in S0.

## 4. Decision register DR-01 … DR-18

IDs are stable: they are never renumbered or reused. Each row separates what is confirmed, what is recommended and what is unresolved.

**Mandatory-law rule (applies to every row).** Owner acceptance of a *technical* or *project* risk does **not** waive statutory obligations. Written owner acceptance is **not** a substitute for legally required consent evidence, data-localization evidence, Roskomnadzor notification accuracy, or destruction procedures. Unresolved mandatory compliance conditions stay OPEN. (The G7 wording "or explicitly accepted in writing by the owner" in [`NOV-PUBLIC-01`](NOV-PUBLIC-01-november-public-release-readiness-2026-10-31.md) §13 is a *project-gate* convention for the legal-PDF and opening-hours item; it is not a legal waiver and is not extended to the items below.)

| ID | Decision needed | Confirmed (owner) | Recommendation (`PROPOSED`) | Unresolved |
|---|---|---|---|---|
| DR-01 | How consent for anonymous public inquiries is evidenced in the public release | OC-01, OC-04 | Dedicated minimal receipt (one row per submission, no name/e-mail/message/IP/user-agent/captcha) as the **target**; **mail-only evidence is an interim development stage, not an approved production solution** | Whether and when the receipt must exist before go-live is a **mandatory compliance condition** for counsel to define; it cannot be closed by owner acceptance of a gap |
| DR-02 | How a receipt stays attributable to the data subject | — | L1 correlation via the mail thread; L2 the destruction act lists the receipt reference next to the minimum subject identification; **L3 keyed e-mail identifier is not in the baseline** and needs a documented purpose, retention rule and access model first. A UUID alone does not prove who consented | Choice of L1/L2/L3; counsel view on listing a reference in the act |
| DR-03 | Definition of "substantive interaction" and "purpose ended" for non-contract inquiries | OC-05 (rule exists) | Define in writing which events count (staff reply, visitor follow-up, quotation, negotiation) and which do not (automatic acknowledgement, spam); the clock is never inferred from the submission timestamp | The definition itself |
| DR-04 | Receipt lifetime relative to the mail thread; **retention period for consent evidence** | OC-06 (separate rule, none invented) | Evaluate: destroy with the thread / keep longer under L2 / keep longer under L3 | Period and basis — `NOT_DECIDED`; 12 months is **not** assigned to it |
| DR-05 | Mailbox: keep the consumer mailbox `straus97@mail.ru` as the inquiry store, or move to a company-domain mailbox; provider meaning of "delete" | OC-02 (recipient preserved) | Decide before go-live whether a consumer mailbox can be a controlled store; confirm provider deletion semantics | Decision and provider facts |
| DR-06 | Behaviour if the evidence record cannot be written (fail closed vs accept without evidence) | — | Fail closed with the existing generic visitor error | Owner decision; accepting inquiries **without** mandatory evidence is not a pure owner-risk choice (mandatory-law rule) |
| DR-07 | Backup retention facts; restore re-application of destruction; acceptability of erasure-by-expiry | — | After any restore, re-apply the destruction register before serving traffic | Backup retention (R-V2), counsel view on erasure-by-expiry |
| DR-08 | Source of truth for legal texts; version label scheme; archive location | OC-04 | Immutable archive of **public legal text only** with SHA-256 per version (see prerequisites file §2) | Label scheme; approval references |
| DR-09 | Treatment of acceptances that predate the registry | — | Production has never been deployed; earlier text is recoverable only from Git history (best effort) | What the former REG.RU-hosted site collected and kept (`UNVERIFIED`) |
| DR-10 | Destruction act: responsible signatory/commission, paper vs electronic form, template approval, protected storage location | OC-10 | Wet-signed paper act unless counsel says otherwise; scan = convenience copy | All items; Order No. 179 form requirements need primary-source verification |
| DR-11 | Ownership and scheduling of **ORG-RKN-01** (registry entry review/amendment) | — | Must proceed **independently of full-CRM completion and without unjustified delay**; first step is fact-gathering (see RKN register §5), not drafting a notification | Owner of the task, target date, counsel involvement |
| DR-12 | Tourvisor module on `/tours`: keep + disclose / click-to-load / other; Policy addendum | — | Assess separately from analytics and outbound links; no change in S0 | Provider role, retention, localization (`PRIVACY_LEGAL_FACT_REQUIRED`, N-6) |
| DR-13 | Approval to vendor free third-party static assets later; licence-notice handling | OC-09 | Free/local assets preferred; exact versions, licences, visual parity; **no download in S0** | Approval and the later download step |
| DR-14 | Cookie-page wording about remaining third-party hosts | — | Disclose or localize the unconditional CDN/font hosts | Wording (counsel); runtime facts |
| DR-15 | Keep or remove the visitor acknowledgement mail | — | Keep bounded behaviour until decided (N-7) | Owner decision |
| DR-16 | Acceptance of the "unverified e-mail address" limit (no double opt-in) | — | Document the limit; a receipt proves a session ticked the boxes, not that the owner of the typed address consented | Counsel/owner decision |
| DR-17 | The person responsible for organizing personal-data processing (and its appointment order) | NF-04: currently **UNKNOWN**; NF-05 order **UNVERIFIED** | **Recommendation only (NF-06):** appoint the general director, subject to formal company confirmation (order/decision) | The appointment itself; whether any order exists |
| DR-18 | Visitor wording for an *uncertain* mail-delivery outcome; expiry value of the form context | — | Conservative: never promise exactly-once delivery; no blind automatic retry | Texts and TTL value |

## 5. Public-release blockers vs future CRM tasks

Classification is `PROPOSED` and subject to counsel; it does not change any gate status in [`roadmap.md`](roadmap.md).

| Item | Class | Note |
|---|---|---|
| Approved legal documents and consent text (G7 legal-PDF part, R-L1, N-4) | **Public blocker — OPEN** | PDFs not replaced in S0 |
| Consent evidence for anonymous inquiries (DR-01/02) | **Public blocker — OPEN (mandatory condition)** | mail-only stays interim; not closable by owner acceptance |
| Retention/destruction procedure for public inquiries (RR-01, RR-06) incl. statutory destruction acts | **Public blocker — OPEN (mandatory condition)** | procedure/organizational first; code later |
| Roskomnadzor entry accuracy and organizational prerequisites (ORG-RKN-01) | **Mandatory compliance condition — OPEN; proceeds independently of CRM** | no notification drafted from unverified facts |
| Personal-data localization evidence (R-V5) | **Public blocker — OPEN** | |
| Cookie page vs unconditional third-party loads | **Public blocker candidate** | fix by disclosure or local assets |
| Infrastructure gates (R-V2, R-V3, R-V4, R-V6, G6 SMTP, BK-4A) | **Public blocker — OPEN** | BK-4A stays blocked and paused |
| CRM data retention (R-B, U-10, AOA-13/16), CRM destruction acts, contract-document generation/versioning/protected storage (OC-07), contract signing workflow (OC-10), Qui-Quo | **Future CRM tasks** | outside the public-only release; not waived for any CRM go-live |

Production remains **NOT DEPLOYED / NO-GO**. The public-only release stays independent of the full CRM (OC-08) **without** waiving any mandatory privacy or legal release condition.

## 6. Factual questions (owner / infrastructure)

| ID | Question | Status |
|---|---|---|
| FQ-1 | Full text of the current Roskomnadzor registry entry (all fields) | `UNVERIFIED` (only a summary was provided) |
| FQ-2 | MAG.Travel (Master Agent): arrangement terminated and no historical customer data held (NF-02/03) | **CLOSED** — `OWNER_CONFIRMED` (not independently verified; no certificate or provider confirmation obtained; no further contact required). Registry amendment (ORG-RKN-01), appointment of the responsible person (DR-17) and other compliance requirements stay OPEN |
| FQ-3 | Where data is actually stored today (AdminVPS, mailbox provider, Tourvisor) vs "software provider's server" in the entry | `UNVERIFIED` |
| FQ-4 | Mailbox storage location and terms for `straus97@mail.ru` and `avilonatur@bk.ru` | `UNVERIFIED` |
| FQ-5 | Backup retention and restore behaviour (R-V2) | `UNVERIFIED` |
| FQ-6 | Tourvisor's processing role, retention, localization | `UNVERIFIED` |
| FQ-7 | Actual browser requests with/without cookie consent (authorized environment only) | `UNVERIFIED` |
| FQ-8 | Production values of `MAIL_MAILER`, `SESSION_DRIVER`/encryption, `LOG_CHANNEL`/`LOG_LEVEL`, `CAPTCHA_DISABLE`, trusted proxies, cron `schedule:run` | `UNVERIFIED` |
| FQ-9 | Existing mailbox content older than 12 months (initial destruction backlog) | `UNVERIFIED` |
| FQ-10 | Does an appointment order for the responsible person exist (NF-05) | `UNVERIFIED` |
| FQ-11 | Which recipients receive customer data for standalone tickets, accommodation and transfers (airlines, hotels, third-party carriers) and whether any is outside Russia (NF-07/08) | `UNVERIFIED` — not proven by hostname or business type |

## 7. What S0 did not do

No S1 or later slice; no code, config, route, migration, test, dependency or legal-PDF change; no Project Sources refresh; no Roskomnadzor submission or draft notification; no commit or push.

## 8. Update 2026-11-25 — DR-08 and DR-09 after the S1 scope adjustment

Documentation only; prepared from base `b89dd39a`, not yet committed or pushed. §4 rows are not rewritten and no ID changes. Owner-confirmed decisions and evidence: [prerequisites §8](NOV-PUBLIC-LEGAL-01-s0-legal-evidence-prerequisites-2026-11-24.md).

| ID | Change | Status |
|---|---|---|
| DR-08 | The owner confirmed that application version history starts with approved new revisions. The proposed version IDs, record shape, activation rules and master-document handling are technical proposals only. Label scheme, approval references, approval authority and effective-date meaning are not decided | **OPEN** |
| DR-09 | A verified private preservation source now exists for the five legacy PDFs as of `b89dd39a` (`OWNER_CONSOLE`). It resolves only acceptances matching those exact bytes; earlier texts, registration/review/publication Blade hashes and what the former site collected remain unresolved | **Not globally closed** |

Nothing here is legal approval. S1-A and S1-B are not authorized.

## 9. Update 2026-11-25 — DR-08 and DR-09 after S1-A

Documentation only. §8 is kept as historical; its "not authorized" wording is superseded for S1-A only, which is implemented and pushed at `7706517d` ([S1-A closure](NOV-PUBLIC-LEGAL-01-s1a-closure-2026-11-25.md)). S1-B is not authorized.

| ID | Clarification | Status |
|---|---|---|
| DR-08 | S1-A implements a technical record shape, `rev-NNNN` version IDs, approval-reference and activation rules in a validator. No registry or archive exists. The code decides nothing about approval authority, actual approval references, effective-date meaning, approved texts or master-document handling, and its label form is not an owner decision | **OPEN** |
| DR-09 | No new evidence about earlier acceptances. S1-A reads no historical data and resolves no historical hash | **Partially evidenced; not globally closed** |

## 10. Update 2026-12-08 — ORG-RKN-01 progress

Documentation only; `OWNER_PROVIDED` / `CHAT_REVIEWED`. Earlier rows are not rewritten. Details: [ORG-RKN-01 progress checkpoint 2026-12-08](ORG-RKN-01-progress-checkpoint-2026-12-08.md).

| ID | Clarification | Status |
|---|---|---|
| NF-04 | General director named as responsible person in the electronically transmitted amendment notification | Formal appointment **NOT CONFIRMED** |
| NF-05 / FQ-10 | Draft appointment order prepared; execution, number and signing date unconfirmed | `UNVERIFIED` |
| NF-06 | Recommendation followed in the notification and draft; not an appointment | `RECOMMENDATION` |
| DR-11 | Work in progress; task owner, target date and counsel involvement not recorded | **OPEN** |
| DR-17 | Appointment not completed | **OPEN** |
| FQ-1 / FQ-3 | Registry entry not verified; storage facts only partly informed | `UNVERIFIED` |

## 11. Update 2026-12-20 — B1a closure and appointment-order evidence

Documentation only. Earlier rows are not rewritten and no ID changes. Records: [B1a closure](NOV-PUBLIC-LEGAL-01-b1a-closure-2026-12-19.md) · [ORG-RKN-01 progress checkpoint 2026-12-20](ORG-RKN-01-progress-checkpoint-2026-12-20.md).

| ID | Clarification | Status |
|---|---|---|
| DR-08 | B1a added a technical PREPARED registry state (`b27157ac`). It decides nothing about approval authority, approval references, effective-date meaning, approved texts or master-document handling | **OPEN** |
| NF-04 | General director assigned as responsible person, per the reviewed scan of Order No. 03 dated 2026-12-17 (`CHAT_REVIEWED_SIGNED_ORDER_SCAN`) | Signing date and signature authenticity **not independently verified**; no retroactive effect claimed |
| NF-05 / FQ-10 | A signed scan of the appointment order was reviewed; the original was not examined | Evidence recorded, partly verified |
| NF-06 | The recommendation matches the order shown in the scan | Kept as historical recommendation |
| DR-11 | Owner reports the notification sent; delivery, acceptance and registry update unverified | **OPEN** |
| DR-17 | Order evidence recorded; this record does not decide closure | **OPEN** |

## 12. Update 2026-12-21 — B1b-V closure

Documentation only. Earlier rows are not rewritten and no ID changes. The "S1-B is not authorized" wording of §8 and §9 is historical for B1a and B1b-V only; the rest of S1-B stays unauthorized. Record: [B1b-V closure](NOV-PUBLIC-LEGAL-01-b1bv-closure-2026-12-21.md).

Nine technical decisions were approved for B1b-V and are recorded in [closure §3](NOV-PUBLIC-LEGAL-01-b1bv-closure-2026-12-21.md). They are technical contracts of an offline verifier; they are not new DR items and they resolve none.

| ID | Clarification | Status |
|---|---|---|
| DR-08 | B1b-V (`582fff6b`) checks append-only registry history, Europe/Moscow date rules and a last-published baseline taken as a technical trust model. No publication ledger or procedure exists. It decides nothing about legal approval authority, actual publication dates, approval references, legal wording, retention terms or master-document handling | **OPEN** |
| DR-09 | No new evidence about earlier acceptances. B1b-V reads no historical data and resolves no historical hash | **Unresolved requirements OPEN** |
| DR-11 / DR-17 | Not addressed by B1b-V; ORG-RKN-01 is unchanged by this record | **OPEN** |

Retention decisions are not affected. B2-A is **PROPOSED, not authorized** ([closure §10](NOV-PUBLIC-LEGAL-01-b1bv-closure-2026-12-21.md)). Production **NOT DEPLOYED / NO-GO**.

## 13. Update 2026-12-27 — B1b-R closure

Documentation only. Earlier rows and updates are not rewritten and no ID changes. The "S1-B is not authorized" wording of §8 and §9 is historical for B1a, B1b-V and B1b-R only; the rest of S1-B stays unauthorized. Record: [B1b-R closure](NOV-PUBLIC-LEGAL-01-b1br-closure-2026-12-27.md).

Ten technical decisions, D1–D10, were approved for B1b-R and are recorded in [closure §3](NOV-PUBLIC-LEGAL-01-b1br-closure-2026-12-27.md). They are technical contracts of an unwired loader; they are **not** new DR items and they resolve none. D1–D10 are a separate numbering from DR-01…DR-18.

| ID | Clarification | Status |
|---|---|---|
| DR-08 | B1b-R (`fc6c52f5`) reads the version named by the last activation and rejects the whole load if any activation is future-dated in Europe/Moscow. It requires a registry pin whose provenance is not established. It decides nothing about legal approval authority, actual publication dates, approval references, legal wording, retention terms or master-document handling | **OPEN** |
| DR-09 | No new evidence about earlier acceptances. B1b-R renders the current consent version only, reads no historical data and resolves no historical hash | **Unresolved requirements OPEN** |
| DR-11 / DR-17 | Not addressed by B1b-R; ORG-RKN-01 is unchanged by this record | **OPEN** |

Retention decisions are not affected. B2-A stays **PROPOSED, not authorized**. Production **NOT DEPLOYED / NO-GO**.

## 14. Update 2026-12-27 — S1B-RT-PREP-01 closure and technical decisions T01–T13

Documentation only. Earlier rows and updates are not rewritten and no ID changes. The "B2-A stays PROPOSED" statement of §13 stays valid; its "S1-B is not authorized" wording is historical for B1a, B1b-V, B1b-R and S1B-RT-PREP-01 only, and the rest of S1-B stays unauthorized. S1B-PLAN-01 and Evidence C (S1B-EC-01) are independently accepted; S1B-RT-PREP-01 is implemented and pushed at `58109b43`. Record: [S1B-RT-PREP-01 closure](NOV-PUBLIC-LEGAL-01-s1b-rt-prep-01-closure-2026-12-27.md).

The owner explicitly approved the technical decisions **T01–T13** (`OWNER_APPROVED`). They are **not** DR items, they resolve none, and they are numbered separately from DR-01…DR-18 and from D1–D10 of §13. Approval is not implementation:

| ID | Approved technical decision | State |
|---|---|---|
| T01 | Independent registry pin, outside Git, per release | Required by code as an argument; no real pin or procedure — unresolved |
| T02 | Future archive under `resources/legal-archive/`, outside `public/` | Not implemented |
| T03 | The web application must not be able to write to the archive | Not implemented |
| T04 | Explicit validated asset root; legal document links independent of an untrusted request `Host` | Implemented for legal links, unwired |
| T05 | External owner-controlled publication ledger | Not implemented |
| T06 | Render only consent content verified by `LegalCurrentConsent` | Implemented, unwired |
| T07 | Generic HTTP 503 when verified consent is unavailable | Implemented, unwired |
| T08 | No stale, static, previous-version or unverified legal fallback | Implemented, unwired |
| T09 | Class-only failure logging, without exception details or traces | Implemented, unwired |
| T10 | Mandatory active archive package validation after activation | Not implemented (`legal_archive=NOT_ACTIVE`) |
| T11 | Append-only version and activation history | Offline history check only (B1b-V), not wired |
| T12 | Synthetic rehearsal before actual activation | Not performed |
| T13 | Coordinated initial activation of all six legal documents | Not performed, not authorized |

| ID | Clarification | Status |
|---|---|---|
| DR-08 | T01–T13 and S1B-RT-PREP-01 decide nothing about legal approval authority, actual approved revisions, approval references, legal effective dates, retention terms or master-document handling | **OPEN** |
| DR-09 | No new evidence about earlier acceptances. Historical acceptance reconstruction is not addressed | **Unresolved requirements OPEN** |
| DR-11 / DR-17 | Not addressed; ORG-RKN-01 is unchanged by this record | **OPEN** |

Retention decisions are not affected. B1c, B2-P and S2–S9 are not authorized; B2-A stays **PROPOSED, not authorized**. Production **NOT DEPLOYED / NO-GO**.

## 15. Update 2026-12-29 — S1B-PKG-PREP-01 closure

Documentation only. Earlier rows and updates are not rewritten and no ID changes. The "S1-B is not authorized" wording of §8 and §9 is historical for B1a, B1b-V, B1b-R, S1B-RT-PREP-01 and S1B-PKG-PREP-01 only; the rest of S1-B stays unauthorized. S1B-PKG-PREP-01 is implemented and pushed at `3ed4ca2a`, unwired. Record: [S1B-PKG-PREP-01 closure](NOV-PUBLIC-LEGAL-01-s1b-pkg-prep-01-closure-2026-12-29.md).

The owner explicitly approved (`OWNER_APPROVED`) **S1B-PKG-PLAN-01 option B** with **validation scope 2(b)**: exactly two new files, no existing file modification, and **no** synthetic rehearsal mechanism. As implemented, the scope is the unchanged package check, then an independent registry pin, then no future-dated activation; there is no history verification. These are technical decisions: they are **not** DR items and they resolve none. The planning clarifications F01–F04 are not DR items either.

| ID | Clarification | Status |
|---|---|---|
| DR-08 | The stage checks a supplied pin and activation dates. It decides nothing about legal approval authority, actual approved revisions, approval references, legal effective dates, retention terms or master-document handling; pin and instant provenance are not established | **OPEN** |
| DR-09 | No new evidence about earlier acceptances. Historical acceptance reconstruction is not addressed | **Unresolved requirements OPEN** |
| DR-11 / DR-17 | Not addressed; ORG-RKN-01 is unchanged by this record | **OPEN** |

T01–T13 (§14) are unchanged; T10 stays not implemented. Retention decisions are not affected. B1c, B2-P and S2–S9 are not authorized; B2-A stays **PROPOSED, not authorized**. Production **NOT DEPLOYED / NO-GO**.

## 16. Update 2026-12-30 — S1-B builder composition closure

Documentation only. Earlier rows and updates are not rewritten and no ID changes. The "S1-B is not authorized" wording of §8 and §9 is historical for B1a, B1b-V, B1b-R, S1B-RT-PREP-01, S1B-PKG-PREP-01 and the builder composition only; the rest of S1-B stays unauthorized. The builder composition is implemented and pushed at `235e1407`. Record: [builder composition closure](NOV-PUBLIC-LEGAL-01-s1b-builder-composition-closure-2026-12-30.md).

The owner explicitly approved (`OWNER_APPROVED`) six technical decisions, the exact file scope and the optimized QA plan:

1. An explicit `legal_archive` state is required in the selected revision's manifest.
2. Revisions without that field are refused.
3. The registry pin is an independent command-line option, with strict `--name=value` argument syntax.
4. Two ordered application commits.
5. The `NOT_ACTIVE` branch must be removed in a separately authorized future activation change set.
6. Copied-production-builder integration tests in disposable synthetic Git repositories are authorized.

These are technical decisions: they are **not** DR items and they resolve no legal decision.

**T10 (supersedes the "not implemented" statements of §14 and §15).** Conditional mandatory `ACTIVE` validation is implemented in the production builder and tested with synthetic repositories. It is **not** fully operationally complete: the real archive is `NOT_ACTIVE`, and the `ACTIVE`-only activation contract, the real archive, actual pin provenance and publication authorization remain open. T01–T09 and T11–T13 are unchanged.

| ID | Clarification | Status |
|---|---|---|
| DR-08 | The composed builder checks a supplied pin and activation dates for an `ACTIVE` manifest; the committed manifest is `NOT_ACTIVE`. It decides nothing about legal approval authority, actual approved revisions, approval references, legal effective dates, retention terms or master-document handling; pin provenance and trusted time are not established | **OPEN** |
| DR-09 | No new evidence about earlier acceptances. Historical acceptance reconstruction is not addressed | **Unresolved requirements OPEN** |
| DR-11 / DR-17 | Not addressed; ORG-RKN-01 is unchanged by this record | **OPEN** |

Retention decisions are not affected. B1c, B2-P and S2–S9 are not authorized; B2-A stays **PROPOSED, not authorized**. Production **NOT DEPLOYED / NO-GO**.

## 17. Update 2026-12-31 — remaining S1-B scope: Gate 1–5 designs

Documentation only. Earlier rows and updates are not rewritten and no ID changes. Canonical record: [remaining-scope design](NOV-PUBLIC-LEGAL-01-s1b-remaining-scope-design-2026-12-31.md).

The owner approved (`OWNER_APPROVED`) the consolidated designs of `S1B-LEDGER-PLAN-01` with `FIX-01`, `S1B-TIME-PLAN-01`, `S1B-PREPARED-BASELINE-PLAN-01`, `S1B-RUNTIME-WIRING-PLAN-01` and `S1B-REHEARSAL-MECHANISM-PLAN-01`, which were independently reviewed (`REVIEWER_REPORTED`). Gates 1–5 are **DESIGN ACCEPTED**, not implemented and not closed; Gates 6–10 are open and unauthorized. These are technical designs: they are **not** DR items and they resolve none. The plan-local numbers (Gate 4 `D1–D10`, Gate 5 `G5-01…G5-12`) are separate from DR-01…DR-18 and from the B1b-R D1–D10 of §13.

| ID | Clarification | Status |
|---|---|---|
| DR-08 | The designs define how exact public bytes would be approved, recorded and pinned. No approval authority, approved revision, approval reference, effective date, retention term or master-document handling rule for legal purposes is established | **OPEN** |
| DR-09 | No new evidence about earlier acceptances. Historical acceptance reconstruction is not addressed | **Unresolved requirements OPEN** |
| DR-11 / DR-17 | Not addressed; ORG-RKN-01 is unchanged by this record | **OPEN** |

T01 and T05 stay operationally open; T10 is not operationally complete. Retention decisions are not affected. B1c, B2-P and S2–S9 are not authorized; B2-A stays **PROPOSED, not authorized**. Production **NOT DEPLOYED / NO-GO**.

## 18. Update 2027-01-02 — S1-B ledger and trusted-time preparation closure

Documentation only. Earlier rows and updates are not rewritten and no ID changes. The preparation for Gates 1 and 2 is implemented and pushed at `c84e66d5`, independently accepted (`REVIEWER_REPORTED`). Record: [ledger/time preparation closure](NOV-PUBLIC-LEGAL-01-s1b-ledger-time-prep-closure-2027-01-02.md).

The owner approved (`OWNER_APPROVED`) technical decisions D1–D9 ([closure §3.1](NOV-PUBLIC-LEGAL-01-s1b-ledger-time-prep-closure-2027-01-02.md)), the nine-file application scope and option A for the boundary test ([closure §5.2](NOV-PUBLIC-LEGAL-01-s1b-ledger-time-prep-closure-2027-01-02.md)). These are technical decisions: they are **not** DR items and they resolve none. D1–D9 are numbered separately from DR-01…DR-18, from B1b-R D1–D10 and from the Gate 4 D1–D10.

| ID | Clarification | Status |
|---|---|---|
| DR-08 | The ledger check defines how approvals, decisions, pins and publications would be recorded and checked. No real record exists, and no approval authority, approved revision, approval reference, effective date, retention term or master-document handling rule for legal purposes is established | **OPEN** |
| DR-09 | No new evidence about earlier acceptances. Historical acceptance reconstruction is not addressed | **Unresolved requirements OPEN** |
| DR-11 / DR-17 | Not addressed; ORG-RKN-01 is unchanged by this record | **OPEN** |

T01 and T05 have a prepared verification mechanism and procedure and **stay operationally open**; T10 stays operationally incomplete. Retention decisions are not affected. B1c, B2-P and S2–S9 are not authorized; B2-A stays **PROPOSED, not authorized**. Production **NOT DEPLOYED / NO-GO**.
