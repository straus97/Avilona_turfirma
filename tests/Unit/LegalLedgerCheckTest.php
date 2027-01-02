<?php

namespace Tests\Unit;

use App\Services\Legal\LegalRegistry;
use LegalLedgerCheck;
use LegalLedgerException;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/scripts/release/legal-ledger-check.php';

/**
 * NOV-PUBLIC-LEGAL-01 S1-B / Gate 1: publication ledger consistency (scripts/release/legal-ledger-check.php).
 * Pure PHPUnit, no application boot, no files except the source-boundary reads. Every record, artifact,
 * registry, package, report and date is synthetic and built in memory by SyntheticLegalLedger below.
 */
class LegalLedgerCheckTest extends TestCase
{
    private const FIRST = SyntheticLegalLedger::FIRST_DAY;
    private const LATER = SyntheticLegalLedger::UPDATE_DAY;

    // ------------------------------------------------------------------------------------- accepted chains

    public function test_a_complete_first_activation_chain_is_consistent(): void
    {
        $ledger = new SyntheticLegalLedger();
        $ids = $ledger->published();

        $result = $ledger->check();

        $this->assertSame($ledger->count(), $result['records']);
        $states = $result['recorded_states'];
        $this->assertSame([[
            'sequence' => $ledger->sequence($ids['candidate']), 'kind' => 'FIRST_ACTIVATION',
            'recorded_state' => 'PUBLISHED', 'superseded' => false, 'suspended' => false,
            'recorded_authorization' => ['sequences' => [$ledger->sequence($ids['authorization'])],
                'applicable_by_records' => false,
                'not_applicable_because' => ['attempt_recorded', 'baseline_not_current']],
        ]], $states['candidates']);
        $this->assertSame($ledger->sequence($ids['publication']), $states['published_baseline_sequence']);
        $this->assertSame([], $states['suspended_sequences']);
        $this->assertFalse($states['unresolved_attempt']);
        $this->assertFalse($states['disputed_baseline']);
        $this->assertFalse($states['new_candidates_blocked']);
    }

    public function test_recorded_states_follow_the_linked_records(): void
    {
        $ledger = new SyntheticLegalLedger();
        $base = $ledger->baseline();
        $state = static fn (): string => $ledger->check()['recorded_states']['candidates'][0]['recorded_state'];

        $candidate = $ledger->candidate('FIRST_ACTIVATION', $base['activePin'], $base['baseline']);
        $this->assertSame('CANDIDATE', $state());
        $package = $ledger->package($candidate);
        $this->assertSame('VERIFIED', $state());
        $acceptance = $ledger->acceptance($package);
        $this->assertSame('ACCEPTED', $state());
        $authorization = $ledger->authorization($acceptance);
        $this->assertSame('AUTHORIZED', $state());
        $attempt = $ledger->attempt($authorization);
        $this->assertSame('UNCERTAIN', $state(), 'an attempt without an established outcome is uncertain');
        $this->assertTrue($ledger->check()['recorded_states']['new_candidates_blocked']);
        $ledger->publication($attempt);
        $this->assertSame('PUBLISHED', $state());
    }

    public function test_updates_and_rebuilds_use_the_last_accepted_publication(): void
    {
        $ledger = new SyntheticLegalLedger();
        $first = $ledger->published();

        $pin = $ledger->updatedPin();
        $update = $ledger->publish('UPDATE', $pin, $first['publication']);
        $rebuildPin = $ledger->pin('ACTIVE', SyntheticLegalLedger::commit('rebuild'));
        $rebuild = $ledger->publish('REBUILD', $rebuildPin, $update['publication'], SyntheticLegalLedger::commit('rebuild'));

        $states = $ledger->check()['recorded_states'];
        $this->assertSame(['PUBLISHED', 'PUBLISHED', 'PUBLISHED'], array_column($states['candidates'], 'recorded_state'));
        $this->assertSame(['FIRST_ACTIVATION', 'UPDATE', 'REBUILD'], array_column($states['candidates'], 'kind'));
        $this->assertSame($ledger->sequence($rebuild['publication']), $states['published_baseline_sequence']);

        // The next candidate must use the accepted rebuild publication, not an earlier one.
        $stale = clone $ledger;
        $stale->candidate('REBUILD', $rebuildPin, $update['publication'], SyntheticLegalLedger::commit('rebuild'));
        $this->assertRejected('ledger_baseline_not_current', $stale);
    }

    public function test_recorded_date_is_metadata_and_a_rebuild_authorization_has_no_expiry(): void
    {
        $ledger = new SyntheticLegalLedger();
        $first = $ledger->published();
        $commit = SyntheticLegalLedger::commit('rebuild');
        $pin = $ledger->pin('ACTIVE', $commit);
        // D8: the authorization date of a rebuild is the date of that decision, whenever it is taken.
        $ledger->publish('REBUILD', $pin, $first['publication'], $commit, '2031-07-01');
        $ledger->each(static function (array &$record): void {
            $record['recorded_date'] = '2040-12-31';
        });

        $this->assertSame($ledger->count(), $ledger->check()['records']);
    }

    public function test_a_real_domain_chain_is_consistent_and_owner_recorded(): void
    {
        $ledger = new SyntheticLegalLedger('REAL');
        $ledger->published();
        $this->assertSame($ledger->count(), $ledger->check()['records']);

        $other = clone $ledger;
        $other->records[0]['recorded_by_role'] = 'producer';
        $this->assertRejected('ledger_recorded_by_role', $other, 'REAL records are recorded by the owner');
    }

    public function test_reports_of_the_real_offline_verifier_are_accepted(): void
    {
        require_once dirname(__DIR__, 2) . '/scripts/release/verify-legal-candidate.php';
        $ledger = new SyntheticLegalLedger();
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'avilona-ledger-' . bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($dir, 0700));
        try {
            $ledger->useVerifier($dir);
            $first = $ledger->published();
            $update = $ledger->publish('UPDATE', $ledger->updatedPin(), $first['publication']);
            $commit = SyntheticLegalLedger::commit('rebuild');
            $ledger->publish('REBUILD', $ledger->pin('ACTIVE', $commit), $update['publication'], $commit);

            $result = $ledger->check();
        } finally {
            foreach (glob($dir . DIRECTORY_SEPARATOR . '*.tar') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }

        $this->assertSame(['PUBLISHED', 'PUBLISHED', 'PUBLISHED'],
            array_column($result['recorded_states']['candidates'], 'recorded_state'));
        // The build output form the ledger reads is the one the committed builder prints.
        $builder = (string) file_get_contents(dirname(__DIR__, 2) . '/scripts/release/build-public-package.php');
        $this->assertStringContainsString('printf("OK commit=%s files=%d bytes=%d sha256=%s %s\n%s\n"', $builder);
        $this->assertStringContainsString('"legal_archive=ACTIVE legal_registry_sha256=$registrySha256"', $builder);
        $this->assertStringContainsString('"legal_archive ACTIVE\nlegal_registry_sha256 $registrySha256\n"', $builder);
    }

    // ------------------------------------------------------------------------------------- bytes and envelope

    public function test_records_and_the_anchor_must_be_canonical_ascii_json(): void
    {
        $ledger = new SyntheticLegalLedger();
        $ledger->approve('user-agreement');
        $name = array_key_first($ledger->recordFiles());
        $valid = $ledger->recordFiles()[$name];

        $cases = [
            'CRLF' => ['ledger_record_encoding', str_replace("\n", "\r\n", $valid)],
            'BOM' => ['ledger_record_encoding', "\xEF\xBB\xBF" . $valid],
            'no final LF' => ['ledger_record_encoding', substr($valid, 0, -1)],
            'two final LF' => ['ledger_record_encoding', $valid . "\n"],
            'non-ASCII' => ['ledger_record_encoding', str_replace('synthetic-source', "synthetic-\u{00E9}", $valid)],
            'tab' => ['ledger_record_encoding', str_replace('    "sequence"', "\t\"sequence\"", $valid)],
            'empty' => ['ledger_record_size', ''],
            'oversized' => ['ledger_record_size', str_repeat(' ', LegalLedgerCheck::MAX_RECORD_BYTES) . "\n"],
            'malformed' => ['ledger_record_json', "{\n"],
            'scalar' => ['ledger_record_noncanonical', "1\n"],
            'compact' => ['ledger_record_noncanonical', json_encode(json_decode($valid, true), JSON_UNESCAPED_SLASHES) . "\n"],
            'duplicate key' => ['ledger_record_noncanonical',
                str_replace("    \"sequence\": 1,\n", "    \"sequence\": 1,\n    \"sequence\": 1,\n", $valid)],
            'escaped duplicate' => ['ledger_record_noncanonical',
                str_replace("    \"sequence\": 1,\n", "    \"sequen\\u0063e\": 1,\n    \"sequence\": 1,\n", $valid)],
            'float' => ['ledger_record_noncanonical', str_replace('"sequence": 1,', '"sequence": 1.0,', $valid)],
        ];
        foreach ($cases as $label => [$reason, $bytes]) {
            $this->assertFailure($reason, fn () => $this->runCheck($ledger, [$name => $bytes]), $label);
        }

        $anchor = $ledger->anchor();
        foreach ([
            'ledger_anchor_encoding' => str_replace("\n", "\r\n", $anchor),
            'ledger_anchor_noncanonical' => str_replace('    ', '  ', $anchor),
            'ledger_anchor_size' => str_repeat('x', LegalLedgerCheck::MAX_ANCHOR_BYTES + 1),
        ] as $reason => $bytes) {
            $this->assertFailure($reason, fn () => $this->runCheck($ledger, null, $bytes), $reason);
        }
    }

    public function test_envelope_fields_types_ids_and_roles_are_strict(): void
    {
        $ledger = new SyntheticLegalLedger();
        $ledger->approve('user-agreement');

        $cases = [
            'unexpected field' => ['ledger_record_fields', fn (array &$r) => $r['note'] = 'x'],
            'missing field' => ['ledger_record_fields', function (array &$r): void {
                unset($r['recorded_date']);
            }],
            'field order' => ['ledger_record_fields', function (array &$r): void {
                $r = ['sequence' => $r['sequence']] + $r;
            }],
            'sequence as string' => ['ledger_record_name_mismatch', fn (array &$r) => $r['sequence'] = '1'],
            'type differs from the name' => ['ledger_record_name_mismatch', fn (array &$r) => $r['record_type'] = 'CANDIDATE'],
            'other domain' => ['ledger_domain_mismatch', fn (array &$r) => $r['domain'] = 'REAL'],
            'id with a space' => ['ledger_record_id', fn (array &$r) => $r['record_id'] = 'SYN 1'],
            'id too long' => ['ledger_record_id', fn (array &$r) => $r['record_id'] = 'SYN-' . str_repeat('A', 125)],
            'id as number' => ['ledger_record_id', fn (array &$r) => $r['record_id'] = 7],
            'real-looking id in a synthetic chain' => ['ledger_record_id_domain', fn (array &$r) => $r['record_id'] = 'APR-1'],
            'date' => ['ledger_recorded_date', fn (array &$r) => $r['recorded_date'] = '2027-02-30'],
            'recorded role' => ['ledger_role', fn (array &$r) => $r['recorded_by_role'] = 'Ivan'],
            'links as text' => ['ledger_field_type', fn (array &$r) => $r['links'] = 'none'],
            'evidence as map' => ['ledger_field_type', fn (array &$r) => $r['evidence'] = ['a' => 'b']],
            'provenance field' => ['ledger_provenance_fields', function (array &$r): void {
                unset($r['provenance']['method']);
            }],
            'empty method' => ['ledger_provenance_value', fn (array &$r) => $r['provenance']['method'] = ''],
            'control character' => ['ledger_provenance_value', fn (array &$r) => $r['provenance']['origin'] = "a\x01b"],
            'derivation role' => ['ledger_role', fn (array &$r) => $r['provenance']['derived_by_role'] = 'someone'],
            'accepting role' => ['ledger_acceptance_role', fn (array &$r) => $r['provenance']['accepted_by_role'] = null],
            'producer approves' => ['ledger_acceptance_role', fn (array &$r) => $r['provenance']['accepted_by_role'] = 'producer'],
        ];
        foreach ($cases as $label => [$reason, $mutate]) {
            $changed = clone $ledger;
            $mutate($changed->records[0]);
            $name = '0001-ARTIFACT_APPROVAL.json';
            $this->assertFailure($reason, fn () => $this->runCheck($changed, [$name => $changed->encodeRecord(0)]), $label);
        }

        $this->assertFailure('ledger_domain', fn () => $this->runCheck($ledger, null, null, null, 'real'));
        $this->assertFailure('ledger_head_format', fn () => $this->runCheck($ledger, null, null, 'ABC'));
    }

    public function test_record_ids_are_unique_ignoring_case(): void
    {
        $ledger = new SyntheticLegalLedger();
        $first = $ledger->approve('user-agreement');
        $ledger->approve('travel-memo-general');
        $ledger->records[1]['record_id'] = 'SYN-' . strtolower(substr($first, 4));

        $this->assertRejected('ledger_record_id_duplicate', $ledger);
    }

    // ------------------------------------------------------------------------------------- chain and anchor

