<?php

namespace Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use LegalTimeCheck;
use LegalTimeException;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/scripts/release/legal-time-check.php';

/**
 * NOV-PUBLIC-LEGAL-01 S1-B / Gate 2: consistency of one manual time observation
 * (scripts/release/legal-time-check.php). Pure PHPUnit: every reading, device and evidence identity is synthetic
 * and built in memory; no test reads the current time as an input of the check.
 */
class LegalTimeCheckTest extends TestCase
{
    private const DAY = '2027-01-15';
    private const NOTE = "synthetic observation note\n";

    // ------------------------------------------------------------------------------------- accepted records

    public function test_each_mode_accepts_a_consistent_before_and_after_observation(): void
    {
        foreach (['first-activation', 'update'] as $mode) {
            $this->assertSame(['mode' => $mode, 'step' => 'publication-attempt', 'checkpoint' => 'before_and_after',
                'publication_date' => self::DAY], $this->verify($this->record($mode)));
        }
        foreach (['prepared', 'rebuild'] as $mode) {
            $this->assertSame(['mode' => $mode, 'step' => 'publication-attempt', 'checkpoint' => 'before_and_after'],
                $this->verify($this->record($mode)));
        }
        foreach (LegalTimeCheck::STEPS as $step) {
            $this->assertSame($step, $this->verify($this->record(change: fn (array &$r) => $r['step'] = $step))['step']);
        }
    }

    public function test_the_pre_action_check_takes_the_before_observation_only(): void
    {
        $record = $this->record();
        array_pop($record['observations']);
        $this->assertSame('before_only', $this->verifyStart($record)['checkpoint']);
        $this->assertReason('time_observation_missing', fn () => $this->verify($record), 'no after observation');
        $this->assertReason('time_observation_missing', fn () => $this->verifyStart($this->record()));
        $none = $this->record();
        $none['observations'] = [];
        $this->assertReason('time_observation_missing', fn () => $this->verifyStart($none));
    }

    // ------------------------------------------------------------------------------------- bytes and fields

    public function test_the_record_must_be_canonical_ascii_json_with_exact_fields(): void
    {
        $valid = self::encode($this->record());
        $bytes = [
            'time_record_encoding' => str_replace("\n", "\r\n", $valid),
            'time_record_size' => '',
            'time_record_json' => "{\n",
            'time_record_noncanonical' => str_replace("    \"step\": \"publication-attempt\",\n",
                "    \"step\": \"build\",\n    \"step\": \"publication-attempt\",\n", $valid),
        ];
        foreach ($bytes as $reason => $raw) {
            $this->assertReason($reason, fn () => LegalTimeCheck::check('SYNTHETIC', $raw, self::evidence()));
        }
        $this->assertReason('time_record_size', fn () => LegalTimeCheck::check('SYNTHETIC',
            str_repeat(' ', LegalTimeCheck::MAX_RECORD_BYTES) . "\n", self::evidence()));
        $this->assertReason('time_domain', fn () => LegalTimeCheck::check('TEST', $valid, self::evidence()));

        $cases = [
            'unknown mode' => ['time_mode', fn (array &$r) => $r['mode'] = 'publish'],
            'mode missing' => ['time_mode', function (array &$r): void {
                unset($r['mode']);
            }],
            'recorded date field' => ['time_record_fields', fn (array &$r) => $r['recorded_date'] = self::DAY],
            'no publication date' => ['time_record_fields', function (array &$r): void {
                unset($r['publication_date']);
            }],
            'other domain' => ['time_domain_mismatch', fn (array &$r) => $r['domain'] = 'REAL'],
            'real-looking id' => ['time_record_id', fn (array &$r) => $r['record_id'] = 'TIME-1'],
            'id with a space' => ['time_record_id', fn (array &$r) => $r['record_id'] = 'SYN-T 1'],
            'unknown step' => ['time_step', fn (array &$r) => $r['step'] = 'publish'],
            'impossible date' => ['time_publication_date', fn (array &$r) => $r['publication_date'] = '2027-02-30'],
            'date as number' => ['time_publication_date', fn (array &$r) => $r['publication_date'] = 20270115],
        ];
        foreach ($cases as $label => [$reason, $change]) {
            $this->assertReason($reason, fn () => $this->verify($this->record(change: $change)), $label);
        }
        foreach (['prepared', 'rebuild'] as $mode) {
            $dated = $this->record($mode);
            $dated = array_slice($dated, 0, 4) + ['publication_date' => self::DAY] + $dated;
            $this->assertReason('time_record_fields', fn () => $this->verify($dated), "$mode takes no publication date");
        }

        $real = $this->record('update', change: fn (array &$r) => $r['domain'] = 'REAL');
        $this->assertReason('time_record_id', fn () => $this->verify($real, 'REAL'), 'SYN id in a REAL record');
        $real['record_id'] = 'TIME-1';
        $this->assertSame('update', $this->verify($real, 'REAL')['mode']);
    }

