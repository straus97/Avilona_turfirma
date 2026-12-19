# ORG-RKN-01 — Organizational progress checkpoint (2026-12-20)

**Documentation only.** This records organizational progress reported after the [2026-12-08 checkpoint](ORG-RKN-01-progress-checkpoint-2026-12-08.md), which is kept unchanged as the historical record. Status of every stage, gate and risk stays authoritative in [`roadmap.md`](roadmap.md). Nothing here is a legal opinion, legal approval or compliance closure.

## 1. Evidence basis

| Label | Applies to | Meaning |
|---|---|---|
| `OWNER_PROVIDED` | §2 | The owner's report |
| `CHAT_REVIEWED_SIGNED_ORDER_SCAN` | §3 | ChatGPT visually reviewed a one-page scan of a signed order. It evidences what the scan shows, not the authenticity of the signature, the actual signing date or compliance |

The documentation author did not see the scan, the notification, the portal or the registry, and verified none of these facts independently. The scan and other private documents are **not** stored in Git.

## 2. Notification (`OWNER_PROVIDED`)

- The owner reports that the Roskomnadzor notification **has been sent**. The report does not state the channel, the date, or whether it refers to the signed paper original.
- **Delivery, acceptance and the registry update have not been independently verified.**

## 3. Appointment order (`CHAT_REVIEWED_SIGNED_ORDER_SCAN`)

| Item | Observed |
|---|---|
| Document | Order No. 03 dated 2026-12-17, one page |
| Content | Assigns responsibility for organizing personal data processing to the general director of LLC Avilona |
| Signature and seal | A handwritten signature and a company seal are visible |
| Effect clause | The order states that it takes effect upon signing |
| Actual signing date | **Not independently verified** |
| Signature authenticity | **Not independently verified** |
| Reviewed scan SHA-256 | `4f91a30d51c7d287a559829b8fb1befea55cdcee31eb17f15a0194be41cce922` |

**No retroactive effect is claimed.** The order date does not show that an appointment existed before it, including when the amendment notification was transmitted (reported on 2026-12-08). No legal compliance is concluded from the scan.

## 4. Change against 2026-12-08

| Subject | 2026-12-08 | Now |
|---|---|---|
| Notification | Electronic transmission reported; dispatch pending | Owner reports it sent; delivery, acceptance and registry update unverified |
| Appointment order | Draft prepared; formal appointment not confirmed | Signed order scan reviewed (§3); signing date and authenticity unverified |
| NF-04 (responsible person) | Named in the notification; no confirmed appointment | General director, per the reviewed order scan |
| NF-05 / FQ-10 (order exists) | `UNVERIFIED` | A signed scan of Order No. 03 was reviewed; original not examined |
| Prerequisite P-3 (appointment documents) | Draft only | Signed order scan reviewed; acceptance as closing evidence is not decided here |

## 5. Current status and remaining questions

| Item | Status |
|---|---|
| ORG-RKN-01 | **OPEN / IN PROGRESS** |
| RKN-02 (registry still to be verified) | **OPEN** |
| R-LG3 | **OPEN** |
| DR-17 | **OPEN** — evidence recorded; closure is not decided by this record |

Still unresolved:

1. Delivery and acceptance of the notification, and the content of the registry entry afterwards.
2. Actual signing date and authenticity of Order No. 03; examination of the original.
3. Whether the notification's declarations need correction, including in light of the order date.
4. Physical locations of the U-ON.Travel primary and duplicate servers and the data-processing arrangement.
5. Physical location of the accounting database and whether it must be listed.
6. SKZI classes and serial numbers.
7. Whether the declared absence of cross-border transfer holds for all processing.
8. Internal privacy governance documentation (processing rules, destruction procedure — P-4, P-5); counsel review (P-8).
9. Primary-source verification of the statutory timing for notifying changes.

## 6. Unchanged project gates

This checkpoint authorizes no implementation. Project gates are as recorded in the [B1a closure](NOV-PUBLIC-LEGAL-01-b1a-closure-2026-12-19.md) §2 and §10. Production **NOT DEPLOYED / NO-GO**.
