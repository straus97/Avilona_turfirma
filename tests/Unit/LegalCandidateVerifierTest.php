<?php

namespace Tests\Unit;

use App\Services\Legal\LegalRegistry;
use LegalCandidateVerifier;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/scripts/release/verify-legal-candidate.php';

/**
 * NOV-PUBLIC-LEGAL-01 S1-B / B1b-V: offline candidate verification (scripts/release/verify-legal-candidate.php).
 * Pure PHPUnit, no application boot. Every archive is a synthetic TAR built here (synthetic "PDF" bytes, a
 * synthetic fragment, invented references and dates) in an owned temporary directory outside the repository.
 * The subprocess test runs the script itself with the running PHP binary.
 */
class LegalCandidateVerifierTest extends TestCase
{
    private const PREFIX = 'avilona-public-synthetic';
    private const ARCHIVE = 'resources/legal-archive';
    private const CONSENT = 'inquiry-consent-text';
    private const FIRST_DAY = '2027-01-15';
    private const UPDATE_DAY = '2027-03-10';
    private const FIRST_COMMIT = 'fedcba9876543210fedcba9876543210fedcba98';
    private const SECOND_COMMIT = '0123456789abcdef0123456789abcdef01234567';
    private const ASSETS = [
        'personal-data-policy' => 'documents/Policy_regarding_the_protection_and_processing_of_personal_data.pdf',
        'separate-services-terms' => 'documents/Public_offer_for_ticket_sales_and_hotel_bookings.pdf',
        'tour-product-terms' => 'documents/Public_offer_to_conclude_an_agreement_on_the_sale_of_a_tourism_product.pdf',
        'travel-memo-general' => 'documents/Reminder_for_those_traveling_abroad_general.pdf',
        'user-agreement' => 'documents/User_Agreement.pdf',
    ];

    private ?string $dir = null;
    /** @var list<string> */
    private array $created = [];