    public function test_observation_fields_roles_and_readings_are_strict(): void
    {
        $cases = [
            'missing field' => ['time_observation_fields', function (array &$o): void {
                unset($o['moscow_date']);
            }],
            'extra field' => ['time_observation_fields', fn (array &$o) => $o['note'] = 'x'],
            'unknown role' => ['time_observer_role', fn (array &$o) => $o['observer_role'] = 'someone'],
            'one reference' => ['time_reference_missing', fn (array &$o) => array_pop($o['references'])],
            'three references' => ['time_reference_missing', fn (array &$o) => $o['references'][] = $o['references'][0]],
            'no host reading' => ['time_reading_fields', fn (array &$o) => $o['host'] = null],
            'host with a source' => ['time_reading_fields', fn (array &$o) => $o['host']['source'] = 'ntp'],
            'uncertainty missing' => ['time_reading_fields', function (array &$o): void {
                unset($o['host']['uncertainty_seconds']);
            }],
            'uncertainty null' => ['time_uncertainty_invalid', fn (array &$o) => $o['host']['uncertainty_seconds'] = null],
            'uncertainty zero' => ['time_uncertainty_invalid', fn (array &$o) => $o['host']['uncertainty_seconds'] = 0],
            'uncertainty negative' => ['time_uncertainty_invalid',
                fn (array &$o) => $o['references'][1]['uncertainty_seconds'] = -1],
            'uncertainty text' => ['time_uncertainty_invalid', fn (array &$o) => $o['host']['uncertainty_seconds'] = '1'],
            'uncertainty unresolved' => ['time_uncertainty_invalid',
                fn (array &$o) => $o['host']['uncertainty_seconds'] = LegalTimeCheck::MAX_UNCERTAINTY_SECONDS + 1],
            'impossible reading' => ['time_reading_invalid', fn (array &$o) => $o['host']['utc'] = '2027-01-15T24:00:00Z'],
            'reading without Z' => ['time_reading_invalid', fn (array &$o) => $o['host']['utc'] = '2027-01-15T09:00:00'],
            'moscow differs from UTC' => ['time_moscow_mismatch',
                fn (array &$o) => $o['host']['moscow'] = '2027-01-15T13:00:00+03:00'],
            'moscow as UTC offset' => ['time_moscow_mismatch',
                fn (array &$o) => $o['host']['moscow'] = '2027-01-15T09:00:00+00:00'],
            'identical sources' => ['time_reference_not_independent',
                fn (array &$o) => $o['references'][1]['source'] = strtoupper($o['references'][0]['source'])],
            'one device twice' => ['time_reference_not_independent',
                fn (array &$o) => $o['references'][1]['device'] = $o['references'][0]['device']],
            'unnamed source' => ['time_reference_identity', fn (array &$o) => $o['references'][0]['source'] = ''],
            'unnamed device' => ['time_reference_identity', fn (array &$o) => $o['references'][0]['device'] = 'a b'],
        ];
        foreach ($cases as $label => [$reason, $change]) {
            foreach ([0 => 'before', 1 => 'after'] as $i => $phase) {
                $record = $this->record();
                $change($record['observations'][$i]);
                $exception = $this->assertReason($reason, fn () => $this->verify($record), "$label $phase");
                $this->assertSame($phase, $exception->phase, $label);
            }
        }

        $swapped = $this->record();
        $swapped['observations'] = array_reverse($swapped['observations']);
        $this->assertReason('time_phase_order', fn () => $this->verify($swapped));

        foreach (['independent-reviewer', 'producer'] as $role) {
            $real = $this->record(change: function (array &$r) use ($role): void {
                $r['domain'] = 'REAL';
                $r['record_id'] = 'TIME-1';
                $r['observations'][0]['observer_role'] = $role;
            });
            $this->assertReason('time_observer_role', fn () => $this->verify($real, 'REAL'), "REAL by $role");
        }
    }

