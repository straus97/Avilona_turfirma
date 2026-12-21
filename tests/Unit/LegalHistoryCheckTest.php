<?php

namespace Tests\Unit;

use App\Services\Legal\LegalArchiveException;
use App\Services\Legal\LegalRegistry;
use LegalHistoryCheck;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/scripts/release/legal-history-check.php';

/**
 * NOV-PUBLIC-LEGAL-01 S1-B / B1b-V: registry history and date rules (scripts/release/legal-history-check.php).
 * Pure PHPUnit, no application boot. All registry data is synthetic: hashes are derived from placeholder
 * strings, references are invented and the dates are not publication dates.
 */
class LegalHistoryCheckTest extends TestCase
{
    private const FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    private const ASSETS = [
        'personal-data-policy' => 'documents/Policy_regarding_the_protection_and_processing_of_personal_data.pdf',
        'separate-services-terms' => 'documents/Public_offer_for_ticket_sales_and_hotel_bookings.pdf',
        'tour-product-terms' => 'documents/Public_offer_to_conclude_an_agreement_on_the_sale_of_a_tourism_product.pdf',
        'travel-memo-general' => 'documents/Reminder_for_those_traveling_abroad_general.pdf',
        'user-agreement' => 'documents/User_Agreement.pdf',
    ];

    private const FIRST_DAY = '2027-01-15';
    private const UPDATE_DAY = '2027-03-10';
    private const CONSENT = 0;
    private const POLICY = 1;
    private const UA = 5;

    // ------------------------------------------------------------------------------------- first activation

    public function test_a_valid_first_activation_is_accepted(): void
    {
        $this->assertSame(
            ['appended_versions' => 0, 'appended_activations' => 6, 'appended_restrictions' => 0],
            LegalHistoryCheck::firstActivation(self::encode(self::prepared()), self::encode(self::active()), self::FIRST_DAY, self::FIRST_DAY)
        );
    }

    public function test_first_activation_requires_a_prepared_baseline_and_an_active_candidate(): void
    {
        $prepared = self::encode(self::prepared());
        $active = self::encode(self::active());
        $mixed = self::prepared();
        $mixed['documents'][self::UA]['activations'] = self::active()['documents'][self::UA]['activations'];
        $mixed = self::encode($mixed);

        $first = static fn (string $b, string $c): callable => static fn () => LegalHistoryCheck::firstActivation($b, $c, self::FIRST_DAY, self::FIRST_DAY);
        $this->assertRejected('registry_not_prepared', $first($active, $active), 'active baseline');
        $this->assertRejected('registry_activation', $first($prepared, $prepared), 'prepared candidate');
        $this->assertRejected('registry_not_prepared', $first($active, $prepared), 'swapped roles: the baseline is checked first');
        $this->assertRejected('registry_not_prepared', $first($mixed, $active), 'mixed baseline');
        $this->assertRejected('registry_activation', $first($prepared, $mixed), 'mixed candidate');
    }

    public function test_first_activation_changes_no_version_record(): void
    {
        $cases = [
            'approval reference' => fn (array &$d) => $d['documents'][self::UA]['versions'][0]['approval_reference'] = 'SYN-APR-OTHER',
            'hash' => fn (array &$d) => $d['documents'][self::UA]['versions'][0]['sha256'] = hash('sha256', 'other'),
            'size' => fn (array &$d) => $d['documents'][self::UA]['versions'][0]['bytes'] = 1201,
            'linked documents' => fn (array &$d) => $d['documents'][self::CONSENT]['versions'][0]['links'][] =
                ['placeholder' => 'TERMS', 'document_key' => 'user-agreement', 'version_id' => 'rev-0001'],
            'additional version' => function (array &$d): void {
                $d['documents'][self::UA]['versions'][] = self::version('user-agreement', 2);
                $d['documents'][self::UA]['activations'][] = self::activation(2, 'SYN-ACT-UA-2', self::FIRST_DAY);
            },
        ];
        foreach ($cases as $label => $mutate) {
            $candidate = self::active();
            $mutate($candidate);
            LegalRegistry::parse(self::encode($candidate)); // each candidate is a valid registry on its own
            $this->assertRejected('history_versions', fn () => LegalHistoryCheck::firstActivation(
                self::encode(self::prepared()), self::encode($candidate), self::FIRST_DAY, self::FIRST_DAY), $label);
        }
    }