    protected function tearDown(): void
    {
        foreach ($this->created as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if ($this->dir !== null && is_dir($this->dir)) {
            rmdir($this->dir);
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------------------------- accepted evidence

    public function test_prepared_verification_is_reported_as_prepared_and_not_releasable(): void
    {
        $side = $this->side('candidate', self::preparedFiles());

        [$exit, $report] = $this->verify('prepared', $side, '2030-01-01T00:00:00Z');

        $this->assertSame(0, $exit);
        $this->assertSame('verified', $report['result']);
        $this->assertFalse($report['authorizes_release']);
        $this->assertSame(['result', 'command', 'authorizes_release', 'candidate', 'tools'], array_keys($report));
        $this->assertSame('PREPARED', $report['candidate']['state']);
        $this->assertFalse($report['candidate']['releasable']);
        $this->assertSame($side['candidate-registry-sha256'], $report['candidate']['registry_sha256']);
        $this->assertSame($side['candidate-tar-sha256'], $report['candidate']['tar_sha256']);
        $this->assertSame(self::FIRST_COMMIT, $report['candidate']['commit']);
        $this->assertSame(6, $report['candidate']['artifacts']);
        $this->assertSame(5, $report['candidate']['public_files']);
    }

    public function test_the_report_identifies_the_loaded_tools(): void
    {
        [, $report] = $this->verify('prepared', $this->side('candidate', self::preparedFiles()), '2027-01-15T12:00:00Z');

        $this->assertSame(PHP_VERSION, $report['tools']['php']);
        $this->assertSame([
            'scripts/release/verify-legal-candidate.php',
            'scripts/release/legal-history-check.php',
            'scripts/release/legal-package-check.php',
            'scripts/release/read-tar.php',
            'app/Services/Legal/LegalArchiveException.php',
            'app/Services/Legal/LegalFragment.php',
            'app/Services/Legal/LegalRegistry.php',
        ], array_keys($report['tools']['sha256']));
        foreach ($report['tools']['sha256'] as $path => $hash) {
            $this->assertSame(hash_file('sha256', dirname(__DIR__, 2) . '/' . $path), $hash, $path);
        }
    }

    public function test_a_valid_first_activation_is_verified(): void
    {
        $options = $this->side('baseline', self::preparedFiles())
            + $this->side('candidate', self::files(self::firstPlan()), self::SECOND_COMMIT)
            + ['publication-date' => self::FIRST_DAY];

        [$exit, $report] = $this->verify('first-activation', $options, self::FIRST_DAY . 'T09:00:00+03:00');

        $this->assertSame(0, $exit, json_encode($report));
        $this->assertFalse($report['authorizes_release']);
        $this->assertSame(self::FIRST_DAY, $report['moscow_date']);
        $this->assertSame(self::FIRST_DAY, $report['publication_date']);
        $this->assertSame('PREPARED', $report['baseline']['state']);
        $this->assertFalse($report['baseline']['releasable']);
        $this->assertSame('ACTIVE', $report['candidate']['state']);
        $this->assertArrayNotHasKey('releasable', $report['candidate']);
        $this->assertSame(['appended_versions' => 0, 'appended_activations' => 6, 'appended_restrictions' => 0], $report['history']);
    }

    public function test_valid_updates_are_verified(): void
    {
        $first = self::firstPlan();
        $second = self::updatePlan($first);
        $restriction = $second;
        $restriction['restrictions']['personal-data-policy'] = [['rev-0001', 'SYN-RES-POLICY-1']];
        $reactivation = $second;
        $reactivation['activations']['personal-data-policy'][] = ['rev-0001', 'SYN-ACT-POLICY-BACK', self::UPDATE_DAY];
        $reactivation['activations'][self::CONSENT][] = ['rev-0001', 'SYN-ACT-CONSENT-BACK', self::UPDATE_DAY];

        foreach ([
            'appended version' => [$first, $second, [2, 2, 0]],
            'restriction only' => [$second, $restriction, [0, 0, 1]],
            'forward reactivation' => [$second, $reactivation, [0, 2, 0]],
        ] as $label => [$old, $new, $counts]) {
            [$exit, $report] = $this->verify('update', $this->pair($old, $new) + ['publication-date' => self::UPDATE_DAY],
                self::UPDATE_DAY . 'T12:00:00+03:00');

            $this->assertSame(0, $exit, "$label: " . json_encode($report));
            $this->assertFalse($report['authorizes_release'], $label);
            $this->assertSame($counts, array_values($report['history']), $label);
        }
    }

    public function test_a_rebuild_with_identical_legal_records_is_verified_for_another_commit_and_archive(): void
    {
        $published = self::files(self::firstPlan());
        $rebuilt = $published + ['app/unrelated.php' => "<?php\n"];
        $options = $this->side('baseline', $published) + $this->side('candidate', $rebuilt, self::SECOND_COMMIT);
        $this->assertNotSame($options['baseline-tar-sha256'], $options['candidate-tar-sha256']);

        [$exit, $report] = $this->verify('rebuild', $options, '2029-06-01T12:00:00Z');

        $this->assertSame(0, $exit, json_encode($report));
        $this->assertFalse($report['authorizes_release']);
        $this->assertSame('2029-06-01', $report['moscow_date']);
        $this->assertArrayNotHasKey('publication_date', $report);
        $this->assertSame($report['baseline']['registry_sha256'], $report['candidate']['registry_sha256']);
    }

    public function test_the_calendar_date_is_moscow_time_whatever_the_process_or_input_timezone(): void
    {
        $options = $this->pair(self::firstPlan(), self::firstPlan());
        $activation = $this->side('baseline', self::preparedFiles())
            + $this->side('candidate', self::files(self::firstPlan()))
            + ['publication-date' => self::FIRST_DAY];

        $timezone = date_default_timezone_get();
        try {
            foreach (['UTC', 'Pacific/Kiritimati', 'America/Adak', 'Europe/Moscow'] as $zone) {
                date_default_timezone_set($zone);
                // 2027-01-15 00:00:00 and 23:59:59 in Moscow, expressed in other offsets.
                foreach (['2027-01-14T21:00:00Z', '2027-01-15T20:59:59Z', '2027-01-15T10:59:59-10:00'] as $instant) {
                    $this->assertSame(0, $this->verify('first-activation', $activation, $instant)[0], "$zone $instant");
                }
                $this->assertRejected('history_date_not_today', null, 'first-activation', $activation, '2027-01-14T20:59:59Z');
                $this->assertRejected('history_date_not_today', null, 'first-activation', $activation, '2027-01-15T21:00:00Z');
                $this->assertSame(0, $this->verify('rebuild', $options, '2027-01-14T21:00:00Z')[0], $zone);
                $this->assertRejected('history_date_future', null, 'rebuild', $options, '2027-01-14T20:59:59Z');
            }
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    // ------------------------------------------------------------------------------------- usage

    public function test_usage_errors_exit_2_with_bounded_diagnostics_that_echo_no_value(): void
    {
        $valid = [];
        foreach (['baseline', 'candidate'] as $side) {
            $valid += [
                "$side-tar" => 'SECRET-path.tar',
                "$side-prefix" => 'SECRET-prefix/',
                "$side-tar-sha256" => str_repeat('a', 64),
                "$side-registry-sha256" => str_repeat('b', 64),
                "$side-commit" => self::FIRST_COMMIT,
            ];
        }
        $valid['publication-date'] = self::FIRST_DAY;
        $update = array_merge(['update'], self::arguments($valid));
        $with = static fn (string $name, string $value): array => array_merge(['update'], self::arguments([$name => $value] + $valid));
        $without = $valid;
        unset($without['candidate-commit']);

        $cases = [
            'no arguments' => ['usage_command', []],
            'unknown command' => ['usage_command', ['SECRET-command']],
            'command case' => ['usage_command', ['Update']],
            'unknown option' => ['usage_unknown_option', array_merge($update, ['--secret-option=SECRET'])],
            'uppercase option name' => ['usage_argument', array_merge($update, ['--SECRET=1'])],
            'loose registry input' => ['usage_unknown_option', array_merge($update, ['--candidate-registry=SECRET.json'])],
            'clock override' => ['usage_unknown_option', array_merge($update, ['--today=2027-01-15'])],
            'clock override 2' => ['usage_unknown_option', array_merge($update, ['--now=2027-01-15'])],
            'skip option' => ['usage_unknown_option', array_merge($update, ['--skip-date-check=1'])],
            'force flag' => ['usage_argument', array_merge($update, ['--force'])],
            'positional' => ['usage_argument', array_merge($update, ['SECRET-positional'])],
            'space separated' => ['usage_argument', ['prepared', '--candidate-tar', 'SECRET.tar']],
            'repeated' => ['usage_duplicate_option', array_merge($update, ['--candidate-commit=' . self::FIRST_COMMIT])],
            'missing' => ['usage_missing_option', array_merge(['update'], self::arguments($without))],
            'empty' => ['usage_empty_option', $with('candidate-tar', '')],
            'publication date for rebuild' => ['usage_option_not_for_command',
                array_merge(['rebuild'], self::arguments($valid))],
            'baseline for prepared' => ['usage_option_not_for_command', array_merge(['prepared'], self::arguments($valid))],
            'uppercase hash' => ['usage_invalid_value', $with('candidate-tar-sha256', str_repeat('A', 64))],
            'short hash' => ['usage_invalid_value', $with('baseline-registry-sha256', str_repeat('a', 63))],
            'long hash' => ['usage_invalid_value', $with('baseline-tar-sha256', str_repeat('a', 65))],
            'short commit' => ['usage_invalid_value', $with('candidate-commit', substr(self::FIRST_COMMIT, 0, 12))],
            '41-digit commit' => ['usage_invalid_value', $with('candidate-commit', self::FIRST_COMMIT . 'a')],
            'uppercase commit' => ['usage_invalid_value', $with('baseline-commit', strtoupper(self::FIRST_COMMIT))],
            'prefix without slash' => ['usage_invalid_value', $with('candidate-prefix', 'SECRET')],
            'prefix traversal' => ['usage_invalid_value', $with('candidate-prefix', '../SECRET/')],
            'absolute prefix' => ['usage_invalid_value', $with('candidate-prefix', '/SECRET/')],
            'impossible date' => ['usage_invalid_value', $with('publication-date', '2027-02-30')],
            'date format' => ['usage_invalid_value', $with('publication-date', '15.01.2027')],
            'php stream' => ['usage_invalid_value', $with('candidate-tar', 'php://stdin')],
            'data stream' => ['usage_invalid_value', $with('candidate-tar', 'data:text/plain,SECRET')],
            'compression wrapper' => ['usage_invalid_value', $with('candidate-tar', 'compress.zlib://SECRET.gz')],
            'UNC path' => ['usage_invalid_value', $with('baseline-tar', '\\\\SECRET\\share\\a.tar')],
            'forward-slash UNC' => ['usage_invalid_value', $with('baseline-tar', '//SECRET/share/a.tar')],
            'control character' => ['usage_invalid_value', $with('candidate-tar', "SECRET\0.tar")],
        ];

        foreach ($cases as $label => [$reason, $arguments]) {
            $outcome = LegalCandidateVerifier::run($arguments, new \DateTimeImmutable('2027-01-15T12:00:00Z'));
            $report = json_decode($outcome['output'], true, 16, JSON_THROW_ON_ERROR);

            $this->assertSame(2, $outcome['exit'], $label);
            $this->assertSame('usage_error', $report['result'], $label);
            $this->assertSame($reason, $report['reason'], $label);
            $this->assertFalse($report['authorizes_release'], $label);
            $this->assertStringNotContainsString('SECRET', $outcome['output'], $label);
            $this->assertLessThan(300, strlen($outcome['output']), $label);
        }
    }

    public function test_a_64_digit_commit_id_is_accepted(): void
    {
        $commit = str_repeat('ab', 32);

        [$exit, $report] = $this->verify('prepared', $this->side('candidate', self::preparedFiles(), $commit), '2027-01-15T12:00:00Z');

        $this->assertSame(0, $exit, json_encode($report));
        $this->assertSame($commit, $report['candidate']['commit']);
    }

    // ------------------------------------------------------------------------------------- binding and archives

    public function test_every_pin_and_binding_is_checked_on_each_side(): void
    {
        $valid = $this->pair(self::firstPlan(), self::firstPlan());
        $this->assertSame(0, $this->verify('rebuild', $valid, '2029-01-01T00:00:00Z')[0]);

        foreach (['baseline', 'candidate'] as $side) {
            foreach ([
                'pin_tar_mismatch' => ["$side-tar-sha256" => str_repeat('0', 64)],
                'pin_registry_mismatch' => ["$side-registry-sha256" => str_repeat('0', 64)],
                'commit_mismatch' => ["$side-commit" => str_repeat('1', 40)],
                'tar_prefix' => ["$side-prefix" => 'avilona-public-other/'],
            ] as $reason => $override) {
                $this->assertRejected($reason, $side, 'rebuild', $override + $valid);
            }
            $anonymous = $this->side($side, self::files(self::firstPlan()), null);
            $anonymous["$side-commit"] = self::FIRST_COMMIT;
            $this->assertRejected('commit_missing', $side, 'rebuild', $anonymous + $valid);
        }
    }

    public function test_swapped_archive_roles_are_rejected(): void
    {
        $options = $this->pair(self::firstPlan(), self::updatePlan(self::firstPlan()))
            + ['publication-date' => self::UPDATE_DAY];
        $now = self::UPDATE_DAY . 'T12:00:00+03:00';
        $this->assertSame(0, $this->verify('update', $options, $now)[0]);

        $files = $options;
        [$files['baseline-tar'], $files['candidate-tar']] = [$files['candidate-tar'], $files['baseline-tar']];
        $this->assertRejected('pin_tar_mismatch', 'baseline', 'update', $files, $now);

        $sides = ['publication-date' => self::UPDATE_DAY];
        foreach ($options as $name => $value) {
            $sides[strtr($name, ['baseline-' => 'candidate-', 'candidate-' => 'baseline-'])] ??= $value;
        }
        $this->assertRejected('history_versions', null, 'update', $sides, $now);

        $activation = $this->side('baseline', self::files(self::firstPlan()))
            + $this->side('candidate', self::preparedFiles())
            + ['publication-date' => self::FIRST_DAY];
        $this->assertRejected('registry_not_prepared', 'baseline', 'first-activation', $activation, self::FIRST_DAY . 'T12:00:00+03:00');
    }

    public function test_unusable_inputs_are_rejected_on_each_side(): void
    {
        $valid = $this->pair(self::firstPlan(), self::firstPlan());
        $tar = (string) file_get_contents($valid['candidate-tar']);
        $corrupt = $tar;
        $corrupt[2 * 512 + 3] = $corrupt[2 * 512 + 3] === 'a' ? 'b' : 'a';

        foreach (['baseline', 'candidate'] as $side) {
            $this->assertRejected('input_not_regular_file', $side, 'rebuild',
                ["$side-tar" => $this->dir . DIRECTORY_SEPARATOR . 'absent.tar'] + $valid);
            $this->assertRejected('input_not_regular_file', $side, 'rebuild', ["$side-tar" => $this->dir] + $valid);
            foreach ([
                'input_compressed' => (string) gzencode($tar),
                'tar_header_checksum' => $corrupt,
                'tar_truncated' => substr($tar, 0, 2 * 512 + 100),
                'tar_termination' => '',
            ] as $reason => $bytes) {
                // Pinned to the damaged bytes themselves: the archive is rejected for what it is.
                $this->assertRejected($reason, $side, 'rebuild',
                    ["$side-tar" => $this->write($bytes), "$side-tar-sha256" => hash('sha256', $bytes)] + $valid);
            }
        }
    }

    public function test_a_file_that_cannot_be_read_is_rejected(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('relies on the mandatory file locking of Windows');
        }
        $options = $this->side('candidate', self::preparedFiles());
        $lock = fopen($options['candidate-tar'], 'c+b');
        $this->assertTrue(flock($lock, LOCK_EX));
        try {
            $this->assertRejected('input_unreadable', 'candidate', 'prepared', $options);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function test_archive_content_is_verified_on_each_side(): void
    {
        $files = self::files(self::firstPlan());
        $registry = self::ARCHIVE . '/registry.json';
        $archived = self::ARCHIVE . '/versions/user-agreement/rev-0001/document.pdf';
        $public = 'public/documents/User_Agreement.pdf';

        $missing = $files;
        unset($missing[$registry]);
        $artifact = $files;
        $artifact[$archived] = strtoupper($artifact[$archived]);
        $size = $files;
        $size[$archived] .= "\n";
        $drift = $files;
        $drift[$public] = strrev($drift[$public]);

        $valid = $this->pair(self::firstPlan(), self::firstPlan());
        foreach (['baseline', 'candidate'] as $side) {
            foreach ([
                ['package_registry_missing', $missing, ''],
                ['tar_duplicate', $files, self::entry($registry, $files[$registry])],
                ['package_artifact_mismatch', $artifact, ''],
                ['package_artifact_mismatch', $size, ''],
                ['package_public_mismatch', $drift, ''],
            ] as [$reason, $content, $extra]) {
                $bytes = self::tar($content, $valid["$side-commit"], $extra);
                $this->assertRejected($reason, $side, 'rebuild',
                    ["$side-tar" => $this->write($bytes), "$side-tar-sha256" => hash('sha256', $bytes)] + $valid);
            }
        }
    }

    public function test_the_registry_state_must_fit_the_command(): void
    {
        $active = self::files(self::firstPlan());
        $prepared = self::preparedFiles();
        $mixedPlan = self::firstPlan();
        $mixedPlan['activations']['user-agreement'] = [];
        $mixed = self::files($mixedPlan);
        $date = ['publication-date' => self::FIRST_DAY];

        $this->assertRejected('registry_not_prepared', 'candidate', 'prepared', $this->side('candidate', $active));
        $this->assertRejected('registry_not_prepared', 'candidate', 'prepared', $this->side('candidate', $mixed));
        $this->assertRejected('registry_activation', 'baseline', 'rebuild',
            $this->side('baseline', $prepared) + $this->side('candidate', $active));
        $this->assertRejected('registry_activation', 'candidate', 'update',
            $this->side('baseline', $active) + $this->side('candidate', $prepared) + $date);
        $this->assertRejected('registry_not_prepared', 'baseline', 'first-activation',
            $this->side('baseline', $mixed) + $this->side('candidate', $active) + $date);
        $this->assertRejected('registry_activation', 'candidate', 'first-activation',
            $this->side('baseline', $prepared) + $this->side('candidate', $mixed) + $date);
    }

    // ------------------------------------------------------------------------------------- history over verified bytes

    public function test_first_activation_history_rules_apply_to_archives_that_verify_on_their_own(): void
    {
        $baseline = $this->side('baseline', self::preparedFiles());
        $now = self::FIRST_DAY . 'T12:00:00+03:00';
        $check = fn (string $reason, array $plan) => $this->assertRejected($reason, null, 'first-activation',
            $baseline + $this->side('candidate', self::files($plan)) + ['publication-date' => self::FIRST_DAY], $now);

        $bytes = self::firstPlan();
        $bytes['artifacts']['user-agreement']['rev-0001'] = self::pdf('user-agreement', 'replaced');
        $check('history_versions', $bytes);

        $reference = self::firstPlan();
        $reference['approvals']['user-agreement']['rev-0001'] = 'SYN-APR-OTHER';
        $check('history_versions', $reference);

        $added = self::firstPlan();
        $added['artifacts']['user-agreement']['rev-0002'] = self::pdf('user-agreement', 'rev-0002');
        $added['activations']['user-agreement'][] = ['rev-0002', 'SYN-ACT-UA-2', self::FIRST_DAY];
        $check('history_versions', $added);

        $dates = self::firstPlan();
        $dates['activations']['user-agreement'][0][2] = '2027-01-14';
        $check('history_date_shared', $dates);

        $restricted = self::firstPlan();
        $restricted['restrictions']['user-agreement'] = [['rev-0001', 'SYN-RES-UA-1']];
        $this->assertRejected('registry_current_restricted', 'candidate', 'first-activation',
            $baseline + $this->side('candidate', self::files($restricted)) + ['publication-date' => self::FIRST_DAY], $now);
    }

    public function test_update_rebuild_and_date_rules_apply_to_verified_bytes(): void
    {
        $first = self::firstPlan();
        $second = self::updatePlan($first);
        $published = $second;
        $published['restrictions']['personal-data-policy'] = [['rev-0001', 'SYN-RES-POLICY-1']];
        $reactivated = $published;
        $reactivated['activations']['personal-data-policy'][] = ['rev-0001', 'SYN-ACT-POLICY-BACK', self::UPDATE_DAY];
        $reactivated['activations']['personal-data-policy'][] = ['rev-0002', 'SYN-ACT-POLICY-AGAIN', self::UPDATE_DAY];
        $rewritten = $second;
        $rewritten['activations']['user-agreement'][0][1] = 'SYN-ACT-REWRITTEN';

        $date = ['publication-date' => self::UPDATE_DAY];
        $now = self::UPDATE_DAY . 'T12:00:00+03:00';
        $this->assertRejected('history_restricted_activation', null, 'update', $this->pair($published, $reactivated) + $date, $now);
        $this->assertRejected('history_activations', null, 'update', $this->pair($first, $rewritten) + $date, $now);
        $this->assertRejected('history_unchanged', null, 'update', $this->pair($first, $first) + $date, $now);
        $this->assertRejected('history_rebuild_changed', null, 'rebuild', $this->pair($first, $second), $now);
        $this->assertRejected('history_date_future', null, 'rebuild', $this->pair($second, $second), '2027-03-09T12:00:00+03:00');
        $this->assertRejected('history_date_not_today', null, 'update', $this->pair($first, $second) + $date, '2027-03-11T12:00:00+03:00');
        $this->assertRejected('history_date_mismatch', null, 'update',
            $this->pair($first, $second) + ['publication-date' => '2027-03-11'], '2027-03-11T12:00:00+03:00');
        $this->assertRejected('history_date_future', null, 'update',
            $this->pair($first, $second) + ['publication-date' => '2027-03-09'], '2027-03-09T12:00:00+03:00');
    }

    // ------------------------------------------------------------------------------------- script and boundary

    public function test_the_script_writes_only_standard_output_and_exits_0_1_or_2(): void
    {
        $valid = $this->side('candidate', self::preparedFiles());
        $cases = [
            [0, 'verified', array_merge(['prepared'], self::arguments($valid))],
            [1, 'rejected', array_merge(['prepared'], self::arguments(['candidate-tar-sha256' => str_repeat('0', 64)] + $valid))],
            [2, 'usage_error', ['prepared']],
        ];
        foreach ($cases as [$exit, $result, $arguments]) {
            [$code, $stdout, $stderr] = self::execute($arguments);

            $this->assertSame($exit, $code, $stdout . $stderr);
            $this->assertSame('', $stderr);
            $report = json_decode($stdout, true, 16, JSON_THROW_ON_ERROR);
            $this->assertSame($result, $report['result']);
            $this->assertFalse($report['authorizes_release']);
            $this->assertStringNotContainsString(basename($this->dir), $stdout, 'no private path');
            $this->assertStringNotContainsString('synthetic', $stdout, 'no document text');
        }
    }

    public function test_the_script_has_no_write_process_network_environment_or_boot_access(): void
    {
        $root = dirname(__DIR__, 2);
        $source = (string) file_get_contents("$root/scripts/release/verify-legal-candidate.php");
        $code = (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $source);

        foreach ([
            'writes' => '/\b(?:fwrite|fputs|file_put_contents|unlink|rename|copy|mkdir|rmdir|touch|tempnam|tmpfile|gzopen)\s*\(/',
            'process' => '/\b(?:proc_open|popen|exec|shell_exec|system|passthru|pcntl_\w+)\s*\(|`/',
            'network' => '/\b(?:curl_\w+|fsockopen|pfsockopen|stream_socket_\w+|mail)\s*\(/',
            'environment' => '/\b(?:getenv|putenv|env|config|getopt|parse_ini_file)\s*\(|\$_(?:ENV|SERVER|GET|POST|REQUEST|COOKIE)\b/',
            'application boot' => '~vendor/autoload|bootstrap/app|Illuminate~',
            'other clock reads' => '/\b(?:time|date|gmdate|mktime|strtotime|microtime|hrtime|date_create\w*)\s*\(|\bCarbon\b|\bnow\s*\(/',
        ] as $label => $pattern) {
            $this->assertSame(0, preg_match($pattern, $code, $found), "$label: " . ($found[0] ?? ''));
        }
        $this->assertSame(1, substr_count($code, "new DateTimeImmutable('now')"), 'the clock is read once');
        $this->assertSame(1, substr_count($code, 'new DateTimeImmutable'));
        $this->assertSame(1, substr_count($code, 'fopen('), 'one direct read handle');
        $this->assertStringContainsString("fopen(\$path, 'rb')", $code);

        $builder = (string) file_get_contents("$root/scripts/release/build-public-package.php");
        $this->assertStringNotContainsString('verify-legal-candidate', $builder);
        $this->assertStringNotContainsString('LegalCandidateVerifier', $builder);
    }

    // ------------------------------------------------------------------------------------- invocation helpers

    /** @return array{0: int, 1: array<string, mixed>} */
    private function verify(string $command, array $options, string $instant): array
    {
        $outcome = LegalCandidateVerifier::run(array_merge([$command], self::arguments($options)), new \DateTimeImmutable($instant));

        return [$outcome['exit'], json_decode($outcome['output'], true, 16, JSON_THROW_ON_ERROR)];
    }

    private function assertRejected(string $reason, ?string $side, string $command, array $options, string $instant = '2029-01-01T00:00:00Z'): void
    {
        [$exit, $report] = $this->verify($command, $options, $instant);
        $label = "$command $reason";

        $this->assertSame(1, $exit, "$label: " . json_encode($report));
        $this->assertSame('rejected', $report['result'], $label);
        $this->assertSame($reason, $report['reason'], $label);
        $this->assertSame($side, $report['side'] ?? null, $label);
        $this->assertFalse($report['authorizes_release'], $label);
        $this->assertSame([], array_diff(array_keys($report), ['result', 'command', 'side', 'reason', 'authorizes_release']), $label);
    }

    /** @return list<string> */
    private static function arguments(array $options): array
    {
        $arguments = [];
        foreach ($options as $name => $value) {
            $arguments[] = "--$name=$value";
        }

        return $arguments;
    }

    /** @return array{0: int, 1: string, 2: string} */
    private static function execute(array $arguments): array
    {
        $process = proc_open(
            array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/scripts/release/verify-legal-candidate.php'], $arguments),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    /** Writes the archive and returns the five options of one side, pinned from the synthetic bytes. */
    private function side(string $side, array $files, ?string $commit = self::FIRST_COMMIT): array
    {
        $bytes = self::tar($files, $commit);

        return [
            "$side-tar" => $this->write($bytes),
            "$side-prefix" => self::PREFIX . '/',
            "$side-tar-sha256" => hash('sha256', $bytes),
            "$side-registry-sha256" => hash('sha256', $files[self::ARCHIVE . '/registry.json']),
            "$side-commit" => $commit ?? self::FIRST_COMMIT,
        ];
    }

    private function pair(array $baseline, array $candidate): array
    {
        return $this->side('baseline', self::files($baseline))
            + $this->side('candidate', self::files($candidate), self::SECOND_COMMIT);
    }

    private function write(string $bytes): string
    {
        if ($this->dir === null) {
            $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'avilona-b1bv-' . bin2hex(random_bytes(8));
            $this->assertTrue(mkdir($this->dir, 0700));
        }
        $file = $this->dir . DIRECTORY_SEPARATOR . count($this->created) . '.tar';
        $this->created[] = $file;
        $this->assertSame(strlen($bytes), file_put_contents($file, $bytes));

        return $file;
    }

    // ------------------------------------------------------------------------------------- package fixtures

    /**
     * A synthetic archive described as data: artifacts per document and version, activations as
     * [version, reference, date], restrictions as [version, reference] and optional approval references.
     */
    private static function firstPlan(): array
    {
        $plan = ['artifacts' => [], 'activations' => [], 'restrictions' => [], 'approvals' => []];
        foreach (array_merge([self::CONSENT], array_keys(self::ASSETS)) as $key) {
            $plan['artifacts'][$key] = ['rev-0001' => $key === self::CONSENT ? self::fragment('first') : self::pdf($key, 'rev-0001')];
            $plan['activations'][$key] = [['rev-0001', "SYN-ACT-$key-1", self::FIRST_DAY]];
        }

        return $plan;
    }

    private static function updatePlan(array $plan): array
    {
        $plan['artifacts']['personal-data-policy']['rev-0002'] = self::pdf('personal-data-policy', 'rev-0002');
        $plan['artifacts'][self::CONSENT]['rev-0002'] = self::fragment('second');
        foreach (['personal-data-policy', self::CONSENT] as $key) {
            $plan['activations'][$key][] = ['rev-0002', "SYN-ACT-$key-2", self::UPDATE_DAY];
        }

        return $plan;
    }

    private static function preparedFiles(): array
    {
        $plan = self::firstPlan();
        $plan['activations'] = [];

        return self::files($plan);
    }

    /** @return array<string, string> package-relative path => bytes; the public PDFs hold the current version */
    private static function files(array $plan): array
    {
        $documents = [];
        $files = ['artisan' => "placeholder\n"];
        foreach ($plan['artifacts'] as $key => $versions) {
            $page = $key === self::CONSENT;
            $type = $page ? LegalRegistry::CONTENT_HTML : LegalRegistry::CONTENT_PDF;
            $records = [];
            foreach ($versions as $id => $bytes) {
                $records[] = [
                    'version_id' => $id,
                    'locked' => true,
                    'approval_reference' => $plan['approvals'][$key][$id] ?? "SYN-APR-$id",
                    'content_type' => $type,
                    'path' => LegalRegistry::artifactPath($key, $id, $type),
                    'sha256' => hash('sha256', $bytes),
                    'bytes' => strlen($bytes),
                    'links' => $page ? [['placeholder' => 'POLICY', 'document_key' => 'personal-data-policy', 'version_id' => $id]] : [],
                ];
                $files[self::ARCHIVE . '/' . LegalRegistry::artifactPath($key, $id, $type)] = $bytes;
            }
            $activations = array_map(
                static fn (array $a): array => ['version_id' => $a[0], 'reference' => $a[1], 'effective_from' => $a[2]],
                $plan['activations'][$key] ?? []
            );
            $documents[] = [
                'key' => $key,
                'surface' => $page
                    ? ['type' => 'page', 'route_name' => 'personal_data_consent.info']
                    : ['type' => 'public-file', 'asset_path' => self::ASSETS[$key], 'repository_path' => 'public/' . self::ASSETS[$key]],
                'versions' => $records,
                'activations' => $activations,
                'restrictions' => array_map(
                    static fn (array $r): array => ['version_id' => $r[0], 'reference' => $r[1]],
                    $plan['restrictions'][$key] ?? []
                ),
            ];
            if (! $page) {
                $current = $activations === [] ? 'rev-0001' : $activations[array_key_last($activations)]['version_id'];
                $files['public/' . self::ASSETS[$key]] = $versions[$current];
            }
        }
        $files[self::ARCHIVE . '/registry.json'] = json_encode(
            ['format' => 1, 'hash_algorithm' => 'sha256', 'documents' => $documents],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        ) . "\n";

        return $files;
    }

    private static function fragment(string $title): string
    {
        return "<h1>Synthetic consent, $title</h1>\n"
            . "<p>Read the <a href=\"%%LEGAL_LINK:POLICY%%\" target=\"_blank\" rel=\"noopener\">synthetic policy</a>.</p>\n";
    }

    private static function pdf(string $key, string $version): string
    {
        return "%PDF-1.4\n% synthetic placeholder for $key $version\n%%EOF\n";
    }

    // ------------------------------------------------------------------------------------- TAR fixtures

    /** git-archive-like package: optional global commit comment, root, directories, files, extra raw entries. */
    private static function tar(array $files, ?string $commit, string $extra = ''): string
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

        $body = '';
        if ($commit !== null) {
            $record = ' comment=' . $commit . "\n";
            $record = (strlen($record) + 2) . $record; // 40- and 64-digit ids give a two-digit record length
            $body = self::header('pax_global_header', strlen($record), 'g') . $record . self::padding(strlen($record));
        }
        $body .= self::entry('', null);
        foreach (array_keys($dirs) as $dir) {
            $body .= self::entry($dir, null);
        }
        foreach ($files as $path => $bytes) {
            $body .= self::entry($path, $bytes);
        }
        $body .= $extra;
        $total = strlen($body) + 1024;

        return $body . str_repeat("\0", 1024 + (10240 - $total % 10240) % 10240);
    }

    /** One entry below the root; long paths use the ustar prefix split like git. A null body is a directory. */
    private static function entry(string $path, ?string $bytes): string
    {
        $full = self::PREFIX . '/' . $path . ($bytes === null && $path !== '' ? '/' : '');
        $type = $bytes === null ? '5' : '0';
        $size = $bytes === null ? 0 : strlen($bytes);
        if (strlen($full) <= 100) {
            $header = self::header($full, $size, $type);
        } else {
            $cut = strrpos(substr(rtrim($full, '/'), 0, 156), '/');
            $header = self::header(substr($full, $cut + 1), $size, $type, substr($full, 0, $cut));
        }

        return $header . (string) $bytes . self::padding($size);
    }

    private static function header(string $name, int $size, string $type, string $prefix = ''): string
    {
        $h = str_pad($name, 100, "\0")
            . sprintf('%07o', $type === '5' ? 0775 : 0664) . "\0"
            . sprintf('%07o', 0) . "\0"
            . sprintf('%07o', 0) . "\0"
            . sprintf('%011o', $size) . "\0"
            . sprintf('%011o', 1764000000) . "\0"
            . '        '
            . $type
            . str_repeat("\0", 100)
            . "ustar\0" . '00'
            . str_pad('root', 32, "\0")
            . str_pad('root', 32, "\0")
            . sprintf('%07o', 0) . "\0"
            . sprintf('%07o', 0) . "\0"
            . str_pad($prefix, 155, "\0")
            . str_repeat("\0", 12);

        return substr_replace($h, sprintf('%07o', array_sum(unpack('C*', $h))) . "\0", 148, 8);
    }

    private static function padding(int $size): string
    {
        return str_repeat("\0", (512 - $size % 512) % 512);
    }
}