    // ------------------------------------------------------------------------------------- deviation

    public function test_the_largest_possible_deviation_is_at_most_thirty_seconds(): void
    {
        // |difference| + both uncertainties: 28 + 1 + 1 = 30 is allowed, 29 + 1 + 1 = 31 is not.
        $this->assertSame('before_and_after', $this->verify($this->deviation(28, [1, 1, 1]))['checkpoint']);
        $this->assertReason('time_deviation_exceeded', fn () => $this->verify($this->deviation(29, [1, 1, 1])));
        $this->assertReason('time_deviation_exceeded', fn () => $this->verify($this->deviation(31, [1, 1, 1])));
        // Uncertainty alone can exceed the limit.
        $this->assertSame('before_and_after', $this->verify($this->deviation(0, [15, 15, 15]))['checkpoint']);
        $this->assertReason('time_deviation_exceeded', fn () => $this->verify($this->deviation(0, [16, 15, 1])));
        // Between the two references as well, not only against the host.
        $pair = $this->record();
        foreach ([0, 1] as $i) {
            $pair['observations'][$i]['references'][0] = self::reference('device-a', 'source-a', self::at('11:59:45'));
            $pair['observations'][$i]['references'][1] = self::reference('device-b', 'source-b', self::at('12:00:15'));
            $pair['observations'][$i]['max_deviation_seconds'] = 30;
        }
        $this->assertReason('time_deviation_exceeded', fn () => $this->verify($pair));

        // The clocks of this record agree, so the only correct statement is the integer 0.
        foreach ([null, '0', 2, 5] as $stated) {
            $record = $this->record(change: fn (array &$r) => $r['observations'][0]['max_deviation_seconds'] = $stated);
            $this->assertReason('time_deviation_record_mismatch', fn () => $this->verify($record), var_export($stated, true));
        }
    }

    // ------------------------------------------------------------------------------------- date rules

    public function test_the_midnight_guard_includes_both_boundaries_and_the_uncertainty(): void
    {
        // Readings with 1 s uncertainty: the widened interval must stay outside 23:45:00 .. 00:15:00.
        foreach (['23:44:58' => null, '23:44:59' => 'time_midnight_guard', '23:45:00' => 'time_midnight_guard',
            '23:59:00' => 'time_midnight_guard', '00:00:00' => 'time_midnight_guard', '00:14:00' => 'time_midnight_guard',
            '00:15:00' => 'time_midnight_guard', '00:15:01' => 'time_midnight_guard', '00:15:02' => null] as $clock => $reason) {
            foreach (['first-activation', 'update'] as $mode) {
                $record = $this->record($mode, [self::at($clock), self::at($clock)]);
                $reason === null
                    ? $this->assertSame('before_and_after', $this->verify($record)['checkpoint'], $clock)
                    : $this->assertReason($reason, fn () => $this->verify($record), "$mode $clock");
            }
        }
        // A larger uncertainty reaches the guard from further away.
        $far = $this->record(observed: [self::at('23:44:44'), self::at('23:44:44')], uncertainty: 15);
        $this->assertSame('before_and_after', $this->verify($far)['checkpoint']);
        $near = $this->record(observed: [self::at('23:44:45'), self::at('23:44:45')], uncertainty: 15);
        $this->assertReason('time_midnight_guard', fn () => $this->verify($near));
        // One clock inside the guard is enough.
        $one = $this->record(observed: [self::at('23:44:40'), self::at('23:44:40')]);
        $one['observations'][0]['references'][1] = self::reference('device-b', 'source-b', self::at('23:45:00'));
        $one['observations'][0]['max_deviation_seconds'] = 20;
        $this->assertReason('time_midnight_guard', fn () => $this->verify($one));
    }