    public function test_gaps_duplicates_tampering_truncation_and_unanchored_records_are_rejected(): void
    {
        $ledger = new SyntheticLegalLedger();
        $ledger->published();
        $files = $ledger->recordFiles();
        $names = array_keys($files);
        $anchor = $ledger->anchor();
        $head = $ledger->head();
        $last = end($names);

        $this->assertFailure('ledger_chain_empty', fn () => $this->runCheck($ledger, []));
        $gap = $files;
        unset($gap[$names[3]]);
        $this->assertFailure('ledger_sequence_gap', fn () => $this->runCheck($ledger, $gap), 'gap');
        $duplicate = $files + ['0002-ABANDONMENT.json' => $files[$names[1]]];
        $this->assertFailure('ledger_sequence_duplicate', fn () => $this->runCheck($ledger, $duplicate), 'duplicate');
        $this->assertFailure('ledger_file_name', fn () => $this->runCheck($ledger, $files + ['notes.txt' => "x\n"]));
        $this->assertFailure('ledger_file_name', fn () => $this->runCheck($ledger, $files + ['0099-OTHER.json' => "x\n"]));

        $tampered = $files;
        $tampered[$names[0]] = str_replace('synthetic-source', 'synthetic-forged', $tampered[$names[0]]);
        $this->assertFailure('ledger_chain_broken', fn () => $this->runCheck($ledger, $tampered), 'tampering');
        $genesis = $files;
        $genesis[$names[0]] = str_replace(LegalLedgerCheck::GENESIS, str_repeat('1', 64), $genesis[$names[0]]);
        $this->assertFailure('ledger_chain_broken', fn () => $this->runCheck($ledger, $genesis), 'genesis');

        $tail = $files;
        $tail[$last] = str_replace('synthetic-source', 'synthetic-forged', $tail[$last]);
        $this->assertFailure('ledger_anchor_head', fn () => $this->runCheck($ledger, $tail), 'last record changed');

        $truncated = $files;
        unset($truncated[$last]);
        $this->assertFailure('ledger_anchor_sequence', fn () => $this->runCheck($ledger, $truncated), 'truncation');

        $extended = clone $ledger;
        $extended->abandon($extended->candidate('REBUILD', $extended->pin('ACTIVE'), $extended->lastOf('PUBLICATION')));
        $this->assertFailure('ledger_anchor_sequence',
            fn () => $this->runCheck($extended, null, $anchor, $head), 'unanchored extra records');

        foreach ([
            'ledger_anchor_fields' => "{\n    \"domain\": \"SYNTHETIC\"\n}\n",
            'ledger_anchor_domain' => str_replace('"SYNTHETIC"', '"REAL"', $anchor),
            'ledger_anchor_record' => preg_replace('/"record_id": "[^"]+"/', '"record_id": "SYN-OTHER"', $anchor),
            'ledger_anchor_head' => str_replace($head, str_repeat('0', 64), $anchor),
        ] as $reason => $bytes) {
            $this->assertFailure($reason, fn () => $this->runCheck($ledger, null, $bytes), $reason);
        }
        $this->assertFailure('ledger_head_mismatch', fn () => $this->runCheck($ledger, null, null, str_repeat('f', 64)));
    }

    public function test_a_rollback_of_chain_and_anchor_fails_against_the_retained_head(): void
    {
        $ledger = new SyntheticLegalLedger();
        $ids = $ledger->published();
        $retained = $ledger->head();

        $rolledBack = clone $ledger;
        array_pop($rolledBack->records);
        unset($rolledBack->files['live-' . $ledger->sequence($ids['publication']) . '.txt']);

        // Chain and anchor agree with each other; only the separately retained head does not.
        $this->assertSame($rolledBack->count(), $this->runCheck($rolledBack)['records']);
        $this->assertFailure('ledger_head_mismatch', fn () => $this->runCheck($rolledBack, null, null, $retained));
    }

    // ------------------------------------------------------------------------------------- links

    public function test_links_use_the_closed_relations_and_point_to_earlier_records_of_the_right_type(): void
    {
        $ledger = new SyntheticLegalLedger();
        $policy = $ledger->approve('personal-data-policy');
        $agreement = $ledger->approve('user-agreement');
        $decision = $ledger->activate('personal-data-policy');
        $index = $ledger->sequence($decision) - 1;
        $later = $ledger->approve('travel-memo-general');
        $link = static fn (string $relation, string $id): array => ['relation' => $relation, 'record_id' => $id];

        $cases = [
            'unknown relation' => ['ledger_relation_unknown', [$link('approves', $policy)]],
            'relation of another type' => ['ledger_relation_not_permitted', [$link('candidate', $policy)]],
            'extra field' => ['ledger_link_fields', [$link('subject_artifact', $policy) + ['note' => 'x']]],
            'unknown record' => ['ledger_link_unknown', [$link('subject_artifact', 'SYN-NOWHERE')]],
            'forward' => ['ledger_link_forward', [$link('subject_artifact', $later)]],
            'itself' => ['ledger_link_forward', [$link('subject_artifact', $decision)]],
            'cross domain' => ['ledger_link_cross_domain', [$link('subject_artifact', 'APR-0001')]],
            'duplicate' => ['ledger_link_duplicate', [$link('subject_artifact', $policy), $link('subject_artifact', $policy)]],
            'two subjects' => ['ledger_link_excess', [$link('subject_artifact', $policy), $link('subject_artifact', $agreement)]],
            'none' => ['ledger_link_missing', []],
            'another artifact' => ['ledger_decision_artifact', [$link('subject_artifact', $agreement)]],
        ];
        foreach ($cases as $label => [$reason, $links]) {
            $changed = clone $ledger;
            $changed->records[$index]['links'] = $links;
            $this->assertRejected($reason, $changed, $label);
        }

        $type = clone $ledger;
        $type->activate('user-agreement');
        $type->records[$type->count() - 1]['links'] = [$link('subject_artifact', $decision)];
        $this->assertRejected('ledger_link_type', $type, 'a decision is not an artifact');
    }

    // ------------------------------------------------------------------------------------- evidence

    public function test_every_listed_evidence_file_must_be_supplied_exactly(): void
    {
        $ledger = new SyntheticLegalLedger();
        $ledger->published();
        $name = $ledger->records[0]['evidence'][0]['file'];

        $missing = clone $ledger;
        unset($missing->files[$name]);
        $this->assertRejected('ledger_evidence_missing', $missing);

        $changed = clone $ledger;
        $changed->files[$name] .= 'x';
        $this->assertRejected('ledger_evidence_mismatch', $changed, 'size and hash');

        $sameSize = clone $ledger;
        $sameSize->files[$name][0] = 'X';
        $this->assertRejected('ledger_evidence_mismatch', $sameSize, 'hash');

        $extra = clone $ledger;
        $extra->files['unreferenced.txt'] = "x\n";
        $this->assertRejected('ledger_evidence_unreferenced', $extra);

        $cases = [
            'duplicate entry' => ['ledger_evidence_duplicate', fn (array &$e) => $e[] = $e[0]],
            'no evidence' => ['ledger_evidence_required', fn (array &$e) => $e = []],
            'path as name' => ['ledger_evidence_fields', fn (array &$e) => $e[0]['file'] = '../x'],
            'device name' => ['ledger_evidence_fields', fn (array &$e) => $e[0]['file'] = 'NUL.txt'],
            'size as text' => ['ledger_evidence_fields', fn (array &$e) => $e[0]['bytes'] = '10'],
        ];
        foreach ($cases as $label => [$reason, $mutate]) {
            $changed = clone $ledger;
            $mutate($changed->records[0]['evidence']);
            $this->assertRejected($reason, $changed, $label);
        }

        // Bytes that had to be read are missing even though the identity matches.
        $descriptors = $ledger->descriptors();
        $pinName = null;
        foreach (array_keys($descriptors) as $candidate) {
            if (str_starts_with($candidate, 'registry-')) {
                $pinName = $candidate;
                break;
            }
        }
        $descriptors[$pinName]['content'] = null;
        $this->assertFailure('ledger_evidence_content',
            fn () => $this->runCheck($ledger, null, null, null, null, $descriptors));
    }

    // ------------------------------------------------------------------------------------- artifacts and pins

    public function test_artifact_identity_is_the_exact_public_bytes_and_never_the_source_master(): void
    {
        $ledger = new SyntheticLegalLedger();
        $ledger->approve('user-agreement');
        $name = $ledger->records[0]['evidence'][0]['file'];
        $public = $ledger->files[$name];
        $master = 'synthetic private master';

        $withMaster = clone $ledger;
        $withMaster->records[0]['identity'] = self::withSourceMaster($withMaster->records[0]['identity'],
            ['reference' => 'SYN-MASTER-1', 'sha256' => hash('sha256', $master)]);
        $this->assertSame(1, $withMaster->check()['records'], 'the master bytes are never required');

        $substituted = clone $withMaster;
        $substituted->files = ['master.bin' => $master];
        $substituted->records[0]['evidence'] = [SyntheticLegalLedger::entry('master.bin', $master)];
        $this->assertRejected('ledger_artifact_evidence_missing', $substituted, 'a master is no substitute');

        $cases = [
            'no public artifact' => ['ledger_identity_fields', function (array &$i): void {
                unset($i['public_artifact']);
            }],
            'content type' => ['ledger_artifact_identity', fn (array &$i) => $i['public_artifact']['content_type'] = 'text/html'],
            'other hash' => ['ledger_artifact_evidence_missing',
                fn (array &$i) => $i['public_artifact']['sha256'] = hash('sha256', 'other')],
            'other size' => ['ledger_artifact_evidence_missing',
                fn (array &$i) => $i['public_artifact']['bytes'] = strlen($public) + 1],
            'unknown document' => ['ledger_artifact_document', fn (array &$i) => $i['document_key'] = 'privacy'],
            'version id' => ['ledger_artifact_document', fn (array &$i) => $i['version_id'] = 'v1'],
            'PDF with a link' => ['ledger_artifact_links', fn (array &$i) => $i['links'] = [
                ['placeholder' => 'POLICY', 'document_key' => 'personal-data-policy', 'version_id' => 'rev-0001']]],
        ];
        foreach ($cases as $label => [$reason, $mutate]) {
            $changed = clone $ledger;
            $mutate($changed->records[0]['identity']);
            $this->assertRejected($reason, $changed, $label);
        }

        $twice = clone $ledger;
        $twice->approve('user-agreement');
        $this->assertRejected('ledger_artifact_duplicate', $twice);

        $consent = new SyntheticLegalLedger();
        $consent->approve('personal-data-policy');
        $consent->approve('inquiry-consent-text');
        $consent->records[1]['links'] = [];
        $this->assertRejected('ledger_artifact_link_unapproved', $consent, 'the linked target needs its approval');
    }

    public function test_a_pin_needs_every_record_it_cites_to_exist_before_it(): void
    {
        $ledger = new SyntheticLegalLedger();
        $base = $ledger->baseline();
        $index = $ledger->sequence($base['activePin']) - 1;
        $constituents = $ledger->records[$index]['links'];
        $this->assertSame($ledger->count(), $ledger->check()['records']);

        $without = static function (string $type) use ($ledger, $index, $constituents): SyntheticLegalLedger {
            $changed = clone $ledger;
            foreach ($constituents as $i => $link) {
                if (str_contains($link['record_id'], $type)) {
                    array_splice($changed->records[$index]['links'], $i, 1);

                    return $changed;
                }
            }
            throw new \LogicException("no $type constituent");
        };
        $this->assertRejected('ledger_registry_unapproved_artifact', $without('ARTIFACT_APPROVAL'));
        $this->assertRejected('ledger_registry_unrecorded_activation', $without('ACTIVATION_DECISION'));

        $date = clone $ledger;
        $decision = $date->sequence($date->lastOf('ACTIVATION_DECISION')) - 1;
        $date->records[$decision]['identity']['effective_from'] = self::LATER;
        $this->assertRejected('ledger_registry_activation_mismatch', $date, 'decision and registry disagree');

        $extra = clone $ledger;
        $spare = $extra->activate('user-agreement', 'rev-0001', self::LATER, false);
        $pin = $extra->pin('ACTIVE');
        $extra->records[$extra->sequence($pin) - 1]['links'][] = ['relation' => 'constituent', 'record_id' => $spare];
        $this->assertRejected('ledger_registry_extra_constituent', $extra);

        $cases = [
            'state says PREPARED' => ['registry_not_prepared', fn (array &$r) => $r['identity']['state'] = 'PREPARED'],
            'registry hash' => ['ledger_registry_evidence_missing',
                fn (array &$r) => $r['identity']['registry_sha256'] = hash('sha256', 'other')],
            'registry size' => ['ledger_registry_evidence_missing', fn (array &$r) => $r['identity']['registry_bytes']++],
            'commit' => ['ledger_pin_identity', fn (array &$r) => $r['identity']['commit'] = 'HEAD'],
            'no review evidence' => ['ledger_review_evidence_missing',
                fn (array &$r) => $r['evidence'] = [$r['evidence'][0]]],
            'nothing compared' => ['ledger_comparison_missing', fn (array &$r) => $r['provenance']['compared_with'] = null],
            'self acceptance' => ['ledger_self_acceptance',
                fn (array &$r) => $r['provenance']['derived_by_role'] = 'independent-reviewer'],
            'owner accepts the pin alone' => ['ledger_acceptance_role',
                fn (array &$r) => $r['provenance']['accepted_by_role'] = 'owner'],
        ];
        foreach ($cases as $label => [$reason, $mutate]) {
            $changed = clone $ledger;
            $mutate($changed->records[$index]);
            if ($label === 'no review evidence') {
                unset($changed->files['review-' . ($index + 1) . '.txt']);
            }
            $this->assertRejected($reason, $changed, $label);
        }

        $active = clone $ledger;
        $prepared = $active->sequence($base['preparedPin']) - 1;
        $active->records[$prepared]['identity']['state'] = 'ACTIVE';
        $this->assertRejected('registry_activation', $active, 'a prepared registry is not active');
    }