    public function test_first_activation_has_exactly_one_activation_and_no_restriction(): void
    {
        $check = fn (array $candidate) => fn () => LegalHistoryCheck::firstActivation(
            self::encode(self::prepared()), self::encode($candidate), self::FIRST_DAY, self::FIRST_DAY);

        // With one version per document these are already impossible in a valid registry.
        $missing = self::active();
        $missing['documents'][self::UA]['activations'] = [];
        $this->assertRejected('registry_activation', $check($missing), 'missing activation');
        $additional = self::active();
        $additional['documents'][self::UA]['activations'][] = self::activation(1, 'SYN-ACT-UA-2', self::FIRST_DAY);
        $this->assertRejected('registry_activation', $check($additional), 'additional activation');
        $restricted = self::active();
        $restricted['documents'][self::UA]['restrictions'][] = self::restriction(1, 'SYN-RES-UA-1');
        $this->assertRejected('registry_current_restricted', $check($restricted), 'restriction present');

        $dates = self::active();
        $dates['documents'][self::UA]['activations'][0]['effective_from'] = '2027-01-14';
        $this->assertRejected('history_date_shared', $check($dates), 'different activation dates');
    }

    // ------------------------------------------------------------------------------------- update

    public function test_a_valid_append_only_update_is_accepted_and_old_dates_are_preserved(): void
    {
        $this->assertSame(
            ['appended_versions' => 2, 'appended_activations' => 2, 'appended_restrictions' => 0],
            $this->update(self::active(), self::second(self::active()))
        );
    }

    public function test_a_restriction_only_update_is_accepted_on_the_publication_day(): void
    {
        $baseline = self::second(self::active());
        $candidate = $baseline;
        $candidate['documents'][self::POLICY]['restrictions'][] = self::restriction(1, 'SYN-RES-POLICY-1');

        $this->assertSame(['appended_versions' => 0, 'appended_activations' => 0, 'appended_restrictions' => 1],
            $this->update($baseline, $candidate));
        $this->assertRejected('history_date_not_today', fn () => LegalHistoryCheck::update(
            self::encode($baseline), self::encode($candidate), '2027-03-09', self::UPDATE_DAY));
    }

    public function test_forward_reactivation_of_an_earlier_unrestricted_version_is_accepted(): void
    {
        $baseline = self::second(self::active());

        $this->assertSame(['appended_versions' => 0, 'appended_activations' => 2, 'appended_restrictions' => 0],
            $this->update($baseline, self::reactivateFirst($baseline)));
    }

    public function test_published_versions_cannot_be_edited_or_removed(): void
    {
        $edits = [
            'hash' => ['sha256', hash('sha256', 'rewritten')],
            'size' => ['bytes', 1201],
            'approval reference' => ['approval_reference', 'SYN-APR-REWRITTEN'],
        ];
        foreach ($edits as $label => [$field, $value]) {
            $candidate = self::second(self::active());
            $candidate['documents'][self::POLICY]['versions'][0][$field] = $value;
            $this->assertUpdateRejected('history_versions', self::active(), $candidate, $label);
        }

        $link = self::second(self::active());
        $link['documents'][self::CONSENT]['versions'][0]['links'][] =
            ['placeholder' => 'TERMS', 'document_key' => 'user-agreement', 'version_id' => 'rev-0001'];
        $this->assertUpdateRejected('history_versions', self::active(), $link, 'linked documents of a published version');

        $this->assertUpdateRejected('history_versions', self::second(self::active()), self::active(), 'removed version');

        // The registry validator requires rev-0001.. in sequence, so a reordering never reaches the comparison.
        $reordered = self::second(self::active());
        $reordered['documents'][self::POLICY]['versions'] = array_reverse($reordered['documents'][self::POLICY]['versions']);
        $this->assertUpdateRejected('registry_version_id', self::second(self::active()), $reordered, 'reordered versions');
    }

    public function test_published_activations_cannot_be_removed_reordered_or_rewritten(): void
    {
        $baseline = self::reactivateFirst(self::second(self::active()));

        $removed = self::second(self::active());
        $this->assertUpdateRejected('history_activations', $baseline, $removed, 'removed activation');

        $rewritten = $baseline;
        $rewritten['documents'][self::UA]['activations'][0]['reference'] = 'SYN-ACT-REWRITTEN';
        $this->assertUpdateRejected('history_activations', $baseline, $rewritten, 'rewritten reference');

        $redated = $baseline;
        $redated['documents'][self::UA]['activations'][0]['effective_from'] = '2027-01-14';
        $this->assertUpdateRejected('history_activations', $baseline, $redated, 'rewritten date');

        $reordered = $baseline;
        $entries = &$reordered['documents'][self::POLICY]['activations'];
        [$entries[0]['reference'], $entries[2]['reference']] = [$entries[2]['reference'], $entries[0]['reference']];
        unset($entries);
        $this->assertUpdateRejected('history_activations', $baseline, $reordered, 'exchanged records');
    }