    public function test_dated_modes_require_the_publication_date_and_expiry_decides_the_action(): void
    {
        $noon = self::at('12:00:00');
        $early = self::at('12:00:00', '2027-01-14');
        $late = self::at('12:00:00', '2027-01-16');
        $step = fn (string $name, array $observed): array
            => $this->record(observed: $observed, change: fn (array &$r) => $r['step'] = $name);

        $before = $step('build', [$early, $early]);
        $exception = $this->assertReason('time_before_publication_date', fn () => $this->verify($before));
        $this->assertSame(LegalTimeCheck::ACTION_STOP, $exception->requiredAction);

        // Expired before an attempt: the candidate is abandoned, never re-dated.
        foreach (['build', 'publication-authorization'] as $name) {
            $record = $step($name, [$late, $late]);
            $exception = $this->assertReason('time_expired', fn () => $this->verify($record), $name);
            $this->assertSame([LegalTimeCheck::ACTION_ABANDON, 'before', null],
                [$exception->requiredAction, $exception->phase, $exception->ifAttemptOccurred]);
        }
        // Rollover while a step other than the attempt ran.
        $build = $step('build', [$noon, $late]);
        $exception = $this->assertReason('time_expired', fn () => $this->verify($build));
        $this->assertSame([LegalTimeCheck::ACTION_ABANDON, 'after'], [$exception->requiredAction, $exception->phase]);
        // Rollover or the guard during or after an attempt: the outcome decides.
        foreach (['time_expired' => self::at('00:05:00', '2027-01-16'),
            'time_midnight_guard' => self::at('23:50:00')] as $reason => $after) {
            $record = $this->record(observed: [$noon, $after]);
            $exception = $this->assertReason($reason, fn () => $this->verify($record));
            $this->assertSame([LegalTimeCheck::ACTION_UNCERTAIN, 'after'],
                [$exception->requiredAction, $exception->phase], $reason);
        }
        // Any other failure before an attempt is a plain STOP.
        $guard = $step('build', [self::at('23:50:00'), self::at('23:50:00')]);
        $this->assertSame(LegalTimeCheck::ACTION_STOP,
            $this->assertReason('time_midnight_guard', fn () => $this->verify($guard))->requiredAction);
    }

    public function test_a_failed_full_attempt_check_never_abandons_whatever_fails(): void
    {
        $noon = self::at('12:00:00');
        $late = self::at('12:00:00', '2027-01-16');
        $guard = self::at('23:50:00');
        $assertUncertain = function (string $reason, ?string $phase, callable $call, string $label): void {
            $exception = $this->assertReason($reason, $call, $label);
            $this->assertSame([LegalTimeCheck::ACTION_UNCERTAIN, $phase, null],
                [$exception->requiredAction, $exception->phase, $exception->ifAttemptOccurred], $label);
        };

        foreach ([
            'expired before observation' => ['time_expired', [$late, $late]],
            'guard in the before observation' => ['time_midnight_guard', [$guard, $guard]],
            'before the publication date' => ['time_before_publication_date',
                [self::at('12:00:00', '2027-01-14'), $noon]],
        ] as $label => [$reason, $observed]) {
            $record = $this->record(observed: $observed);
            $assertUncertain($reason, 'before', fn () => $this->verify($record), $label);
        }
        foreach (['time_uncertainty_invalid' => fn (array &$o) => $o['host']['uncertainty_seconds'] = 0,
            'time_evidence_missing' => fn (array &$o) => $o['evidence'][0]['file'] = 'other.txt'] as $reason => $change) {
            $record = $this->record();
            $change($record['observations'][1]);
            $assertUncertain($reason, 'after', fn () => $this->verify($record), $reason);
        }

        // Failures of the record as a whole, once it says it is an attempt.
        $one = $this->record();
        array_pop($one['observations']);
        $assertUncertain('time_observation_missing', null, fn () => $this->verify($one), 'no after observation');
        foreach ([
            'time_mode' => fn (array &$r) => $r['mode'] = 'publish',
            'time_record_fields' => fn (array &$r) => $r['note'] = 'x',
            'time_domain_mismatch' => fn (array &$r) => $r['domain'] = 'REAL',
            'time_record_id' => fn (array &$r) => $r['record_id'] = 'TIME-1',
            'time_publication_date' => fn (array &$r) => $r['publication_date'] = '2027-02-30',
        ] as $reason => $change) {
            $record = $this->record(change: $change);
            $assertUncertain($reason, null, fn () => $this->verify($record), $reason);
        }
        $assertUncertain('time_evidence_unreferenced', null, fn () => LegalTimeCheck::check('SYNTHETIC',
            self::encode($this->record()), self::evidence() + ['extra.txt' => ['bytes' => 1, 'sha256' => 'x']]), 'extra file');
    }