    public function test_restrictions_in_a_registry_need_a_recorded_decision(): void
    {
        $ledger = new SyntheticLegalLedger();
        $first = $ledger->published();
        $ledger->updatedPin();
        $restriction = $ledger->restrict('personal-data-policy', 'rev-0001');
        $commit = SyntheticLegalLedger::commit('restricted');
        $pin = $ledger->pin('ACTIVE', $commit);
        $ledger->publish('UPDATE', $pin, $first['publication'], $commit);
        $this->assertSame($ledger->count(), $ledger->check()['records']);

        $changed = clone $ledger;
        $index = $changed->sequence($pin) - 1;
        $changed->records[$index]['links'] = array_values(array_filter($changed->records[$index]['links'],
            static fn (array $l): bool => $l['record_id'] !== $restriction));
        $this->assertRejected('ledger_registry_unrecorded_restriction', $changed);
    }

    // ------------------------------------------------------------------------------------- record kinds

    public function test_candidate_kind_pin_state_and_baseline_must_match(): void
    {
        $ledger = new SyntheticLegalLedger();
        $base = $ledger->baseline();

        $prepared = clone $ledger;
        $prepared->candidate('FIRST_ACTIVATION', $base['preparedPin'], $base['baseline']);
        $this->assertRejected('ledger_pin_state', $prepared, 'a PREPARED pin authorizes nothing ACTIVE');

        $baselinePin = clone $ledger;
        $first = $baselinePin->records[$baselinePin->sequence($base['baseline']) - 1];
        $baselinePin->add('PREPARED_BASELINE', $first['identity'],
            [['relation' => 'registry_pin', 'record_id' => $base['activePin']]], $first['evidence']);
        $this->assertRejected('ledger_pin_state', $baselinePin, 'a prepared baseline uses the PREPARED pin');

        $commit = clone $ledger;
        $commit->candidate('FIRST_ACTIVATION', $base['activePin'], $base['baseline'], SyntheticLegalLedger::commit('other'));
        $this->assertRejected('ledger_pin_commit', $commit);

        $update = clone $ledger;
        $update->candidate('UPDATE', $base['activePin'], $base['baseline']);
        $this->assertRejected('ledger_baseline_kind', $update, 'an update needs a publication');

        $rebuild = clone $ledger;
        $candidate = $rebuild->candidate('FIRST_ACTIVATION', $base['activePin'], $base['baseline']);
        $rebuild->records[$rebuild->sequence($candidate) - 1]['identity']['kind'] = 'REBUILD';
        $this->assertRejected('ledger_identity_fields', $rebuild, 'a rebuild carries no publication date');

        $ledger->publish('FIRST_ACTIVATION', $base['activePin'], $base['baseline']);
        $publication = $ledger->lastOf('PUBLICATION');

        $again = clone $ledger;
        $again->candidate('FIRST_ACTIVATION', $base['activePin'], $base['baseline']);
        $this->assertRejected('ledger_first_activation_after_publication', $again);

        $unchanged = clone $ledger;
        $unchanged->candidate('UPDATE', $base['activePin'], $publication);
        $this->assertRejected('ledger_update_registry_unchanged', $unchanged);

        $changedRegistry = clone $ledger;
        $changedRegistry->candidate('REBUILD', $changedRegistry->updatedPin(), $publication);
        $this->assertRejected('ledger_rebuild_registry_changed', $changedRegistry);

        $preparedBaseline = clone $ledger;
        $preparedBaseline->candidate('UPDATE', $preparedBaseline->updatedPin(), $base['baseline']);
        $this->assertRejected('ledger_baseline_kind', $preparedBaseline);
    }

    public function test_a_prepared_baseline_binds_its_tar_and_prepared_report(): void
    {
        $ledger = new SyntheticLegalLedger();
        $base = $ledger->baseline();
        $index = $ledger->sequence($base['baseline']) - 1;

        foreach ([
            'tar hash' => ['ledger_tar_evidence_missing', fn (array &$r) => $r['identity']['tar_sha256'] = hash('sha256', 'x')],
            'commit differs from its pin' => ['ledger_pin_commit',
                fn (array &$r) => $r['identity']['commit'] = SyntheticLegalLedger::commit('other')],
            'no report' => ['ledger_report_missing',
                fn (array &$r) => $r['identity']['verifier_report_sha256'] = hash('sha256', 'x')],
            'producer' => ['ledger_baseline_identity', fn (array &$r) => $r['identity']['producer']['blob_id'] = 'x'],
            'not owner accepted' => ['ledger_recorded_by_role', fn (array &$r) => $r['recorded_by_role'] = 'producer'],
        ] as $label => [$reason, $mutate]) {
            $changed = clone $ledger;
            $mutate($changed->records[$index]);
            $this->assertRejected($reason, $changed, $label);
        }
    }

    public function test_a_package_verification_binds_the_candidate_the_package_and_successful_evidence(): void
    {
        $ledger = new SyntheticLegalLedger();
        $base = $ledger->baseline();
        $package = $ledger->package($ledger->candidate('FIRST_ACTIVATION', $base['activePin'], $base['baseline']));
        $sequence = $ledger->sequence($package);
        $this->assertSame($ledger->count(), $ledger->check()['records']);

        $identity = [
            'gzip does not expand to the TAR' => ['ledger_gzip_tar_mismatch',
                fn (array &$i) => $i['tar_sha256'] = hash('sha256', 'x')],
            'TAR size' => ['ledger_gzip_tar_mismatch', fn (array &$i) => $i['tar_bytes']++],
            'gzip identity' => ['ledger_gzip_evidence_missing', fn (array &$i) => $i['gzip_bytes']++],
            'prefix' => ['ledger_package_identity', fn (array &$i) => $i['prefix'] = 'avilona-public-000000000000/'],
            'tool list without the builder' => ['ledger_tool_identity', fn (array &$i) => array_shift($i['tools'])],
            'another builder file' => ['ledger_tool_identity',
                fn (array &$i) => $i['tools'][0]['sha256'] = 'x'],
            'another verifier file' => ['ledger_tool_mismatch',
                fn (array &$i) => $i['tools'][1]['sha256'] = hash('sha256', 'x')],
        ];
        foreach ($identity as $label => [$reason, $mutate]) {
            $changed = clone $ledger;
            $mutate($changed->records[$sequence - 1]['identity']);
            $this->assertRejected($reason, $changed, $label);
        }

        // Evidence that is listed and intact but says something else.
        $evidence = [
            'listing of another state' => ['listing', 'ledger_listing_mismatch',
                static fn (string $s): string => str_replace('legal_archive ACTIVE', 'legal_archive NOT_ACTIVE', $s)],
            'checksum of another file' => ['checksum', 'ledger_checksum_mismatch',
                static fn (string $s): string => str_replace('.tar.gz', '.zip', $s)],
            'failed build' => ['output', 'ledger_build_output_mismatch',
                static fn (string $s): string => "PACKAGE FAILED: synthetic\n"],
            'another printed registry hash' => ['output', 'ledger_build_output_mismatch',
                static fn (string $s): string => preg_replace('/legal_registry_sha256=[0-9a-f]{64}/',
                    'legal_registry_sha256=' . hash('sha256', 'x'), $s)],
            'rejected verifier report' => ['report', 'ledger_report_mismatch',
                static fn (string $s): string => str_replace('"verified"', '"rejected"', $s)],
            'report of another command' => ['report', 'ledger_report_mismatch',
                static fn (string $s): string => str_replace('"first-activation"', '"update"', $s)],
            'report claiming authorization' => ['report', 'ledger_report_mismatch',
                static fn (string $s): string => str_replace('"authorizes_release": false', '"authorizes_release": true', $s)],
            'report of another baseline' => ['report', 'ledger_report_mismatch',
                static fn (string $s): string => preg_replace('/("baseline".*?"tar_sha256": ")[0-9a-f]{64}/s',
                    '${1}' . hash('sha256', 'x'), $s)],
            'report of another day' => ['report', 'ledger_report_mismatch',
                static fn (string $s): string => str_replace('"publication_date": "' . self::FIRST,
                    '"publication_date": "' . self::LATER, $s)],
        ];
        foreach ($evidence as $label => [$kind, $reason, $mutate]) {
            $changed = clone $ledger;
            $changed->replaceEvidence($package, "$kind-$sequence", $mutate);
            $this->assertRejected($reason, $changed, $label);
        }

        $second = clone $ledger;
        $second->package($second->lastOf('CANDIDATE'));
        $this->assertRejected('ledger_package_duplicate', $second);
    }

    // ------------------------------------------------------------------------------------- lifecycle

    public function test_rejected_or_missing_acceptance_authorizes_nothing(): void
    {
        $ledger = new SyntheticLegalLedger();
        $base = $ledger->baseline();
        $package = $ledger->package($ledger->candidate('FIRST_ACTIVATION', $base['activePin'], $base['baseline']));

        $rejected = clone $ledger;
        $rejected->authorization($rejected->acceptance($package, 'rejected'));
        $this->assertRejected('ledger_evidence_rejected', $rejected);

        $direct = clone $ledger;
        $acceptance = $direct->acceptance($package);
        $authorization = $direct->authorization($acceptance);
        $direct->records[$direct->sequence($authorization) - 1]['links'] =
            [['relation' => 'evidence_acceptance', 'record_id' => $package]];
        $this->assertRejected('ledger_link_type', $direct, 'authorization must cite the acceptance record');

        $twice = clone $ledger;
        $twice->acceptance($package, 'rejected');
        $twice->acceptance($package);
        $this->assertRejected('ledger_acceptance_duplicate', $twice);

        $other = clone $ledger;
        $id = $other->acceptance($package);
        $other->records[$other->sequence($id) - 1]['identity']['gzip_sha256'] = hash('sha256', 'x');
        $this->assertRejected('ledger_acceptance_mismatch', $other);
    }

    public function test_publication_and_deployment_authorizations_bind_one_package_and_target(): void
    {
        $ledger = new SyntheticLegalLedger();
        $base = $ledger->baseline();
        $package = $ledger->package($ledger->candidate('FIRST_ACTIVATION', $base['activePin'], $base['baseline']));
        $authorization = $ledger->authorization($ledger->acceptance($package));
        $index = $ledger->sequence($authorization) - 1;

        foreach ([
            'registry' => ['ledger_authorization_mismatch', fn (array &$i) => $i['registry_sha256'] = hash('sha256', 'x')],
            'gzip' => ['ledger_authorization_mismatch', fn (array &$i) => $i['gzip_sha256'] = hash('sha256', 'x')],
            'date' => ['ledger_authorization_date', fn (array &$i) => $i['authorization_date'] = self::LATER],
        ] as $label => [$reason, $mutate]) {
            $changed = clone $ledger;
            $mutate($changed->records[$index]['identity']);
            $this->assertRejected($reason, $changed, $label);
        }
        $second = clone $ledger;
        $second->authorization($second->lastOf('EVIDENCE_ACCEPTANCE'));
        $this->assertRejected('ledger_authorization_duplicate', $second);

        $attempt = $ledger->attempt($authorization);
        $index = $ledger->sequence($attempt) - 1;
        foreach ([
            'attempt package' => ['ledger_deployment_mismatch', fn (array &$i) => $i['gzip_sha256'] = hash('sha256', 'x')],
            'deployment package' => ['ledger_deployment_mismatch',
                fn (array &$i) => $i['deployment_authorization']['gzip_sha256'] = hash('sha256', 'x')],
            'deployment target' => ['ledger_deployment_mismatch',
                fn (array &$i) => $i['deployment_authorization']['target'] = 'synthetic-other'],
            'no deployment authorization' => ['ledger_identity_fields', function (array &$i): void {
                unset($i['deployment_authorization']);
            }],
            'same reference' => ['ledger_deployment_not_separate',
                fn (array &$i) => $i['deployment_authorization']['reference'] = $authorization],
            'deployment day' => ['ledger_deployment_date',
                fn (array &$i) => $i['deployment_authorization']['date'] = self::LATER],
        ] as $label => [$reason, $mutate]) {
            $changed = clone $ledger;
            $mutate($changed->records[$index]['identity']);
            $this->assertRejected($reason, $changed, $label);
        }

        $again = clone $ledger;
        $again->attempt($authorization);
        $this->assertRejected('ledger_candidate_attempted', $again, 'no automatic retry');
    }

    public function test_a_newer_candidate_or_pin_invalidates_earlier_authorizations(): void
    {
        $ledger = new SyntheticLegalLedger();
        $base = $ledger->baseline();
        $first = $ledger->candidate('FIRST_ACTIVATION', $base['activePin'], $base['baseline']);
        $package = $ledger->package($first);
        $authorization = $ledger->authorization($ledger->acceptance($package));

        $superseded = clone $ledger;
        $commit = SyntheticLegalLedger::commit('fixed');
        $superseded->candidate('FIRST_ACTIVATION', $superseded->pin('ACTIVE', $commit), $base['baseline'], $commit);
        $states = $superseded->check()['recorded_states']['candidates'];
        $this->assertTrue($states[0]['superseded']);
        $this->assertFalse($states[1]['superseded']);
        $superseded->attempt($authorization);
        $this->assertRejected('ledger_candidate_superseded', $superseded);

        $pin = clone $ledger;
        $pin->pin('ACTIVE', SyntheticLegalLedger::commit('moved'));
        $pin->attempt($authorization);
        $this->assertRejected('ledger_pin_superseded', $pin);
    }