    public function test_published_restrictions_cannot_be_removed_changed_or_reordered(): void
    {
        $baseline = self::third(self::second(self::active()));
        $baseline['documents'][self::POLICY]['restrictions'] = [
            self::restriction(1, 'SYN-RES-POLICY-1'),
            self::restriction(2, 'SYN-RES-POLICY-2'),
        ];

        $removed = $baseline;
        array_pop($removed['documents'][self::POLICY]['restrictions']);
        $changed = $baseline;
        $changed['documents'][self::POLICY]['restrictions'][0]['reference'] = 'SYN-RES-REWRITTEN';
        $reordered = $baseline;
        $reordered['documents'][self::POLICY]['restrictions'] = array_reverse($baseline['documents'][self::POLICY]['restrictions']);

        foreach (['removed' => $removed, 'changed' => $changed, 'reordered' => $reordered] as $label => $candidate) {
            $this->assertUpdateRejected('history_restrictions', $baseline, $candidate, $label);
        }
    }

    public function test_no_newly_appended_activation_may_name_a_restricted_version(): void
    {
        // Published: rev-0003 is current, rev-0001 restricted.
        $published = self::third(self::second(self::active()));
        $published['documents'][self::POLICY]['restrictions'][] = self::restriction(1, 'SYN-RES-POLICY-1');

        // The restricted version returns for one activation and is superseded again: the registry validator
        // accepts this because the final current version is unrestricted.
        $intermediate = $published;
        $intermediate['documents'][self::POLICY]['activations'][] = self::activation(1, 'SYN-ACT-POLICY-4', self::UPDATE_DAY);
        $intermediate['documents'][self::POLICY]['activations'][] = self::activation(3, 'SYN-ACT-POLICY-5', self::UPDATE_DAY);
        LegalRegistry::parse(self::encode($intermediate));
        $this->assertUpdateRejected('history_restricted_activation', $published, $intermediate, 'restricted intermediate activation');

        $sameUpdate = self::third(self::second(self::active()));
        $sameUpdate['documents'][self::POLICY]['activations'][] = self::activation(1, 'SYN-ACT-POLICY-4', self::UPDATE_DAY);
        $sameUpdate['documents'][self::POLICY]['activations'][] = self::activation(3, 'SYN-ACT-POLICY-5', self::UPDATE_DAY);
        $sameUpdate['documents'][self::POLICY]['restrictions'][] = self::restriction(1, 'SYN-RES-POLICY-1');
        LegalRegistry::parse(self::encode($sameUpdate));
        $this->assertUpdateRejected('history_restricted_activation', self::third(self::second(self::active())), $sameUpdate,
            'restricted in the same update');

        // A version added, activated, superseded and restricted within one update.
        $new = self::third(self::second(self::active()));
        $new['documents'][self::POLICY]['restrictions'][] = self::restriction(2, 'SYN-RES-POLICY-2');
        LegalRegistry::parse(self::encode($new));
        $this->assertUpdateRejected('history_restricted_activation', self::active(), $new, 'new restricted version');

        $current = $published;
        $current['documents'][self::POLICY]['activations'][] = self::activation(1, 'SYN-ACT-POLICY-4', self::UPDATE_DAY);
        $this->assertUpdateRejected('registry_current_restricted', $published, $current, 'restricted version made current');
    }

    public function test_update_state_and_unchanged_registry_are_rejected(): void
    {
        $this->assertUpdateRejected('history_unchanged', self::active(), self::active(), 'unchanged');
        $this->assertUpdateRejected('registry_activation', self::prepared(), self::active(), 'prepared baseline');
        $this->assertUpdateRejected('registry_activation', self::active(), self::prepared(), 'prepared candidate');
    }

    // ------------------------------------------------------------------------------------- rebuild

    public function test_a_rebuild_keeps_identical_bytes_and_historical_dates(): void
    {
        $registry = self::encode(self::second(self::active()));
        $unchanged = ['appended_versions' => 0, 'appended_activations' => 0, 'appended_restrictions' => 0];

        $this->assertSame($unchanged, LegalHistoryCheck::rebuild($registry, $registry, '2028-06-01'), 'no equality with today');
        $this->assertSame($unchanged, LegalHistoryCheck::rebuild($registry, $registry, self::UPDATE_DAY), 'activation today');
        $this->assertRejected('history_date_future', fn () => LegalHistoryCheck::rebuild($registry, $registry, '2027-03-09'));
    }