    public function test_an_unknown_step_stops_and_keeps_the_uncertain_outcome_obligation(): void
    {
        $valid = self::encode($this->record());
        $this->assertSame('publication-attempt', LegalTimeCheck::declaredStep($valid));
        $unreadable = [
            'time_record_json' => "{\n",
            'time_record_encoding' => str_replace("\n", "\r\n", $valid),
            'time_record_noncanonical' => str_replace("    \"step\": \"publication-attempt\",\n",
                "    \"step\": \"build\",\n    \"step\": \"publication-attempt\",\n", $valid),
            'time_step' => self::encode($this->record(change: fn (array &$r) => $r['step'] = 'publish')),
        ];
        foreach ($unreadable as $reason => $raw) {
            $this->assertNull(LegalTimeCheck::declaredStep($raw), $reason);
            foreach (['check', 'checkStart'] as $method) {
                $exception = $this->assertReason($reason,
                    fn () => LegalTimeCheck::$method('SYNTHETIC', $raw, self::evidence()), "$method $reason");
                $this->assertSame([LegalTimeCheck::ACTION_STOP, LegalTimeCheck::ACTION_UNCERTAIN],
                    [$exception->requiredAction, $exception->ifAttemptOccurred], "$method $reason");
            }
        }
    }

    public function test_the_pre_action_check_stays_distinct_from_the_check_after_the_action(): void
    {
        $start = function (string $clock, string $day = self::DAY): array {
            $record = $this->record(observed: [self::at($clock, $day), self::at($clock, $day)]);
            array_pop($record['observations']);

            return $record;
        };
        // A genuine expiry found before the action: abandon; nothing was attempted.
        $exception = $this->assertReason('time_expired', fn () => $this->verifyStart($start('12:00:00', '2027-01-16')));
        $this->assertSame([LegalTimeCheck::ACTION_ABANDON, 'before', null],
            [$exception->requiredAction, $exception->phase, $exception->ifAttemptOccurred]);
        $exception = $this->assertReason('time_midnight_guard', fn () => $this->verifyStart($start('23:50:00')));
        $this->assertSame([LegalTimeCheck::ACTION_STOP, null],
            [$exception->requiredAction, $exception->ifAttemptOccurred]);
        // A record that is not a single pre-action observation proves nothing about an attempt.
        $exception = $this->assertReason('time_observation_missing', fn () => $this->verifyStart($this->record()));
        $this->assertSame([LegalTimeCheck::ACTION_STOP, LegalTimeCheck::ACTION_UNCERTAIN],
            [$exception->requiredAction, $exception->ifAttemptOccurred]);
        // Other steps keep their behavior for a failed record.
        $record = $this->record(change: function (array &$r): void {
            $r['step'] = 'build';
            $r['note'] = 'x';
        });
        $exception = $this->assertReason('time_record_fields', fn () => $this->verify($record));
        $this->assertSame([LegalTimeCheck::ACTION_STOP, null],
            [$exception->requiredAction, $exception->ifAttemptOccurred]);
    }

    public function test_prepared_and_rebuild_have_no_publication_date_guard_or_expiry(): void
    {
        foreach (['prepared', 'rebuild'] as $mode) {
            foreach (['2027-01-15T23:50:00', '2027-01-16T00:05:00', '2031-07-01T12:00:00'] as $local) {
                $record = $this->record($mode, [$local . '+03:00', $local . '+03:00']);
                $this->assertSame('before_and_after', $this->verify($record)['checkpoint'], "$mode $local");
            }
            // The date itself still has to be established: uncertainty across midnight leaves it unresolved.
            $edge = $this->record($mode, [self::at('23:59:59'), self::at('23:59:59')]);
            $this->assertReason('time_date_unresolved', fn () => $this->verify($edge), $mode);
        }
    }

    public function test_the_recorded_moscow_date_must_be_the_only_possible_one(): void
    {
        foreach (['prepared', 'first-activation'] as $mode) {
            $record = $this->record($mode,
                change: fn (array &$r) => $r['observations'][1]['moscow_date'] = '2027-01-14');
            $this->assertReason('time_date_unresolved', fn () => $this->verify($record), $mode);
        }
        // The date is Moscow's, not UTC's: 00:30 Moscow on the 15th is 21:30 UTC on the 14th.
        $record = $this->record(observed: [self::at('00:30:00'), self::at('00:30:00')]);
        $this->assertSame('2027-01-14T21:30:00Z', $record['observations'][0]['host']['utc']);
        $this->assertSame(self::DAY, $this->verify($record)['publication_date']);
    }