    public function test_unresolved_outcomes_block_new_candidates_until_new_records_resolve_them(): void
    {
        $ledger = new SyntheticLegalLedger();
        $base = $ledger->baseline();
        $run = $ledger->publish('FIRST_ACTIVATION', $base['activePin'], $base['baseline'], null, null, false);
        $commit = SyntheticLegalLedger::commit('retry');
        $pin = $ledger->pin('ACTIVE', $commit);

        $blocked = clone $ledger;
        $blocked->candidate('FIRST_ACTIVATION', $pin, $base['baseline'], $commit);
        $this->assertRejected('ledger_unresolved_attempt', $blocked, 'attempt without an outcome');

        $ledger->uncertain($run['attempt']);
        $states = $ledger->check()['recorded_states'];
        $this->assertSame('UNCERTAIN', $states['candidates'][0]['recorded_state']);
        $this->assertTrue($states['new_candidates_blocked']);
        $blocked = clone $ledger;
        $blocked->candidate('FIRST_ACTIVATION', $pin, $base['baseline'], $commit);
        $this->assertRejected('ledger_unresolved_attempt', $blocked, 'uncertain outcome');
        $abandoned = clone $ledger;
        $abandoned->abandon($run['candidate']);
        $this->assertRejected('ledger_abandonment_not_permitted', $abandoned);

        $ledger->notPublished($run['attempt']);
        $ledger->abandon($run['candidate']);
        $ledger->candidate('FIRST_ACTIVATION', $pin, $base['baseline'], $commit);
        $states = $ledger->check()['recorded_states'];
        $this->assertSame(['ABANDONED', 'CANDIDATE'], array_column($states['candidates'], 'recorded_state'));
        $this->assertFalse($states['new_candidates_blocked']);
        $this->assertNull($states['published_baseline_sequence']);

        $late = clone $ledger;
        $late->publication($run['attempt']);
        $this->assertRejected('ledger_outcome_established', $late);
    }

    public function test_not_published_must_cover_the_whole_exposure_interval(): void
    {
        $ledger = new SyntheticLegalLedger();
        $base = $ledger->baseline();
        $run = $ledger->publish('FIRST_ACTIVATION', $base['activePin'], $base['baseline'], null, null, false);
        $id = $ledger->notPublished($run['attempt']);
        $index = $ledger->sequence($id) - 1;

        foreach ([
            'evidence starts late' => ['ledger_exposure_not_covered',
                fn (array &$i) => $i['evidence_start_utc'] = '2027-01-15T09:00:01Z'],
            'evidence ends early' => ['ledger_exposure_not_covered',
                fn (array &$i) => $i['evidence_end_utc'] = '2027-01-15T09:59:59Z'],
            'reversed exposure' => ['ledger_exposure_interval',
                fn (array &$i) => $i['exposure_end_utc'] = '2027-01-15T08:00:00Z'],
            'not a time' => ['ledger_exposure_interval', fn (array &$i) => $i['exposure_start_utc'] = '2027-01-15T24:00:00Z'],
        ] as $label => [$reason, $mutate]) {
            $changed = clone $ledger;
            $mutate($changed->records[$index]['identity']);
            $this->assertRejected($reason, $changed, $label);
        }
    }

    public function test_publication_needs_the_attempt_and_accepted_same_day_evidence(): void
    {
        $ledger = new SyntheticLegalLedger();
        $ids = $ledger->published();
        $index = $ledger->sequence($ids['publication']) - 1;

        foreach ([
            'another package' => ['ledger_publication_mismatch',
                fn (array &$r) => $r['identity']['gzip_sha256'] = hash('sha256', 'x')],
            'another registry' => ['ledger_publication_mismatch',
                fn (array &$r) => $r['identity']['registry_sha256'] = hash('sha256', 'x')],
            'exposure on another day' => ['ledger_exposure_date', fn (array &$r) => $r['identity']['exposure_date'] = self::LATER],
            'no live evidence' => ['ledger_live_evidence_missing',
                fn (array &$r) => $r['identity']['live_evidence_sha256'] = hash('sha256', 'x')],
            'no independent acceptance' => ['ledger_acceptance_role',
                fn (array &$r) => $r['provenance']['accepted_by_role'] = null],
            'no attempt' => ['ledger_link_missing', fn (array &$r) => $r['links'] = []],
        ] as $label => [$reason, $mutate]) {
            $changed = clone $ledger;
            $mutate($changed->records[$index]);
            $this->assertRejected($reason, $changed, $label);
        }

        $twice = clone $ledger;
        $twice->publication($ids['attempt']);
        $this->assertRejected('ledger_outcome_established', $twice);
        $abandoned = clone $ledger;
        $abandoned->abandon($ids['candidate']);
        $this->assertRejected('ledger_abandonment_not_permitted', $abandoned);
    }

    // ------------------------------------------------------------------------------------- corrections

    public function test_a_correction_suspends_direct_and_indirect_dependents(): void
    {
        $ledger = new SyntheticLegalLedger();
        $base = $ledger->baseline();
        $candidate = $ledger->candidate('FIRST_ACTIVATION', $base['activePin'], $base['baseline']);
        $package = $ledger->package($candidate);
        $policy = $ledger->approvalId('personal-data-policy', 'rev-0001');
        $agreement = $ledger->approvalId('user-agreement', 'rev-0001');
        $ledger->correct($policy, 'provenance.source', 'synthetic-source', 'synthetic-source-2');

        $states = $ledger->check()['recorded_states'];
        $suspended = $states['suspended_sequences'];
        foreach ([$policy, $base['preparedPin'], $base['activePin'], $base['baseline'], $candidate, $package] as $id) {
            $this->assertContains($ledger->sequence($id), $suspended, $id);
        }
        $this->assertContains($ledger->sequence($ledger->approvalId('inquiry-consent-text', 'rev-0001')), $suspended,
            'the consent links the corrected policy');
        $this->assertNotContains($ledger->sequence($agreement), $suspended);
        $this->assertNotContains($ledger->count(), $suspended, 'the correction itself stands');
        $this->assertTrue($states['candidates'][0]['suspended']);
        $this->assertSame('CANDIDATE', $states['candidates'][0]['recorded_state']);
        $this->assertFalse($states['disputed_baseline'], 'nothing was published');

        $acceptance = clone $ledger;
        $acceptance->acceptance($package);
        $this->assertRejected('ledger_link_suspended', $acceptance);

        // A correction of the correction restores nothing.
        $ledger->correct($ledger->lastOf('CORRECTION'), 'identity.reason', 'synthetic reason', 'withdrawn');
        $after = $ledger->check()['recorded_states']['suspended_sequences'];
        $this->assertContains($ledger->sequence($policy), $after);
        $this->assertContains($ledger->sequence($candidate), $after);
    }

    public function test_new_accepted_evidence_and_authorization_may_follow_a_correction(): void
    {
        $ledger = new SyntheticLegalLedger();
        $base = $ledger->baseline();
        $candidate = $ledger->candidate('FIRST_ACTIVATION', $base['activePin'], $base['baseline']);
        $package = $ledger->package($candidate);
        $authorization = $ledger->authorization($ledger->acceptance($package));
        $ledger->correct($package, 'identity.git_version', '2.51.0', '2.51.0.windows.1');

        $stale = clone $ledger;
        $stale->attempt($authorization);
        $this->assertRejected('ledger_link_suspended', $stale);

        // The same package is verified, accepted and authorized again with new records.
        $again = $ledger->package($candidate);
        $ledger->authorization($ledger->acceptance($again));
        $this->assertSame('AUTHORIZED', $ledger->check()['recorded_states']['candidates'][0]['recorded_state']);

        $other = clone $ledger;
        $other->correct($again, 'identity.git_version', '2.51.0', '2.52.0');
        $other->package($candidate);
        $other->replacePackageBytes($other->lastOf('PACKAGE_VERIFICATION'));
        $this->assertRejected('ledger_package_changed', $other);
    }

    public function test_a_corrected_publication_disputes_the_baseline_without_fallback(): void
    {
        $ledger = new SyntheticLegalLedger();
        $first = $ledger->published();
        $update = $ledger->publish('UPDATE', $ledger->updatedPin(), $first['publication']);
        $ledger->correct($update['package'], 'identity.git_version', '2.51.0', '2.52.0');

        $states = $ledger->check()['recorded_states'];
        $this->assertTrue($states['disputed_baseline']);
        $this->assertTrue($states['new_candidates_blocked']);
        $this->assertContains($ledger->sequence($update['publication']), $states['suspended_sequences']);
        $this->assertNotContains($ledger->sequence($first['publication']), $states['suspended_sequences']);
        $this->assertSame($ledger->sequence($update['publication']), $states['published_baseline_sequence'],
            'the disputed publication stays the baseline');

        foreach ([$first['publication'], $update['publication']] as $baseline) {
            $changed = clone $ledger;
            $commit = SyntheticLegalLedger::commit('fallback');
            $changed->candidate('UPDATE', $changed->pin('ACTIVE', $commit), $baseline, $commit);
            $this->assertRejected('ledger_baseline_disputed', $changed, 'no new candidate and no fallback');
        }

        // Correcting a record the accepted publication depends on disputes it too.
        $deep = new SyntheticLegalLedger();
        $deep->published();
        $deep->correct($deep->approvalId('user-agreement', 'rev-0001'), 'recorded_date', '2027-01-10', '2027-01-09');
        $this->assertTrue($deep->check()['recorded_states']['disputed_baseline']);
    }

    public function test_outcomes_after_a_correction_record_facts_without_restoring_trust(): void
    {
        $ledger = new SyntheticLegalLedger();
        $base = $ledger->baseline();
        $run = $ledger->publish('FIRST_ACTIVATION', $base['activePin'], $base['baseline'], null, null, false);
        $ledger->notPublished($run['attempt']);
        $ledger->correct($run['authorization'], 'provenance.source', 'synthetic-source', 'synthetic-source-2');

        $states = $ledger->check()['recorded_states'];
        $this->assertTrue($states['unresolved_attempt'], 'the earlier outcome is suspended with its chain');

        $published = clone $ledger;
        $published->publication($run['attempt']);
        $after = $published->check()['recorded_states'];
        $this->assertSame('PUBLISHED', $after['candidates'][0]['recorded_state']);
        $this->assertTrue($after['disputed_baseline'], 'a publication on a suspended chain is never trusted');

        $ledger->notPublished($run['attempt']);
        $this->assertFalse($ledger->check()['recorded_states']['unresolved_attempt']);
    }

    public function test_a_correction_must_name_an_existing_field_and_its_value(): void
    {
        $ledger = new SyntheticLegalLedger();
        $id = $ledger->approve('user-agreement');

        foreach ([
            'unknown field' => ['ledger_correction_field', 'identity.nothing', 'x', 'y'],
            'wrong old value' => ['ledger_correction_value', 'provenance.source', 'x', 'y'],
            'no change' => ['ledger_correction_value', 'provenance.source', 'synthetic-source', 'synthetic-source'],
            'empty new value' => ['ledger_correction_identity', 'provenance.source', 'synthetic-source', ''],
        ] as $label => [$reason, $field, $old, $new]) {
            $changed = clone $ledger;
            $changed->correct($id, $field, $old, $new);
            $this->assertRejected($reason, $changed, $label);
        }

        $producer = clone $ledger;
        $correction = $producer->correct($id, 'sequence', '1', '2');
        $producer->records[$producer->sequence($correction) - 1]['recorded_by_role'] = 'producer';
        $this->assertRejected('ledger_recorded_by_role', $producer);
    }

    // ------------------------------------------------------------------------- reliance on a non-publication

    public function test_a_suspended_non_publication_suspends_every_candidate_that_relied_on_it(): void
    {
        [$ledger, $base, $a, $notPublished] = self::settledFailure();
        $b = $ledger->candidate('FIRST_ACTIVATION', $base['activePin'], $base['baseline']);
        $this->assertFalse($ledger->check()['recorded_states']['candidates'][1]['suspended']);

        $corrected = clone $ledger;
        self::correctSource($corrected, $notPublished);
        $states = $corrected->check()['recorded_states'];
        $this->assertSuspension($corrected, [$notPublished, $b], [$a['candidate'], $a['attempt']]);
        $this->assertSame(['UNCERTAIN', 'CANDIDATE'], array_column($states['candidates'], 'recorded_state'));
        $this->assertSame([false, true], array_column($states['candidates'], 'suspended'));
        $this->assertSame([true, true, false], [$states['unresolved_attempt'], $states['new_candidates_blocked'],
            $states['disputed_baseline']]);

        $package = clone $corrected;
        $package->package($b);
        $this->assertRejected('ledger_link_suspended', $package);
        $next = clone $corrected;
        $next->candidate('FIRST_ACTIVATION', $base['activePin'], $base['baseline']);
        $this->assertRejected('ledger_unresolved_attempt', $next);

        // The same when the correction reaches the outcome indirectly, through the attempt's chain.
        $indirect = clone $ledger;
        self::correctSource($indirect, $a['authorization']);
        $this->assertSuspension($indirect, [$a['attempt'], $notPublished, $b], [$a['candidate']]);

        // Verified, accepted and authorized: all of it falls with the outcome.
        $package = $ledger->package($b);
        $acceptance = $ledger->acceptance($package);
        $authorization = $ledger->authorization($acceptance);
        self::correctSource($ledger, $notPublished);
        $this->assertSuspension($ledger, [$b, $package, $acceptance, $authorization], [$a['attempt']]);
        $state = $ledger->check()['recorded_states']['candidates'][1];
        $this->assertSame('CANDIDATE', $state['recorded_state']);
        $this->assertSame(['sequences' => [$ledger->sequence($authorization)], 'applicable_by_records' => false,
            'not_applicable_because' => ['authorization_suspended', 'unresolved_attempt']],
            $state['recorded_authorization']);
        $ledger->attempt($authorization);
        $this->assertRejected('ledger_link_suspended', $ledger);
    }