    public function test_a_changed_registry_is_not_a_rebuild(): void
    {
        $baseline = self::encode(self::active());
        $candidate = self::encode(self::second(self::active()));

        $this->assertRejected('history_rebuild_changed', fn () => LegalHistoryCheck::rebuild($baseline, $candidate, self::UPDATE_DAY));
        $this->assertRejected('registry_activation', fn () => LegalHistoryCheck::rebuild(
            self::encode(self::prepared()), self::encode(self::prepared()), self::UPDATE_DAY), 'prepared');
    }

    // ------------------------------------------------------------------------------------- dates

    public function test_publication_day_commands_reject_every_other_date(): void
    {
        $prepared = self::encode(self::prepared());
        $active = self::encode(self::active());
        $second = self::encode(self::second(self::active()));

        foreach ([
            'first activation' => [fn (string $p, string $t) => LegalHistoryCheck::firstActivation($prepared, $active, $p, $t), self::FIRST_DAY],
            'update' => [fn (string $p, string $t) => LegalHistoryCheck::update($active, $second, $p, $t), self::UPDATE_DAY],
        ] as $label => [$check, $effective]) {
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $effective, new \DateTimeZone('UTC'));
            $before = $day->modify('-1 day')->format('Y-m-d');
            $after = $day->modify('+1 day')->format('Y-m-d');

            foreach (['2027-02-30', '2027-13-01', '27-01-15', '2027-1-15', ''] as $invalid) {
                $this->assertRejected('history_date_invalid', fn () => $check($invalid, $effective), "$label: approved $invalid");
                $this->assertRejected('history_date_invalid', fn () => $check($effective, $invalid), "$label: today $invalid");
            }
            $this->assertRejected('history_date_not_today', fn () => $check($effective, $after), "$label: publication postponed");
            $this->assertRejected('history_date_not_today', fn () => $check($after, $effective), "$label: approved for tomorrow");
            $this->assertRejected('history_date_future', fn () => $check($before, $before), "$label: future activation");
            $this->assertRejected('history_date_mismatch', fn () => $check($after, $after), "$label: past activation");
        }
    }

    public function test_a_future_dated_activation_is_rejected_even_when_it_is_already_published(): void
    {
        $baseline = self::active();
        $baseline['documents'][self::UA]['activations'][0]['effective_from'] = '2027-05-01';
        $candidate = $baseline;
        $candidate['documents'][self::POLICY]['versions'][] = self::version('personal-data-policy', 2);
        $candidate['documents'][self::POLICY]['activations'][] = self::activation(2, 'SYN-ACT-POLICY-2', self::UPDATE_DAY);
        $candidate['documents'][self::CONSENT]['versions'][] = self::version('inquiry-consent-text', 2);
        $candidate['documents'][self::CONSENT]['activations'][] = self::activation(2, 'SYN-ACT-CONSENT-2', self::UPDATE_DAY);

        $this->assertUpdateRejected('history_date_future', $baseline, $candidate, 'published future date');
    }

    // ------------------------------------------------------------------------------------- source boundary

    public function test_the_history_check_is_pure_and_unwired(): void
    {
        $root = dirname(__DIR__, 2);
        $source = (string) file_get_contents("$root/scripts/release/legal-history-check.php");
        $code = (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $source);

        foreach ([
            'includes' => '/\b(?:require|require_once|include|include_once)\b/',
            'files' => '/\b(?:fopen|fread|fwrite|file|file_get_contents|file_put_contents|file_exists|is_file|is_dir|filetype|hash_file|glob|scandir|unlink|rename|mkdir|tempnam|tmpfile)\s*\(/',
            'clock' => '/\b(?:time|date|gmdate|mktime|strtotime|microtime|hrtime)\s*\(|\bDateTime|\bCarbon|\bnow\b/i',
            'process and network' => '/\b(?:proc_open|popen|exec|shell_exec|system|passthru|curl_\w+|fsockopen|stream_socket_\w+)\s*\(|`/',
            'environment' => '/\b(?:getenv|putenv|env|config|ini_set|ini_get)\s*\(|\$_[A-Z]+\b|\$argv\b/',
            'output' => '/\b(?:echo|print|printf|var_dump|error_log)\b/',
        ] as $label => $pattern) {
            $this->assertSame(0, preg_match($pattern, $code, $found), "$label: " . ($found[0] ?? ''));
        }
        $builder = (string) file_get_contents("$root/scripts/release/build-public-package.php");
        $this->assertStringNotContainsString('legal-history-check', $builder);
        $this->assertStringNotContainsString('LegalHistoryCheck', $builder);
    }

    // ------------------------------------------------------------------------------------- assertions

    private function update(array $baseline, array $candidate): array
    {
        return LegalHistoryCheck::update(self::encode($baseline), self::encode($candidate), self::UPDATE_DAY, self::UPDATE_DAY);
    }

    private function assertUpdateRejected(string $reason, array $baseline, array $candidate, string $label): void
    {
        $this->assertRejected($reason, fn () => $this->update($baseline, $candidate), $label);
    }

    private function assertRejected(string $reason, callable $check, string $label = ''): void
    {
        try {
            $check();
        } catch (LegalArchiveException $e) {
            $this->assertSame($reason, $e->reason, "$label: " . $e->getMessage());

            return;
        }
        $this->fail("$label: must be rejected with $reason");
    }

    // ------------------------------------------------------------------------------------- fixtures

    private static function encode(array $data): string
    {
        return json_encode($data, self::FLAGS) . "\n";
    }

    /** Six documents, one synthetic rev-0001 each, activated on the first day. */
    private static function active(): array
    {
        $documents = [[
            'key' => 'inquiry-consent-text',
            'surface' => ['type' => 'page', 'route_name' => 'personal_data_consent.info'],
            'versions' => [self::version('inquiry-consent-text', 1)],
            'activations' => [self::activation(1, 'SYN-ACT-CONSENT-1', self::FIRST_DAY)],
            'restrictions' => [],
        ]];
        foreach (self::ASSETS as $key => $asset) {
            $documents[] = [
                'key' => $key,
                'surface' => ['type' => 'public-file', 'asset_path' => $asset, 'repository_path' => 'public/' . $asset],
                'versions' => [self::version($key, 1)],
                'activations' => [self::activation(1, "SYN-ACT-$key-1", self::FIRST_DAY)],
                'restrictions' => [],
            ];
        }

        return ['format' => 1, 'hash_algorithm' => 'sha256', 'documents' => $documents];
    }

    private static function prepared(): array
    {
        $data = self::active();
        foreach (array_keys($data['documents']) as $i) {
            $data['documents'][$i]['activations'] = [];
        }

        return $data;
    }

    /** Appends policy rev-0002 and a consent rev-0002 linking it, activated on the update day. */
    private static function second(array $data): array
    {
        return self::appendRevision($data, 2, self::UPDATE_DAY);
    }

    private static function third(array $data): array
    {
        return self::appendRevision($data, 3, self::UPDATE_DAY);
    }

    private static function appendRevision(array $data, int $n, string $day): array
    {
        $data['documents'][self::POLICY]['versions'][] = self::version('personal-data-policy', $n);
        $data['documents'][self::POLICY]['activations'][] = self::activation($n, "SYN-ACT-POLICY-$n", $day);
        $data['documents'][self::CONSENT]['versions'][] = self::version('inquiry-consent-text', $n);
        $data['documents'][self::CONSENT]['activations'][] = self::activation($n, "SYN-ACT-CONSENT-$n", $day);

        return $data;
    }

    private static function reactivateFirst(array $data): array
    {
        $data['documents'][self::POLICY]['activations'][] = self::activation(1, 'SYN-ACT-POLICY-BACK', self::UPDATE_DAY);
        $data['documents'][self::CONSENT]['activations'][] = self::activation(1, 'SYN-ACT-CONSENT-BACK', self::UPDATE_DAY);

        return $data;
    }

    private static function version(string $key, int $n): array
    {
        $id = sprintf('rev-%04d', $n);
        $page = $key === 'inquiry-consent-text';

        return [
            'version_id' => $id,
            'locked' => true,
            'approval_reference' => "SYN-APR-$n",
            'content_type' => $page ? LegalRegistry::CONTENT_HTML : LegalRegistry::CONTENT_PDF,
            'path' => "versions/$key/$id/" . ($page ? 'fragment.html' : 'document.pdf'),
            'sha256' => hash('sha256', "synthetic $key $id"),
            'bytes' => $page ? 900 : 1200,
            'links' => $page ? [['placeholder' => 'POLICY', 'document_key' => 'personal-data-policy', 'version_id' => $id]] : [],
        ];
    }

    private static function activation(int $n, string $reference, string $date): array
    {
        return ['version_id' => sprintf('rev-%04d', $n), 'reference' => $reference, 'effective_from' => $date];
    }

    private static function restriction(int $n, string $reference): array
    {
        return ['version_id' => sprintf('rev-%04d', $n), 'reference' => $reference];
    }
}