    public function test_results_do_not_depend_on_the_process_timezone(): void
    {
        $accepted = $this->record(observed: [self::at('00:30:00'), self::at('23:30:00')]);
        $rejected = $this->record(observed: [self::at('12:00:00'), self::at('23:45:00')]);
        $original = date_default_timezone_get();
        try {
            foreach (['UTC', 'Europe/Moscow', 'Pacific/Kiritimati', 'Pacific/Pago_Pago', 'America/St_Johns'] as $zone) {
                date_default_timezone_set($zone);
                $this->assertSame(self::DAY, $this->verify($accepted)['publication_date'], $zone);
                $this->assertReason('time_midnight_guard', fn () => $this->verify($rejected), $zone);
            }
        } finally {
            date_default_timezone_set($original);
        }
    }

    // ------------------------------------------------------------------------------------- before and after

    public function test_the_after_observation_uses_the_same_clocks_and_does_not_go_backwards(): void
    {
        $backwards = $this->record(observed: [self::at('12:00:10'), self::at('12:00:00')]);
        $this->assertReason('time_order_invalid', fn () => $this->verify($backwards));

        foreach (['source' => 'source-c', 'device' => 'device-c'] as $field => $value) {
            $record = $this->record(change: fn (array &$r) => $r['observations'][1]['references'][0][$field] = $value);
            $this->assertReason('time_reference_changed', fn () => $this->verify($record), $field);
        }
        // The order in which the two references are listed does not matter.
        $reordered = $this->record();
        $reordered['observations'][1]['references'] = array_reverse($reordered['observations'][1]['references']);
        $this->assertSame('before_and_after', $this->verify($reordered)['checkpoint']);
    }

    // ------------------------------------------------------------------------------------- evidence

    public function test_each_observation_needs_exactly_identified_evidence(): void
    {
        $cases = [
            'none' => ['time_evidence_required', fn (array &$e) => $e = []],
            'unnamed' => ['time_evidence_fields', fn (array &$e) => $e = [['bytes' => 1, 'sha256' => 'x']]],
            'not supplied' => ['time_evidence_missing', fn (array &$e) => $e[0]['file'] = 'other.txt'],
            'other size' => ['time_evidence_mismatch', fn (array &$e) => $e[0]['bytes']++],
            'other hash' => ['time_evidence_mismatch', fn (array &$e) => $e[0]['sha256'] = hash('sha256', 'x')],
        ];
        foreach ($cases as $label => [$reason, $change]) {
            $record = $this->record();
            $change($record['observations'][1]['evidence']);
            $this->assertReason($reason, fn () => $this->verify($record), $label);
        }
        $this->assertReason('time_evidence_missing',
            fn () => LegalTimeCheck::check('SYNTHETIC', self::encode($this->record()), []));
        $this->assertReason('time_evidence_unreferenced', fn () => LegalTimeCheck::check('SYNTHETIC',
            self::encode($this->record()), self::evidence() + ['extra.txt' => ['bytes' => 1, 'sha256' => hash('sha256', 'x')]]));
    }

    // ------------------------------------------------------------------------------------- source boundary

    public function test_the_time_check_is_pure_and_never_reads_a_clock(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/scripts/release/legal-time-check.php');
        $code = (string) preg_replace('~/\*.*?\*/|(?<![:\'])//[^\n]*~s', '', $source);

        $this->assertSame(1, preg_match_all('/\b(?:require|require_once|include|include_once)\b/', $code));
        $this->assertStringContainsString("require_once __DIR__ . '/legal-ledger-check.php';", $code);
        foreach ([
            'files' => '/\b(?:fopen|fread|fwrite|file|file_get_contents|file_put_contents|file_exists|is_file|is_dir|filetype|hash_file|realpath|glob|scandir|unlink|rename|copy|mkdir)\s*\(/',
            'clock' => '/\b(?:time|date|gmdate|mktime|strtotime|microtime|hrtime)\s*\(|\bCarbon|[\'"]now[\'"]|\bnew\s+DateTime(?:Immutable)?\s*\(\s*\)|date_default_timezone/',
            'process and network' => '/\b(?:proc_open|popen|exec|shell_exec|system|passthru|curl_\w+|fsockopen|stream_socket_\w+)\s*\(|`/',
            'environment' => '/\b(?:getenv|putenv|env|config|ini_set|ini_get)\s*\(|\$_[A-Z]+\b|\$argv\b/',
            'output' => '/\b(?:echo|print|printf|var_dump|error_log)\b/',
        ] as $label => $pattern) {
            $this->assertSame(0, preg_match($pattern, $code, $found), "$label: " . ($found[0] ?? ''));
        }
    }