    public function test_a_publication_that_relied_on_a_corrected_outcome_disputes_the_baseline_for_good(): void
    {
        [$ledger, $base, $a, $notPublished] = self::settledFailure();
        $b = $ledger->publish('FIRST_ACTIVATION', $base['activePin'], $base['baseline']);
        self::correctSource($ledger, $notPublished);

        $baseline = $ledger->sequence($b['publication']);
        $states = $ledger->check()['recorded_states'];
        $this->assertSuspension($ledger, array_values($b), [$a['candidate'], $a['attempt']]);
        $this->assertSame([true, true, true, $baseline], [$states['unresolved_attempt'], $states['disputed_baseline'],
            $states['new_candidates_blocked'], $states['published_baseline_sequence']]);

        // A later record about the earlier attempt settles what happened and nothing else.
        foreach (['not published' => 'notPublished', 'published after all' => 'publication'] as $label => $outcome) {
            $later = clone $ledger;
            $record = $later->{$outcome}($a['attempt']);
            $after = $later->check()['recorded_states'];
            $this->assertSame([false, true, true], [$after['unresolved_attempt'], $after['disputed_baseline'],
                $after['new_candidates_blocked']], $label);
            $this->assertSame($baseline, $after['published_baseline_sequence'], "$label: the baseline never moves back");
            $this->assertSuspension($later, array_values($b), [$a['candidate'], $a['attempt'], $record]);
            foreach ([$b['publication'], $outcome === 'publication' ? $record : $base['baseline']] as $from) {
                $next = clone $later;
                $commit = SyntheticLegalLedger::commit('next');
                $next->candidate('UPDATE', $next->pin('ACTIVE', $commit), $from, $commit);
                $this->assertRejected('ledger_baseline_disputed', $next, $label);
            }
        }
    }

    public function test_the_suspension_is_transitive_across_later_candidates_and_publications(): void
    {
        [$ledger, $base, $a, $notPublished] = self::settledFailure();
        $b = $ledger->publish('FIRST_ACTIVATION', $base['activePin'], $base['baseline'], null, null, false);
        $second = $ledger->notPublished($b['attempt']);
        $c = $ledger->publish('FIRST_ACTIVATION', $base['activePin'], $base['baseline']);
        $pin = $ledger->updatedPin();
        $d = $ledger->publish('UPDATE', $pin, $c['publication']);
        $this->assertSame([], $ledger->check()['recorded_states']['suspended_sequences']);

        self::correctSource($ledger, $notPublished);

        $this->assertSuspension($ledger, [...array_values($b), $second, ...array_values($c), ...array_values($d)],
            [$a['candidate'], $a['attempt'], $base['activePin'], $pin]);
        $states = $ledger->check()['recorded_states'];
        $this->assertSame([true, true], [$states['disputed_baseline'], $states['unresolved_attempt']]);
        $this->assertSame($ledger->sequence($d['publication']), $states['published_baseline_sequence'], 'no fallback');
        $this->assertSame(['UNCERTAIN', 'UNCERTAIN', 'PUBLISHED', 'PUBLISHED'],
            array_column($states['candidates'], 'recorded_state'));
    }

    public function test_an_abandonment_that_relied_on_a_corrected_outcome_no_longer_settles_it(): void
    {
        [$ledger, $base, $a, $notPublished] = self::settledFailure();
        $abandonment = $ledger->abandon($a['candidate']);
        $b = $ledger->candidate('FIRST_ACTIVATION', $base['activePin'], $base['baseline']);
        $this->assertSame('ABANDONED', $ledger->check()['recorded_states']['candidates'][0]['recorded_state']);

        self::correctSource($ledger, $notPublished);
        $this->assertSuspension($ledger, [$abandonment, $b], [$a['candidate'], $a['attempt']]);
        $states = $ledger->check()['recorded_states'];
        $this->assertSame('UNCERTAIN', $states['candidates'][0]['recorded_state']);
        $this->assertTrue($states['unresolved_attempt']);
        $early = clone $ledger;
        $early->abandon($a['candidate']);
        $this->assertRejected('ledger_abandonment_not_permitted', $early);

        // New positive evidence permits a new abandonment record; what was suspended stays suspended.
        $ledger->notPublished($a['attempt']);
        $again = $ledger->abandon($a['candidate']);
        $this->assertSuspension($ledger, [$abandonment, $b], [$again]);
        $states = $ledger->check()['recorded_states'];
        $this->assertSame('ABANDONED', $states['candidates'][0]['recorded_state']);
        $this->assertFalse($states['unresolved_attempt']);
        $ledger->abandon($a['candidate']);
        $this->assertRejected('ledger_candidate_abandoned', $ledger);

        // An abandonment that relied on no outcome keeps the candidate closed, corrected or not.
        $never = new SyntheticLegalLedger();
        $start = $never->baseline();
        $candidate = $never->candidate('FIRST_ACTIVATION', $start['activePin'], $start['baseline']);
        self::correctSource($never, $never->abandon($candidate));
        $this->assertSame('ABANDONED', $never->check()['recorded_states']['candidates'][0]['recorded_state']);
        $never->abandon($candidate);
        $this->assertRejected('ledger_candidate_abandoned', $never);
    }

    public function test_a_correction_outside_the_relied_on_chain_leaves_later_candidates_alone(): void
    {
        $ledger = new SyntheticLegalLedger();
        $base = $ledger->baseline();
        $a = $ledger->publish('FIRST_ACTIVATION', $base['activePin'], $base['baseline'], null, null, false);
        $uncertain = $ledger->uncertain($a['attempt']);
        $ledger->notPublished($a['attempt']);
        $b = $ledger->candidate('FIRST_ACTIVATION', $base['activePin'], $base['baseline']);
        self::correctSource($ledger, $uncertain);

        $this->assertSame([$ledger->sequence($uncertain)], $ledger->check()['recorded_states']['suspended_sequences']);
        $package = $ledger->package($b);
        self::correctSource($ledger, $package);
        $states = $ledger->check()['recorded_states'];
        $this->assertSame([false, false], array_column($states['candidates'], 'suspended'));
        $this->assertFalse($states['unresolved_attempt'], 'a later correction does not travel back');
    }

    // ------------------------------------------------------------------------------- verifier report contract

    public function test_report_states_dates_runtime_and_tools_follow_the_verifier_contract(): void
    {
        $ledger = new SyntheticLegalLedger();
        $base = $ledger->baseline();
        $package = $ledger->package($ledger->candidate('FIRST_ACTIVATION', $base['activePin'], $base['baseline']));
        $tool = 'app/Services/Legal/LegalFragment.php';

        $this->assertReportCases($ledger, $package, [
            'candidate state' => ['ledger_report_mismatch', fn (array &$r) => $r['candidate']['state'] = 'PREPARED'],
            'baseline state' => ['ledger_report_mismatch', fn (array &$r) => $r['baseline']['state'] = 'ACTIVE'],
            'baseline releasable' => ['ledger_report_mismatch', fn (array &$r) => $r['baseline']['releasable'] = true],
            'no releasable' => ['ledger_report_malformed', function (array &$r): void {
                unset($r['baseline']['releasable']);
            }],
            'ACTIVE with releasable' => ['ledger_report_malformed',
                fn (array &$r) => $r['candidate']['releasable'] = false],
            'count as text' => ['ledger_report_malformed', fn (array &$r) => $r['candidate']['artifacts'] = '6'],
            'another Moscow date' => ['ledger_report_mismatch', fn (array &$r) => $r['moscow_date'] = self::LATER],
            'both dates moved' => ['ledger_report_mismatch', function (array &$r): void {
                $r['moscow_date'] = $r['publication_date'] = self::LATER;
            }],
            'impossible Moscow date' => ['ledger_report_malformed', fn (array &$r) => $r['moscow_date'] = '2027-02-30'],
            'no Moscow date' => ['ledger_report_malformed', function (array &$r): void {
                unset($r['moscow_date']);
            }],
            'no publication date' => ['ledger_report_malformed', function (array &$r): void {
                unset($r['publication_date']);
            }],
            'no history' => ['ledger_report_malformed', function (array &$r): void {
                unset($r['history']);
            }],
            'history values' => ['ledger_report_malformed', fn (array &$r) => $r['history']['appended_versions'] = -1],
            'extra member' => ['ledger_report_malformed', fn (array &$r) => $r['note'] = 'x'],
            'tool not reported' => ['ledger_report_malformed', function (array &$r) use ($tool): void {
                unset($r['tools']['sha256'][$tool]);
            }],
            'another reported tool' => ['ledger_report_malformed',
                fn (array &$r) => $r['tools']['sha256']['scripts/release/other.php'] = hash('sha256', 'x')],
            'tool replaced' => ['ledger_report_malformed', function (array &$r) use ($tool): void {
                unset($r['tools']['sha256'][$tool]);
                $r['tools']['sha256']['scripts/release/other.php'] = hash('sha256', 'x');
            }],
            'malformed hash' => ['ledger_report_malformed', fn (array &$r) => $r['tools']['sha256'][$tool] = 'x'],
            'contradicting hash' => ['ledger_tool_mismatch',
                fn (array &$r) => $r['tools']['sha256'][$tool] = hash('sha256', 'x')],
            'no PHP identity' => ['ledger_report_malformed', fn (array &$r) => $r['tools']['php'] = null],
            'another PHP' => ['ledger_php_mismatch', fn (array &$r) => $r['tools']['php'] = '8.4.13'],
        ]);

        // A repeated member would hide a contradicting value; another spelling is not the verifier's output.
        $sequence = $ledger->sequence($package);
        foreach ([
            // Decoding alone would keep the last value, "verified".
            'repeated member' => static fn (string $s): string => str_replace("    \"result\": \"verified\",\n",
                "    \"result\": \"rejected\",\n    \"result\": \"verified\",\n", $s),
            'compact' => static fn (string $s): string => json_encode(json_decode($s, true)) . "\n",
        ] as $label => $mutate) {
            $changed = clone $ledger;
            $changed->replaceEvidence($package, "report-$sequence", $mutate);
            $this->assertRejected('ledger_report_malformed', $changed, $label);
        }
    }

    public function test_the_ledger_tool_list_represents_every_verifier_file_and_the_build_stage(): void
    {
        $ledger = new SyntheticLegalLedger();
        $base = $ledger->baseline();
        $package = $ledger->package($ledger->candidate('FIRST_ACTIVATION', $base['activePin'], $base['baseline']));
        $index = $ledger->sequence($package) - 1;
        $paths = array_column($ledger->records[$index]['identity']['tools'], 'path');
        $this->assertCount(9, $paths);

        foreach ($paths as $i => $path) {
            $builds = in_array($path, ['scripts/release/build-public-package.php',
                'scripts/release/legal-build-stage.php'], true);
            $missing = clone $ledger;
            array_splice($missing->records[$index]['identity']['tools'], $i, 1);
            $this->assertRejected($builds ? 'ledger_tool_identity' : 'ledger_tool_mismatch', $missing, "no $path");
            if (! $builds) {
                $other = clone $ledger;
                $other->records[$index]['identity']['tools'][$i]['sha256'] = hash('sha256', 'x');
                $this->assertRejected('ledger_tool_mismatch', $other, "another $path");
            }
        }
        $php = clone $ledger;
        $php->records[$index]['identity']['php_version'] = '8.3.36';
        $this->assertRejected('ledger_php_mismatch', $php);
    }

    public function test_prepared_update_and_rebuild_reports_keep_their_own_shape(): void
    {
        $ledger = new SyntheticLegalLedger();
        $base = $ledger->baseline();
        $this->assertReportCases($ledger, $base['baseline'], [
            'releasable' => ['ledger_report_mismatch', fn (array &$r) => $r['candidate']['releasable'] = true],
            'no releasable' => ['ledger_report_malformed', function (array &$r): void {
                unset($r['candidate']['releasable']);
            }],
            'state' => ['ledger_report_mismatch', fn (array &$r) => $r['candidate']['state'] = 'ACTIVE'],
            'a date' => ['ledger_report_malformed', fn (array &$r) => $r['moscow_date'] = self::FIRST],
            'a tool short' => ['ledger_report_malformed', fn (array &$r) => array_pop($r['tools']['sha256'])],
        ]);

        $published = new SyntheticLegalLedger();
        $first = $published->published();
        $update = clone $published;
        $package = $update->package($update->candidate('UPDATE', $update->updatedPin(), $first['publication']));
        $this->assertSame($update->count(), $update->check()['records']);
        $this->assertReportCases($update, $package, [
            'PREPARED baseline' => ['ledger_report_mismatch',
                fn (array &$r) => $r['baseline']['state'] = 'PREPARED'],
            'PREPARED candidate' => ['ledger_report_mismatch',
                fn (array &$r) => $r['candidate']['state'] = 'PREPARED'],
        ]);

        $commit = SyntheticLegalLedger::commit('rebuild');
        $package = $published->package($published->candidate('REBUILD', $published->pin('ACTIVE', $commit),
            $first['publication'], $commit));
        $this->assertSame($published->count(), $published->check()['records']);
        $this->assertReportCases($published, $package, [
            'PREPARED baseline' => ['ledger_report_mismatch',
                fn (array &$r) => $r['baseline']['state'] = 'PREPARED'],
            'a publication date' => ['ledger_report_malformed', function (array &$r): void {
                $r = array_slice($r, 0, 4) + ['publication_date' => $r['moscow_date']] + $r;
            }],
        ]);
    }

    // ------------------------------------------------------------------------------- recorded authorization

    public function test_recorded_authorizations_are_reported_apart_from_their_applicability(): void
    {
        $ledger = new SyntheticLegalLedger();
        $base = $ledger->baseline();
        $candidate = $ledger->candidate('FIRST_ACTIVATION', $base['activePin'], $base['baseline']);
        $acceptance = $ledger->acceptance($ledger->package($candidate));
        $state = static fn (SyntheticLegalLedger $l): array => $l->check()['recorded_states']['candidates'][0];
        $this->assertNull($state($ledger)['recorded_authorization']);

        $authorization = $ledger->authorization($acceptance);
        $expected = fn (array $reasons): array => ['sequences' => [$ledger->sequence($authorization)],
            'applicable_by_records' => $reasons === [], 'not_applicable_because' => $reasons];
        $assert = function (SyntheticLegalLedger $l, string $recorded, array $reasons, string $label) use ($state, $expected): void {
            $actual = $state($l);
            $this->assertSame([$recorded, $expected($reasons)],
                [$actual['recorded_state'], $actual['recorded_authorization']], $label);
        };
        $assert($ledger, 'AUTHORIZED', [], 'applicable');

        $same = clone $ledger;
        $same->pin('ACTIVE');
        $assert($same, 'AUTHORIZED', [], 'the same ACTIVE pin recorded again');

        $pin = clone $ledger;
        $pin->pin('ACTIVE', SyntheticLegalLedger::commit('moved'));
        $assert($pin, 'AUTHORIZED', ['pin_superseded'], 'another ACTIVE pin');
        $pin->attempt($authorization);
        $this->assertRejected('ledger_pin_superseded', $pin);

        $superseded = clone $ledger;
        $superseded->candidate('FIRST_ACTIVATION', $base['activePin'], $base['baseline']);
        $assert($superseded, 'AUTHORIZED', ['candidate_superseded'], 'a newer candidate');

        $suspended = clone $ledger;
        self::correctSource($suspended, $acceptance);
        $assert($suspended, 'VERIFIED', ['authorization_suspended'], 'a suspended dependency');

        $abandoned = clone $ledger;
        $abandoned->abandon($candidate);
        $assert($abandoned, 'ABANDONED', ['candidate_abandoned'], 'abandoned');

        $attempted = clone $ledger;
        $attempt = $attempted->attempt($authorization);
        $assert($attempted, 'UNCERTAIN', ['attempt_recorded', 'unresolved_attempt'], 'unresolved');
        $attempted->publication($attempt);
        $assert($attempted, 'PUBLISHED', ['attempt_recorded', 'baseline_not_current'], 'published');
        self::correctSource($attempted, $attempted->lastOf('PUBLICATION'));
        $assert($attempted, 'PUBLISHED', ['attempt_recorded', 'baseline_disputed', 'baseline_not_current'], 'disputed');
    }

    // ------------------------------------------------------------------------------------- PREPARED commit

    public function test_the_prepared_pin_and_baseline_name_one_evidence_commit(): void
    {
        $ledger = new SyntheticLegalLedger();
        $base = $ledger->baseline();
        $pin = $ledger->sequence($base['preparedPin']) - 1;
        $baseline = $ledger->sequence($base['baseline']) - 1;
        $other = SyntheticLegalLedger::commit('other');

        $this->assertSame($ledger->records[$pin]['identity']['commit'], $ledger->records[$baseline]['identity']['commit']);
        $this->assertNotSame($ledger->records[$pin]['identity']['commit'],
            $ledger->records[$ledger->sequence($base['activePin']) - 1]['identity']['commit'], 'not the application commit');
        $this->assertSame($ledger->count(), $ledger->check()['records']);

        $mismatch = clone $ledger;
        $mismatch->records[$pin]['identity']['commit'] = $other;
        $this->assertRejected('ledger_pin_commit', $mismatch);

        $report = clone $ledger;
        $report->records[$pin]['identity']['commit'] = $other;
        $report->records[$baseline]['identity']['commit'] = $other;
        $this->assertRejected('ledger_report_mismatch', $report, 'the prepared report names another commit');
    }

    // ------------------------------------------------------------------------------------- source boundary

    public function test_the_ledger_check_is_pure_and_unwired(): void
    {
        $root = dirname(__DIR__, 2);
        $source = (string) file_get_contents("$root/scripts/release/legal-ledger-check.php");
        $code = (string) preg_replace('~/\*.*?\*/|(?<![:\'])//[^\n]*~s', '', $source);

        foreach ([
            'includes' => '/\b(?:require|require_once|include|include_once)\b/',
            'files' => '/\b(?:fopen|fread|fwrite|file|file_get_contents|file_put_contents|file_exists|is_file|is_dir|filetype|hash_file|realpath|glob|scandir|unlink|rename|copy|mkdir|tempnam|tmpfile)\s*\(/',
            'clock' => '/\b(?:time|date|gmdate|mktime|strtotime|microtime|hrtime)\s*\(|\bDateTime|\bCarbon|[\'"]now[\'"]/i',
            'process and network' => '/\b(?:proc_open|popen|exec|shell_exec|system|passthru|curl_\w+|fsockopen|stream_socket_\w+)\s*\(|`/',
            'environment' => '/\b(?:getenv|putenv|env|config|ini_set|ini_get)\s*\(|\$_[A-Z]+\b|\$argv\b/',
            'output' => '/\b(?:echo|print|printf|var_dump|error_log)\b/',
        ] as $label => $pattern) {
            $this->assertSame(0, preg_match($pattern, $code, $found), "$label: " . ($found[0] ?? ''));
        }
        $builder = (string) file_get_contents("$root/scripts/release/build-public-package.php");
        $this->assertStringNotContainsString('legal-ledger', $builder);
        $this->assertStringNotContainsString('LegalLedger', $builder);
    }

    // ------------------------------------------------------------------------------------- helpers

    /** A first activation whose attempt is recorded as not published. */
    private static function settledFailure(): array
    {
        $ledger = new SyntheticLegalLedger();
        $base = $ledger->baseline();
        $attempt = $ledger->publish('FIRST_ACTIVATION', $base['activePin'], $base['baseline'], null, null, false);

        return [$ledger, $base, $attempt, $ledger->notPublished($attempt['attempt'])];
    }

    private static function correctSource(SyntheticLegalLedger $ledger, string $record): void
    {
        $ledger->correct($record, 'provenance.source', 'synthetic-source', 'synthetic-source-2');
    }

    /** @param list<string> $suspended @param list<string> $standing */
    private function assertSuspension(SyntheticLegalLedger $ledger, array $suspended, array $standing): void
    {
        $actual = $ledger->check()['recorded_states']['suspended_sequences'];
        foreach ($suspended as $id) {
            $this->assertContains($ledger->sequence($id), $actual, "$id must be suspended");
        }
        foreach ($standing as $id) {
            $this->assertNotContains($ledger->sequence($id), $actual, "$id must stand");
        }
    }

    /**
     * Each case rewrites the record's verifier report as the verifier would print it, keeping every identity
     * consistent with the new bytes.
     */
    private function assertReportCases(SyntheticLegalLedger $ledger, string $record, array $cases): void
    {
        $sequence = $ledger->sequence($record);
        foreach ($cases as $label => [$reason, $mutate]) {
            $changed = clone $ledger;
            $changed->replaceEvidence($record, "report-$sequence", static function (string $s) use ($mutate): string {
                $report = json_decode($s, true);
                $mutate($report);

                return json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
            });
            $this->assertRejected($reason, $changed, $label);
        }
    }

    private static function withSourceMaster(array $identity, array $master): array
    {
        return ['document_key' => $identity['document_key'], 'version_id' => $identity['version_id'],
            'public_artifact' => $identity['public_artifact'], 'source_master' => $master, 'links' => $identity['links']];
    }

    /** The check with any single input replaced. */
    private function runCheck(SyntheticLegalLedger $ledger, ?array $files = null, ?string $anchor = null,
        ?string $head = null, ?string $domain = null, ?array $descriptors = null): array
    {
        return LegalLedgerCheck::check(
            $domain ?? $ledger->domain,
            $files ?? $ledger->recordFiles(),
            $anchor ?? $ledger->anchor(),
            $head ?? $ledger->head(),
            $descriptors ?? $ledger->descriptors(),
            $ledger->expander(),
        );
    }

    private function assertRejected(string $reason, SyntheticLegalLedger $ledger, string $label = ''): void
    {
        $this->assertFailure($reason, static fn () => $ledger->check(), $label);
    }

    private function assertFailure(string $reason, callable $call, string $label = ''): void
    {
        try {
            $call();
        } catch (LegalLedgerException $e) {
            $this->assertSame($reason, $e->reason, "$label (record {$e->sequence})");

            return;
        }
        $this->fail("$label: must be rejected with $reason");
    }
}

/**
 * A synthetic publication ledger held in memory. Records are plain arrays that a test may change; file names,
 * previous-record hashes, the anchor and the head are derived when the chain is serialized. This is a test
 * fixture only: the verified tools never create records, anchors or hashes.
 */
final class SyntheticLegalLedger
{
    public const FIRST_DAY = '2027-01-15';
    public const UPDATE_DAY = '2027-03-10';

    private const FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /** The files the offline verifier reports about itself, in its order. */
    private const VERIFIER_TOOLS = ['scripts/release/verify-legal-candidate.php',
        'scripts/release/legal-history-check.php', 'scripts/release/legal-package-check.php',
        'scripts/release/read-tar.php', 'app/Services/Legal/LegalArchiveException.php',
        'app/Services/Legal/LegalFragment.php', 'app/Services/Legal/LegalRegistry.php'];

    private const ASSETS = [
        'personal-data-policy' => 'documents/Policy_regarding_the_protection_and_processing_of_personal_data.pdf',
        'separate-services-terms' => 'documents/Public_offer_for_ticket_sales_and_hotel_bookings.pdf',
        'tour-product-terms' => 'documents/Public_offer_to_conclude_an_agreement_on_the_sale_of_a_tourism_product.pdf',
        'travel-memo-general' => 'documents/Reminder_for_those_traveling_abroad_general.pdf',
        'user-agreement' => 'documents/User_Agreement.pdf',
    ];

    /** @var list<array<string, mixed>> */
    public array $records = [];
    /** @var array<string, string> evidence file name => bytes */
    public array $files = [];
    /** @var array<string, array<string, array{id: string, bytes: string, links: array}>> */
    private array $approvals = [];
    /** @var array<string, list<array<string, string>>> */
    private array $activations = [];
    /** @var array<string, list<array<string, string>>> */
    private array $restrictions = [];
    /** @var array<string, array<string, mixed>> record id => what later records need to know */
    private array $meta = [];
    /** @var list<string> record type each record was appended with; it names the file */
    private array $types = [];
    private ?string $verifierDir = null;
    private int $tars = 0;

    public function __construct(public readonly string $domain = 'SYNTHETIC')
    {
    }

    /** Use real reports of the offline candidate verifier; TAR inputs are written into $dir. */
    public function useVerifier(string $dir): void
    {
        $this->verifierDir = $dir;
    }

    public static function commit(string $label): string
    {
        return sha1("synthetic commit $label");
    }