    // ------------------------------------------------------------------------------------- synthetic records

    private static function at(string $clock, string $day = self::DAY): string
    {
        return $day . 'T' . $clock . '+03:00';
    }

    private static function reading(string $moscow, int $uncertainty = 1): array
    {
        $utc = (new DateTimeImmutable($moscow))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');

        return ['utc' => $utc, 'moscow' => $moscow, 'uncertainty_seconds' => $uncertainty];
    }

    private static function reference(string $device, string $source, string $moscow, int $uncertainty = 1): array
    {
        return ['device' => $device, 'source' => $source] + self::reading($moscow, $uncertainty);
    }

    private static function observation(string $phase, string $moscow, int $uncertainty): array
    {
        return [
            'phase' => $phase,
            'observer_role' => 'owner',
            'moscow_date' => substr($moscow, 0, 10),
            'host' => self::reading($moscow, $uncertainty),
            'references' => [
                self::reference('device-a', 'source-a', $moscow, $uncertainty),
                self::reference('device-b', 'source-b', $moscow, $uncertainty),
            ],
            'max_deviation_seconds' => 0,
            'evidence' => [['file' => 'note.txt', 'bytes' => strlen(self::NOTE), 'sha256' => hash('sha256', self::NOTE)]],
        ];
    }

    private static function evidence(): array
    {
        return ['note.txt' => ['bytes' => strlen(self::NOTE), 'sha256' => hash('sha256', self::NOTE)]];
    }

    /** @param list<string>|null $observed the Moscow time every clock shows before and after */
    private function record(string $mode = 'first-activation', ?array $observed = null, int $uncertainty = 1,
        ?callable $change = null): array
    {
        $observed ??= [self::at('12:00:00'), self::at('12:05:00')];
        $record = ['record_id' => 'SYN-TIME-1', 'domain' => 'SYNTHETIC', 'step' => 'publication-attempt', 'mode' => $mode];
        if (in_array($mode, LegalTimeCheck::DATED_MODES, true)) {
            $record['publication_date'] = self::DAY;
        }
        $record['observations'] = [
            self::observation('before', $observed[0], $uncertainty),
            self::observation('after', $observed[1], $uncertainty),
        ];
        if ($change !== null) {
            $change($record);
        }

        return $record;
    }

    /** @param array{0: int, 1: int, 2: int} $uncertainty host, first and second reference */
    private function deviation(int $seconds, array $uncertainty): array
    {
        $record = $this->record();
        foreach (['12:00:00', '12:05:00'] as $i => $clock) {
            $moscow = self::at($clock);
            $later = self::at(substr($clock, 0, 6) . sprintf('%02d', $seconds));
            $record['observations'][$i]['host'] = self::reading($moscow, $uncertainty[0]);
            $record['observations'][$i]['references'] = [
                self::reference('device-a', 'source-a', $later, $uncertainty[1]),
                self::reference('device-b', 'source-b', $moscow, $uncertainty[2]),
            ];
            $record['observations'][$i]['max_deviation_seconds'] = $seconds;
        }

        return $record;
    }

    private static function encode(array $record): string
    {
        return json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    private function verify(array $record, string $domain = 'SYNTHETIC'): array
    {
        return LegalTimeCheck::check($domain, self::encode($record), self::evidence());
    }

    private function verifyStart(array $record): array
    {
        return LegalTimeCheck::checkStart('SYNTHETIC', self::encode($record), self::evidence());
    }

    private function assertReason(string $reason, callable $call, string $label = ''): LegalTimeException
    {
        try {
            $call();
        } catch (LegalTimeException $e) {
            $this->assertSame($reason, $e->reason, $label);

            return $e;
        }
        $this->fail("$label: must be rejected with $reason");
    }
}