    public static function entry(string $name, string $bytes): array
    {
        return ['file' => $name, 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
    }

    // ------------------------------------------------------------------------------------- serialization

    public function count(): int
    {
        return count($this->records);
    }

    public function sequence(string $id): int
    {
        foreach ($this->records as $i => $record) {
            if ($record['record_id'] === $id) {
                return $i + 1;
            }
        }
        throw new \LogicException("unknown record $id");
    }

    public function lastOf(string $type): string
    {
        foreach (array_reverse($this->records) as $record) {
            if ($record['record_type'] === $type) {
                return $record['record_id'];
            }
        }
        throw new \LogicException("no $type record");
    }

    public function each(callable $change): void
    {
        foreach (array_keys($this->records) as $i) {
            $change($this->records[$i]);
        }
    }

    /** One record with the chain hash of everything before it. */
    public function encodeRecord(int $index): string
    {
        return array_values($this->recordFiles($index + 1))[$index];
    }

    /** @return array<string, string> */
    public function recordFiles(?int $limit = null): array
    {
        $files = [];
        $previous = LegalLedgerCheck::GENESIS;
        foreach (array_slice($this->records, 0, $limit) as $i => $record) {
            if (array_key_exists('previous_record_sha256', $record)) {
                $record['previous_record_sha256'] = $previous;
            }
            $bytes = json_encode($record, self::FLAGS) . "\n";
            $type = preg_replace('/^\d{4}-|\.json$/', '', $this->fileName($i));
            $files[sprintf('%04d-%s.json', $i + 1, $type)] = $bytes;
            $previous = hash('sha256', $bytes);
        }

        return $files;
    }

    public function head(): string
    {
        $files = $this->recordFiles();

        return hash('sha256', (string) end($files));
    }

    public function anchor(): string
    {
        return json_encode(['domain' => $this->domain, 'sequence' => $this->count(),
            'record_id' => $this->records[$this->count() - 1]['record_id'], 'head_sha256' => $this->head()], self::FLAGS) . "\n";
    }

    public function descriptors(): array
    {
        return array_map(static fn (string $bytes): array => ['bytes' => strlen($bytes),
            'sha256' => hash('sha256', $bytes), 'content' => $bytes], $this->files);
    }

    public function expander(): callable
    {
        return function (string $name, string $sha256, int $bytes): bool {
            $plain = gzdecode($this->files[$name]);

            return $plain !== false && strlen($plain) === $bytes && hash('sha256', $plain) === $sha256;
        };
    }

    public function check(): array
    {
        return LegalLedgerCheck::check($this->domain, $this->recordFiles(), $this->anchor(), $this->head(),
            $this->descriptors(), $this->expander());
    }

    /** The file keeps the type it was appended with, even if a test changes the record's own field. */
    private function fileName(int $index): string
    {
        return sprintf('%04d-%s.json', $index + 1, explode('/', $this->types[$index])[0]);
    }

    // ------------------------------------------------------------------------------------- records

    public function add(string $type, array $identity, array $links = [], array $evidence = [], ?string $id = null): string
    {
        $sequence = $this->count() + 1;
        $id ??= ($this->domain === 'SYNTHETIC' ? 'SYN-' : 'R-') . sprintf('%04d', $sequence) . '-' . $type;
        $accepted = [
            'ARTIFACT_APPROVAL' => 'owner', 'ACTIVATION_DECISION' => 'owner', 'RESTRICTION_DECISION' => 'owner',
            'PUBLICATION_AUTHORIZATION' => 'owner', 'REGISTRY_PIN' => 'independent-reviewer',
            'PREPARED_BASELINE' => 'independent-reviewer', 'EVIDENCE_ACCEPTANCE' => 'independent-reviewer',
            'PUBLICATION' => 'independent-reviewer',
        ][$type] ?? null;
        $this->types[$sequence - 1] = $type;
        $this->records[] = [
            'record_id' => $id,
            'sequence' => $sequence,
            'record_type' => $type,
            'domain' => $this->domain,
            'previous_record_sha256' => '',
            'recorded_date' => '2027-01-10',
            'recorded_by_role' => 'owner',
            'links' => $links,
            'evidence' => $evidence,
            'identity' => $identity,
            'provenance' => ['origin' => 'synthetic-fixture', 'derived_by_role' => 'owner',
                'method' => 'synthetic-measurement', 'source' => 'synthetic-source',
                'compared_with' => 'synthetic-earlier-records', 'accepted_by_role' => $accepted],
        ];

        return $id;
    }

    private static function link(string $relation, string $id): array
    {
        return ['relation' => $relation, 'record_id' => $id];
    }

    private function file(string $name, string $bytes): array
    {
        $this->files[$name] = $bytes;

        return self::entry($name, $bytes);
    }

    public function approve(string $key, string $version = 'rev-0001'): string
    {
        $page = $key === 'inquiry-consent-text';
        $bytes = $page
            ? "<h1>Synthetic consent $version</h1>\n<p>Read the <a href=\"%%LEGAL_LINK:POLICY%%\" target=\"_blank\""
                . " rel=\"noopener\">synthetic policy</a>.</p>\n"
            : "%PDF-1.4\n% synthetic placeholder for $key $version\n%%EOF\n";
        $links = [];
        $relations = [];
        if ($page) {
            $links = [['placeholder' => 'POLICY', 'document_key' => 'personal-data-policy', 'version_id' => $version]];
            $relations = [self::link('artifact_link_target', $this->approvals['personal-data-policy'][$version]['id']
                ?? 'SYN-NOWHERE')];
        }
        $id = $this->add('ARTIFACT_APPROVAL', [
            'document_key' => $key,
            'version_id' => $version,
            'public_artifact' => ['content_type' => $page ? 'text/html' : 'application/pdf', 'bytes' => strlen($bytes),
                'sha256' => hash('sha256', $bytes)],
            'links' => $links,
        ], $relations, [$this->file('artifact-' . ($this->count() + 1) . '.bin', $bytes)]);
        $this->approvals[$key][$version] = ['id' => $id, 'bytes' => $bytes, 'links' => $links];

        return $id;
    }

    public function approvalId(string $key, string $version): string
    {
        return $this->approvals[$key][$version]['id'];
    }

    public function activate(string $key, string $version = 'rev-0001', string $date = self::FIRST_DAY,
        bool $register = true): string
    {
        $id = ($this->domain === 'SYNTHETIC' ? 'SYN-' : 'R-') . sprintf('%04d', $this->count() + 1) . '-ACTIVATION_DECISION';
        $this->add('ACTIVATION_DECISION',
            ['document_key' => $key, 'version_id' => $version, 'reference' => $id, 'effective_from' => $date],
            [self::link('subject_artifact', $this->approvalId($key, $version))],
            [$this->file('decision-' . ($this->count() + 1) . '.txt', "synthetic activation $id\n")], $id);
        if ($register) {
            $this->activations[$key][] = ['version_id' => $version, 'reference' => $id, 'effective_from' => $date];
        }

        return $id;
    }

    public function restrict(string $key, string $version): string
    {
        $id = ($this->domain === 'SYNTHETIC' ? 'SYN-' : 'R-') . sprintf('%04d', $this->count() + 1) . '-RESTRICTION_DECISION';
        $this->add('RESTRICTION_DECISION', ['document_key' => $key, 'version_id' => $version, 'reference' => $id],
            [self::link('subject_artifact', $this->approvalId($key, $version))],
            [$this->file('decision-' . ($this->count() + 1) . '.txt', "synthetic restriction $id\n")], $id);
        $this->restrictions[$key][] = ['version_id' => $version, 'reference' => $id];

        return $id;
    }

    /** @return array{0: string, 1: list<string>, 2: array<string, string>} registry bytes, constituents, package files */
    private function registry(bool $prepared): array
    {
        $documents = [];
        $constituents = [];
        $package = ['artisan' => "placeholder\n"];
        foreach (LegalRegistry::DOCUMENT_KEYS as $key) {
            $page = $key === 'inquiry-consent-text';
            $versions = [];
            foreach ($this->approvals[$key] as $version => $approval) {
                if ($prepared && $version !== 'rev-0001') {
                    continue;
                }
                $type = $page ? 'text/html' : 'application/pdf';
                $path = LegalRegistry::artifactPath($key, $version, $type);
                $versions[] = ['version_id' => $version, 'locked' => true, 'approval_reference' => $approval['id'],
                    'content_type' => $type, 'path' => $path, 'sha256' => hash('sha256', $approval['bytes']),
                    'bytes' => strlen($approval['bytes']), 'links' => $approval['links']];
                $constituents[] = $approval['id'];
                $package['resources/legal-archive/' . $path] = $approval['bytes'];
            }
            $activations = $prepared ? [] : ($this->activations[$key] ?? []);
            $restrictions = $prepared ? [] : ($this->restrictions[$key] ?? []);
            $constituents = array_merge($constituents, array_column($activations, 'reference'),
                array_column($restrictions, 'reference'));
            if (! $page) {
                $current = $activations === [] ? 'rev-0001' : $activations[array_key_last($activations)]['version_id'];
                $package['public/' . self::ASSETS[$key]] = $this->approvals[$key][$current]['bytes'];
            }
            $documents[] = [
                'key' => $key,
                'surface' => $page
                    ? ['type' => 'page', 'route_name' => 'personal_data_consent.info']
                    : ['type' => 'public-file', 'asset_path' => self::ASSETS[$key], 'repository_path' => 'public/' . self::ASSETS[$key]],
                'versions' => $versions,
                'activations' => $activations,
                'restrictions' => $restrictions,
            ];
        }
        $raw = json_encode(['format' => 1, 'hash_algorithm' => 'sha256', 'documents' => $documents], self::FLAGS) . "\n";
        $package['resources/legal-archive/registry.json'] = $raw;

        return [$raw, $constituents, $package];
    }

    public function pin(string $state, ?string $commit = null): string
    {
        $commit ??= self::commit('active');
        [$raw, $constituents, $package] = $this->registry($state === 'PREPARED');
        $n = $this->count() + 1;
        $id = $this->add('REGISTRY_PIN',
            ['state' => $state, 'registry_sha256' => hash('sha256', $raw), 'registry_bytes' => strlen($raw), 'commit' => $commit],
            array_map(static fn (string $c): array => self::link('constituent', $c), $constituents),
            [$this->file("registry-$n.json", $raw), $this->file("review-$n.txt", "synthetic pin review $n\n")]);
        $this->meta[$id] = ['state' => $state, 'registry' => hash('sha256', $raw), 'commit' => $commit, 'package' => $package];

        return $id;
    }

    /** Approvals, decisions, both pins and the prepared baseline of the first activation. */
    public function baseline(): array
    {
        $this->approve('personal-data-policy');
        foreach (['inquiry-consent-text', 'separate-services-terms', 'tour-product-terms', 'travel-memo-general',
            'user-agreement'] as $key) {
            $this->approve($key);
        }
        // One isolated evidence commit for the PREPARED pin and its baseline.
        $commit = self::commit('evidence');
        $preparedPin = $this->pin('PREPARED', $commit);
        [$tar, $report] = $this->preparedEvidence($preparedPin, $commit);
        $n = $this->count() + 1;
        $baseline = $this->add('PREPARED_BASELINE', [
            'commit' => $commit, 'tree' => self::commit('tree'), 'tar_sha256' => hash('sha256', $tar),
            'tar_bytes' => strlen($tar), 'prefix' => 'synthetic-prepared/',
            'producer' => ['blob_id' => self::commit('producer'), 'sha256' => hash('sha256', 'synthetic producer')],
            'verifier_report_sha256' => hash('sha256', $report),
        ], [self::link('registry_pin', $preparedPin)],
            [$this->file("prepared-$n.tar", $tar), $this->file("report-$n.json", $report)]);
        $this->meta[$baseline] = ['commit' => $commit, 'tar' => $tar, 'registry' => $this->meta[$preparedPin]['registry']];

        foreach (LegalRegistry::DOCUMENT_KEYS as $key) {
            $this->activate($key);
        }
        $activePin = $this->pin('ACTIVE');

        return ['preparedPin' => $preparedPin, 'baseline' => $baseline, 'activePin' => $activePin];
    }

    /** Policy and consent rev-0002, activated on the update day, and the resulting ACTIVE pin. */
    public function updatedPin(): string
    {
        $this->approve('personal-data-policy', 'rev-0002');
        $this->approve('inquiry-consent-text', 'rev-0002');
        $this->activate('personal-data-policy', 'rev-0002', self::UPDATE_DAY);
        $this->activate('inquiry-consent-text', 'rev-0002', self::UPDATE_DAY);

        return $this->pin('ACTIVE', self::commit('update'));
    }

    public function candidate(string $kind, string $pin, string $baseline, ?string $commit = null): string
    {
        $commit ??= $this->meta[$pin]['commit'];
        $identity = ['kind' => $kind, 'commit' => $commit, 'tree' => self::commit('tree')];
        if ($kind !== 'REBUILD') {
            $identity['publication_date'] = $kind === 'FIRST_ACTIVATION' ? self::FIRST_DAY : self::UPDATE_DAY;
        }
        $id = $this->add('CANDIDATE', $identity,
            [self::link('registry_pin', $pin), self::link('baseline', $baseline)]);
        $this->meta[$id] = $identity + ['pin' => $pin, 'baseline' => $baseline];

        return $id;
    }

    public function package(string $candidate): string
    {
        $c = $this->meta[$candidate];
        $pin = $this->meta[$c['pin']];
        $n = $this->count() + 1;
        $short = substr($c['commit'], 0, 12);
        // The package of one candidate is the same package every time it is verified.
        [$tar, $report] = $this->packageEvidence($candidate);
        $gzip = (string) gzencode($tar, 9);
        $listing = "commit {$c['commit']}\nfiles 1\nlegal_archive ACTIVE\nlegal_registry_sha256 {$pin['registry']}\nartisan\n";
        $checksum = hash('sha256', $gzip) . "  avilona-public-$short.tar.gz\n";
        $output = "OK commit={$c['commit']} files=1 bytes=" . strlen($gzip) . ' sha256=' . hash('sha256', $gzip)
            . " legal_archive=ACTIVE legal_registry_sha256={$pin['registry']}\n/synthetic/out/avilona-public-$short.tar.gz\n";
        $verifier = json_decode($report, true)['tools'];
        $tool = static fn (string $path, ?string $sha256 = null): array => ['path' => $path,
            'blob_id' => self::commit($path), 'sha256' => $sha256 ?? hash('sha256', "synthetic tool $path")];
        $tools = [$tool('scripts/release/build-public-package.php')];
        foreach ($verifier['sha256'] as $path => $sha256) {
            $tools[] = $tool($path, $sha256);
        }
        $tools[] = $tool('scripts/release/legal-build-stage.php');
        $identity = [
            'tar_sha256' => hash('sha256', $tar), 'tar_bytes' => strlen($tar),
            'gzip_sha256' => hash('sha256', $gzip), 'gzip_bytes' => strlen($gzip), 'prefix' => "avilona-public-$short/",
            'listing_sha256' => hash('sha256', $listing), 'checksum_sha256' => hash('sha256', $checksum),
            'build_output_sha256' => hash('sha256', $output), 'verifier_report_sha256' => hash('sha256', $report),
            'tools' => $tools,
            'php_version' => $verifier['php'], 'git_version' => '2.51.0',
        ];
        $id = $this->add('PACKAGE_VERIFICATION', $identity, [self::link('candidate', $candidate)], [
            $this->file("gzip-$n.tar.gz", $gzip), $this->file("listing-$n.txt", $listing),
            $this->file("checksum-$n.sha256", $checksum), $this->file("output-$n.txt", $output),
            $this->file("report-$n.json", $report),
        ]);
        $this->meta[$id] = ['candidate' => $candidate, 'tar' => $tar, 'gzip' => hash('sha256', $gzip)];

        return $id;
    }

    /** Change one evidence file of a record and keep every recorded identity consistent with the new bytes. */
    public function replaceEvidence(string $record, string $stem, callable $change): void
    {
        $index = $this->sequence($record) - 1;
        foreach ($this->records[$index]['evidence'] as $i => $entry) {
            if (pathinfo($entry['file'], PATHINFO_FILENAME) === $stem || str_starts_with($entry['file'], "$stem.")) {
                $bytes = $change($this->files[$entry['file']]);
                if ($bytes === $this->files[$entry['file']]) {
                    throw new \LogicException("the change of $stem changed nothing");
                }
                $old = $entry['sha256'];
                $this->records[$index]['evidence'][$i] = $this->file($entry['file'], $bytes);
                foreach ($this->records[$index]['identity'] as $field => $value) {
                    if ($value === $old) {
                        $this->records[$index]['identity'][$field] = hash('sha256', $bytes);
                    }
                }

                return;
            }
        }
        throw new \LogicException("no evidence $stem");
    }

    /** Turn a package record into a different (still self-consistent) package. */
    public function replacePackageBytes(string $package): void
    {
        $index = $this->sequence($package) - 1;
        $sequence = $index + 1;
        $this->replaceEvidence($package, "gzip-$sequence", static fn (string $g): string => (string) gzencode(
            gzdecode($g) . str_repeat("\0", 512), 9));
        $gzip = $this->files["gzip-$sequence.tar.gz"];
        $this->records[$index]['identity']['gzip_bytes'] = strlen($gzip);
    }

    public function acceptance(string $package, string $result = 'accepted'): string
    {
        $n = $this->count() + 1;
        $id = $this->add('EVIDENCE_ACCEPTANCE',
            ['result' => $result, 'limitations' => 'synthetic', 'gzip_sha256' => $this->meta[$package]['gzip']],
            [self::link('package', $package)], [$this->file("acceptance-$n.txt", "synthetic acceptance $n\n")]);
        $this->meta[$id] = ['package' => $package] + $this->meta[$package];

        return $id;
    }

    public function authorization(string $acceptance, ?string $date = null): string
    {
        $m = $this->meta[$acceptance];
        $candidate = $this->meta[$m['candidate']];
        $n = $this->count() + 1;
        $id = $this->add('PUBLICATION_AUTHORIZATION', [
            'registry_sha256' => $this->meta[$candidate['pin']]['registry'], 'gzip_sha256' => $m['gzip'],
            'authorization_date' => $date ?? $candidate['publication_date'] ?? self::UPDATE_DAY,
        ], [self::link('evidence_acceptance', $acceptance)],
            [$this->file("authorization-$n.txt", "synthetic authorization $n\n")]);
        $this->meta[$id] = $m;

        return $id;
    }

    public function attempt(string $authorization): string
    {
        $m = $this->meta[$authorization];
        $date = $this->meta[$m['candidate']]['publication_date'] ?? self::UPDATE_DAY;
        $id = $this->add('PUBLICATION_ATTEMPT', [
            'gzip_sha256' => $m['gzip'], 'target' => 'synthetic-target',
            'deployment_authorization' => ['reference' => 'SYN-DEPLOY-' . ($this->count() + 1), 'gzip_sha256' => $m['gzip'],
                'target' => 'synthetic-target', 'date' => $date],
        ], [self::link('publication_authorization', $authorization)]);
        $this->meta[$id] = $m;

        return $id;
    }

    public function publication(string $attempt): string
    {
        $m = $this->meta[$attempt];
        $candidate = $this->meta[$m['candidate']];
        $n = $this->count() + 1;
        $live = "synthetic live evidence $n\n";
        $id = $this->add('PUBLICATION', [
            'gzip_sha256' => $m['gzip'], 'registry_sha256' => $this->meta[$candidate['pin']]['registry'],
            'exposure_date' => $candidate['publication_date'] ?? self::UPDATE_DAY,
            'live_evidence_sha256' => hash('sha256', $live),
        ], [self::link('attempt', $attempt)], [$this->file("live-$n.txt", $live)]);
        $this->meta[$id] = ['commit' => $candidate['commit'], 'tar' => $m['tar'],
            'registry' => $this->meta[$candidate['pin']]['registry'], 'pin' => $candidate['pin']];

        return $id;
    }

    public function uncertain(string $attempt): string
    {
        $n = $this->count() + 1;

        return $this->add('OUTCOME_UNCERTAIN', ['known' => 'synthetic known', 'unknown' => 'synthetic unknown'],
            [self::link('attempt', $attempt)], [$this->file("outcome-$n.txt", "synthetic uncertainty $n\n")]);
    }

    public function notPublished(string $attempt): string
    {
        $n = $this->count() + 1;

        return $this->add('NOT_PUBLISHED', [
            'exposure_start_utc' => '2027-01-15T09:00:00Z', 'exposure_end_utc' => '2027-01-15T10:00:00Z',
            'evidence_start_utc' => '2027-01-15T09:00:00Z', 'evidence_end_utc' => '2027-01-15T10:00:00Z',
        ], [self::link('attempt', $attempt)], [$this->file("outcome-$n.txt", "synthetic non-publication $n\n")]);
    }

    public function abandon(string $candidate): string
    {
        $n = $this->count() + 1;

        return $this->add('ABANDONMENT', ['reason' => 'synthetic reason'], [self::link('candidate', $candidate)],
            [$this->file("abandonment-$n.txt", "synthetic abandonment $n\n")]);
    }

    public function correct(string $target, string $field, string $old, string $new): string
    {
        $n = $this->count() + 1;

        return $this->add('CORRECTION',
            ['field' => $field, 'old_value' => $old, 'new_value' => $new, 'reason' => 'synthetic reason'],
            [self::link('corrects', $target)], [$this->file("correction-$n.txt", "synthetic correction $n\n")]);
    }

    /** Candidate through publication; without $complete the attempt stays without an outcome. */
    public function publish(string $kind, string $pin, string $baseline, ?string $commit = null,
        ?string $authorizationDate = null, bool $complete = true): array
    {
        $ids = ['candidate' => $this->candidate($kind, $pin, $baseline, $commit)];
        $ids['package'] = $this->package($ids['candidate']);
        $ids['acceptance'] = $this->acceptance($ids['package']);
        $ids['authorization'] = $this->authorization($ids['acceptance'], $authorizationDate);
        $ids['attempt'] = $this->attempt($ids['authorization']);
        if ($complete) {
            $ids['publication'] = $this->publication($ids['attempt']);
        }

        return $ids;
    }

    public function published(): array
    {
        $base = $this->baseline();

        return $base + $this->publish('FIRST_ACTIVATION', $base['activePin'], $base['baseline']);
    }

    // ------------------------------------------------------------------------------------- verifier evidence

    /** @return array{0: string, 1: string} prepared TAR and report */
    private function preparedEvidence(string $pin, string $commit): array
    {
        $package = $this->meta[$pin]['package'];
        if ($this->verifierDir === null) {
            $tar = "synthetic prepared TAR $commit\n";

            return [$tar, self::report('prepared', null,
                ['candidate' => self::reportSide('PREPARED', $this->meta[$pin]['registry'], $tar, $commit)])];
        }
        $tar = self::tar($package, $commit, 'synthetic-prepared/');

        return [$tar, $this->verify('prepared', $this->side('candidate', $tar, 'synthetic-prepared/',
            $this->meta[$pin]['registry'], $commit), self::FIRST_DAY)];
    }

    /** @return array{0: string, 1: string} package TAR and verifier report */
    private function packageEvidence(string $candidate): array
    {
        $c = $this->meta[$candidate];
        $pin = $this->meta[$c['pin']];
        $baseline = $this->meta[$c['baseline']];
        $command = ['FIRST_ACTIVATION' => 'first-activation', 'UPDATE' => 'update', 'REBUILD' => 'rebuild'][$c['kind']];
        $date = $c['publication_date'] ?? null;
        $prefix = 'avilona-public-' . substr($c['commit'], 0, 12) . '/';

        if ($this->verifierDir === null) {
            $tar = "synthetic package TAR {$c['commit']} {$pin['registry']}\n";

            return [$tar, self::report($command, $date, [
                'baseline' => self::reportSide($c['kind'] === 'FIRST_ACTIVATION' ? 'PREPARED' : 'ACTIVE',
                    $baseline['registry'], $baseline['tar'], $baseline['commit']),
                'candidate' => self::reportSide('ACTIVE', $pin['registry'], $tar, $c['commit']),
            ])];
        }
        $tar = self::tar($pin['package'], $c['commit'], $prefix);
        $baselinePrefix = $c['kind'] === 'FIRST_ACTIVATION'
            ? 'synthetic-prepared/' : 'avilona-public-' . substr($baseline['commit'], 0, 12) . '/';
        $options = $this->side('baseline', $baseline['tar'], $baselinePrefix, $baseline['registry'], $baseline['commit'])
            + $this->side('candidate', $tar, $prefix, $pin['registry'], $c['commit']);
        if ($date !== null) {
            $options['publication-date'] = $date;
        }

        return [$tar, $this->verify($command, $options, $date ?? self::UPDATE_DAY)];
    }

    /** One side block in the member order of the offline verifier. */
    private static function reportSide(string $state, string $registry, string $tar, string $commit): array
    {
        return ['state' => $state] + ($state === 'PREPARED' ? ['releasable' => false] : [])
            + ['registry_sha256' => $registry, 'tar_sha256' => hash('sha256', $tar), 'commit' => $commit,
                'artifacts' => 6, 'public_files' => 5];
    }

    private static function report(string $command, ?string $date, array $sides): string
    {
        $report = ['result' => 'verified', 'command' => $command, 'authorizes_release' => false];
        if ($command !== 'prepared') {
            $report['moscow_date'] = $date ?? self::UPDATE_DAY;
        }
        if ($date !== null) {
            $report['publication_date'] = $date;
        }
        $report += $sides;
        if ($command !== 'prepared') {
            $report['history'] = ['appended_versions' => 0, 'appended_activations' => 0, 'appended_restrictions' => 0];
        }
        $hashes = [];
        foreach (self::VERIFIER_TOOLS as $path) {
            $hashes[$path] = hash('sha256', "synthetic tool $path");
        }
        $report['tools'] = ['php' => '8.5.12', 'sha256' => $hashes];

        return json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    private function side(string $side, string $tar, string $prefix, string $registry, string $commit): array
    {
        $file = $this->verifierDir . DIRECTORY_SEPARATOR . (++$this->tars) . '.tar';
        file_put_contents($file, $tar);

        return ["$side-tar" => $file, "$side-prefix" => $prefix, "$side-tar-sha256" => hash('sha256', $tar),
            "$side-registry-sha256" => $registry, "$side-commit" => $commit];
    }

    private function verify(string $command, array $options, string $day): string
    {
        $arguments = [$command];
        foreach ($options as $name => $value) {
            $arguments[] = "--$name=$value";
        }
        $outcome = \LegalCandidateVerifier::run($arguments, new \DateTimeImmutable($day . 'T12:00:00+03:00'));
        if ($outcome['exit'] !== 0) {
            throw new \LogicException('the offline verifier rejected the synthetic evidence: ' . $outcome['output']);
        }

        return $outcome['output'];
    }

    /** A git-archive-like TAR: commit comment, prefix directory, directories, then files. */
    private static function tar(array $files, string $commit, string $prefix): string
    {
        $dirs = [];
        foreach (array_keys($files) as $path) {
            $parts = explode('/', $path);
            array_pop($parts);
            $dir = '';
            foreach ($parts as $part) {
                $dir = $dir === '' ? $part : "$dir/$part";
                $dirs[$dir] = true;
            }
        }
        ksort($dirs, SORT_STRING);
        ksort($files, SORT_STRING);
        $header = static function (string $name, int $size, string $type, string $split = ''): string {
            $h = str_pad($name, 100, "\0") . sprintf('%07o', $type === '5' ? 0775 : 0664) . "\0"
                . sprintf('%07o', 0) . "\0" . sprintf('%07o', 0) . "\0" . sprintf('%011o', $size) . "\0"
                . sprintf('%011o', 1764000000) . "\0" . '        ' . $type . str_repeat("\0", 100) . "ustar\0" . '00'
                . str_pad('root', 32, "\0") . str_pad('root', 32, "\0") . sprintf('%07o', 0) . "\0"
                . sprintf('%07o', 0) . "\0" . str_pad($split, 155, "\0") . str_repeat("\0", 12);

            return substr_replace($h, sprintf('%07o', array_sum(unpack('C*', $h))) . "\0", 148, 8);
        };
        $padding = static fn (int $size): string => str_repeat("\0", (512 - $size % 512) % 512);
        $entry = static function (string $path, ?string $bytes) use ($prefix, $header, $padding): string {
            $full = $prefix . $path . ($bytes === null && $path !== '' ? '/' : '');
            $type = $bytes === null ? '5' : '0';
            $size = strlen((string) $bytes);
            if (strlen($full) <= 100) {
                return $header($full, $size, $type) . $bytes . $padding($size);
            }
            $cut = strrpos(substr(rtrim($full, '/'), 0, 156), '/');

            return $header(substr($full, $cut + 1), $size, $type, substr($full, 0, $cut)) . $bytes . $padding($size);
        };

        $record = ' comment=' . $commit . "\n";
        $record = (strlen($record) + 2) . $record;
        $body = $header('pax_global_header', strlen($record), 'g') . $record . $padding(strlen($record));
        $body .= $entry('', null);
        foreach (array_keys($dirs) as $dir) {
            $body .= $entry($dir, null);
        }
        foreach ($files as $path => $bytes) {
            $body .= $entry($path, $bytes);
        }
        $total = strlen($body) + 1024;

        return $body . str_repeat("\0", 1024 + (10240 - $total % 10240) % 10240);
    }
}
