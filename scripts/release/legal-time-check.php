<?php
/**
 * NOV-PUBLIC-LEGAL-01 S1-B / Gate 2: consistency check of one manual time-observation record. Offline
 * preparation only; it is not wired into the release builder or any runtime.
 *
 * Pure: the inputs are the exact record bytes and the identities of the supplied evidence files. It never reads
 * a clock, contacts a time source, reads a file, or depends on the process default timezone; Europe/Moscow is
 * applied explicitly. Nothing is written or generated.
 *
 * A record covers one critical step. It holds a `before` and an `after` observation (only `before` for the
 * pre-action check), each with the host clock and two reference devices with different declared sources.
 *
 * Rules: the largest possible pairwise deviation, |a - b| plus both uncertainties, is at most 30 seconds. For
 * first-activation and update every reading, widened by its uncertainty, stays outside the Moscow interval
 * 23:45 through 00:15 (both included) and on the publication date. prepared and rebuild have no publication
 * date and no expiry. Anything that cannot be established is a rejection, and the only continuation is STOP:
 * there is no retry.
 *
 * A complete check of a publication-attempt record concerns a step already taken: whatever fails, the required
 * action is to record the outcome as uncertain if it is not established, never to abandon. Where the checker
 * cannot tell whether an attempt occurred, it says STOP and keeps that obligation in the report.
 *
 * Limits of proof: a consistent record shows reported consistency only. It does not establish that the readings
 * were taken, that the sources are authentic or the devices independent, or that time was continuous between
 * observations.
 */
declare(strict_types=1);

require_once __DIR__ . '/legal-ledger-check.php';

/**
 * A rejected observation: reason code, failing phase (if one), what the operator must do and, where the checker
 * cannot tell whether a publication attempt occurred, what still applies if it did.
 */
final class LegalTimeException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly ?string $phase = null,
        public readonly string $requiredAction = LegalTimeCheck::ACTION_STOP,
        public readonly ?string $ifAttemptOccurred = null,
    ) {
        parent::__construct('time observation rejected: ' . $reason);
    }
}

final class LegalTimeCheck
{
    public const TIMEZONE = 'Europe/Moscow';
    public const MAX_DEVIATION_SECONDS = 30;
    public const MIDNIGHT_GUARD_SECONDS = 900;
    public const MAX_RECORD_BYTES = 65536;
    public const MAX_UNCERTAINTY_SECONDS = 3600;

    public const MODES = ['prepared', 'first-activation', 'update', 'rebuild'];
    public const DATED_MODES = ['first-activation', 'update'];
    public const STEPS = ['build', 'verification', 'evidence-acceptance', 'publication-authorization',
        'deployment-authorization', 'publication-attempt'];

    public const ACTION_STOP = 'STOP_WITHOUT_RETRY';
    public const ACTION_ABANDON = 'ABANDON_CANDIDATE';
    public const ACTION_UNCERTAIN = 'RECORD_OUTCOME_UNCERTAIN_IF_OUTCOME_NOT_ESTABLISHED';

    private const OBSERVATION_FIELDS = ['phase', 'observer_role', 'moscow_date', 'host', 'references',
        'max_deviation_seconds', 'evidence'];
    private const HOST_FIELDS = ['utc', 'moscow', 'uncertainty_seconds'];
    private const REFERENCE_FIELDS = ['device', 'source', 'utc', 'moscow', 'uncertainty_seconds'];
    private const NAME_PATTERN = '/^[A-Za-z0-9](?:[A-Za-z0-9._:-]{0,62}[A-Za-z0-9])?$/D';

    /** @var array<string, true> */
    private array $referenced = [];

    private function __construct(
        private readonly string $domain,
        private readonly array $evidence,
    ) {
    }

    /**
     * A complete step: `before` and `after`.
     *
     * @param array<string, array{bytes: int, sha256: string}> $evidence file name => identity
     * @return array<string, string>
     */
    public static function check(string $domain, string $record, array $evidence): array
    {
        return (new self($domain, $evidence))->record($record, ['before', 'after']);
    }

    /**
     * The pre-action check: exactly one `before` observation. It says nothing about how the step finished.
     *
     * @param array<string, array{bytes: int, sha256: string}> $evidence
     * @return array<string, string>
     */
    public static function checkStart(string $domain, string $record, array $evidence): array
    {
        return (new self($domain, $evidence))->record($record, ['before']);
    }

    /** The step a record names, if its bytes are canonical and the step is a known one; otherwise null. */
    public static function declaredStep(string $raw): ?string
    {
        try {
            $record = LegalLedgerCheck::decodeCanonical($raw, self::MAX_RECORD_BYTES, 'time_record');
        } catch (LegalLedgerException) {
            return null;
        }

        return self::knownStep($record['step'] ?? null);
    }

    /**
     * What a failure requires, from what is known: the step (null if unknown), whether this is the complete
     * check of a step already taken, and the failing phase (null for a failure of the record or its inputs).
     */
    public static function rejection(string $reason, ?string $phase, bool $complete, ?string $step): LegalTimeException
    {
        if ($complete && $step === 'publication-attempt') {
            return new LegalTimeException($reason, $phase, self::ACTION_UNCERTAIN);
        }
        // Before the action an expired candidate is abandoned.
        $action = $reason === 'time_expired' ? self::ACTION_ABANDON : self::ACTION_STOP;
        // A pre-action check says nothing about an attempt unless it failed on a phase of a readable record.
        $unknown = $step === null || ($step === 'publication-attempt' && $phase === null);

        return new LegalTimeException($reason, $phase, $action, $unknown ? self::ACTION_UNCERTAIN : null);
    }

    private static function knownStep(mixed $step): ?string
    {
        return is_string($step) && in_array($step, self::STEPS, true) ? $step : null;
    }

    /** @param list<string> $phases */
    private function record(string $raw, array $phases): array
    {
        $step = null;
        try {
            return $this->evaluate($raw, $phases, $step);
        } catch (LegalTimeException $e) {
            throw self::rejection($e->reason, $e->phase, count($phases) === 2, $step);
        }
    }

    /**
     * @param list<string> $phases
     * @param ?string $step set as soon as the record names a known step, so that every later failure can use it
     */
    private function evaluate(string $raw, array $phases, ?string &$step): array
    {
        if (! in_array($this->domain, LegalLedgerCheck::DOMAINS, true)) {
            throw new LegalTimeException('time_domain');
        }
        try {
            $record = LegalLedgerCheck::decodeCanonical($raw, self::MAX_RECORD_BYTES, 'time_record');
        } catch (LegalLedgerException $e) {
            throw new LegalTimeException($e->reason);
        }
        $step = self::knownStep($record['step'] ?? null);
        $mode = $record['mode'] ?? null;
        if (! is_string($mode) || ! in_array($mode, self::MODES, true)) {
            throw new LegalTimeException('time_mode');
        }
        $dated = in_array($mode, self::DATED_MODES, true);
        // Only the dated modes carry a publication date.
        $fields = $dated
            ? ['record_id', 'domain', 'step', 'mode', 'publication_date', 'observations']
            : ['record_id', 'domain', 'step', 'mode', 'observations'];
        if (array_keys($record) !== $fields) {
            throw new LegalTimeException('time_record_fields');
        }
        if ($record['domain'] !== $this->domain) {
            throw new LegalTimeException('time_domain_mismatch');
        }
        $id = $record['record_id'];
        if (! is_string($id) || preg_match(self::NAME_PATTERN, $id) !== 1
            || ($this->domain === 'SYNTHETIC' ? ! str_starts_with($id, 'SYN-') : str_starts_with(strtoupper($id), 'SYN'))) {
            throw new LegalTimeException('time_record_id');
        }
        if ($step === null) {
            throw new LegalTimeException('time_step');
        }
        $planned = null;
        if ($dated) {
            $planned = $record['publication_date'];
            if (! is_string($planned) || preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $planned, $m) !== 1
                || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                throw new LegalTimeException('time_publication_date');
            }
        }
        $observations = $record['observations'];
        if (! is_array($observations) || ! array_is_list($observations) || count($observations) !== count($phases)) {
            throw new LegalTimeException('time_observation_missing');
        }

        $previous = null;
        foreach ($phases as $i => $phase) {
            try {
                $current = $this->observation($observations[$i], $phase, $planned);
                if ($previous !== null) {
                    $this->assertFollows($previous, $current);
                }
            } catch (LegalTimeException $e) {
                throw new LegalTimeException($e->reason, $phase);
            }
            $previous = $current;
        }
        if (array_diff_key($this->evidence, $this->referenced) !== []) {
            throw new LegalTimeException('time_evidence_unreferenced');
        }

        $result = ['mode' => $mode, 'step' => $step,
            'checkpoint' => count($phases) === 2 ? 'before_and_after' : 'before_only'];
        if ($planned !== null) {
            $result['publication_date'] = $planned;
        }

        return $result;
    }

    /** @return array<string, array{source: string, time: int}> clock name => reading */
    private function observation(mixed $observation, string $phase, ?string $planned): array
    {
        if (! is_array($observation) || array_keys($observation) !== self::OBSERVATION_FIELDS) {
            throw new LegalTimeException('time_observation_fields');
        }
        if ($observation['phase'] !== $phase) {
            throw new LegalTimeException('time_phase_order');
        }
        $role = $observation['observer_role'];
        if (! in_array($role, LegalLedgerCheck::ROLES, true) || ($this->domain === 'REAL' && $role !== 'owner')) {
            throw new LegalTimeException('time_observer_role');
        }
        $references = $observation['references'];
        if (! is_array($references) || ! array_is_list($references) || count($references) !== 2) {
            throw new LegalTimeException('time_reference_missing');
        }

        $clocks = ['host' => self::reading($observation['host'], self::HOST_FIELDS) + ['source' => 'host']];
        $sources = [];
        foreach ($references as $reference) {
            $reading = self::reading($reference, self::REFERENCE_FIELDS);
            foreach (['device', 'source'] as $field) {
                if (! is_string($reference[$field]) || preg_match(self::NAME_PATTERN, $reference[$field]) !== 1) {
                    throw new LegalTimeException('time_reference_identity');
                }
            }
            $device = 'device:' . strtolower($reference['device']);
            $source = strtolower($reference['source']);
            if (isset($clocks[$device]) || isset($sources[$source])) {
                throw new LegalTimeException('time_reference_not_independent');
            }
            $sources[$source] = true;
            $clocks[$device] = $reading + ['source' => $source];
        }

        $values = array_values($clocks);
        $nominal = 0;
        $worst = 0;
        for ($a = 0; $a < 3; $a++) {
            for ($b = $a + 1; $b < 3; $b++) {
                $difference = abs($values[$a]['time'] - $values[$b]['time']);
                $nominal = max($nominal, $difference);
                $worst = max($worst, $difference + $values[$a]['uncertainty'] + $values[$b]['uncertainty']);
            }
        }
        if ($observation['max_deviation_seconds'] !== $nominal) {
            throw new LegalTimeException('time_deviation_record_mismatch');
        }
        if ($worst > self::MAX_DEVIATION_SECONDS) {
            throw new LegalTimeException('time_deviation_exceeded');
        }

        if ($planned !== null) {
            self::assertPublicationDay($values, $planned);
        }
        // The recorded date must be the only date any clock could have shown.
        foreach ($values as $value) {
            foreach ([-$value['uncertainty'], $value['uncertainty']] as $shift) {
                if (substr(self::moscow($value['time'] + $shift), 0, 10) !== $observation['moscow_date']) {
                    throw new LegalTimeException('time_date_unresolved');
                }
            }
        }
        $this->evidenceEntries($observation['evidence']);

        return $clocks;
    }

    /** Expiry first (it decides the required action), then the midnight guard, then a date not yet reached. */
    private static function assertPublicationDay(array $values, string $planned): void
    {
        foreach ($values as $value) {
            if (strcmp(substr(self::moscow($value['time']), 0, 10), $planned) > 0) {
                throw new LegalTimeException('time_expired');
            }
        }
        foreach ($values as $value) {
            if (self::touchesMidnightGuard($value['time'], $value['uncertainty'])) {
                throw new LegalTimeException('time_midnight_guard');
            }
        }
        foreach ($values as $value) {
            if (substr(self::moscow($value['time']), 0, 10) !== $planned) {
                throw new LegalTimeException('time_before_publication_date');
            }
        }
    }

    /** Whether [time - uncertainty, time + uncertainty] reaches 23:45:00 .. 00:15:00 Moscow time. */
    private static function touchesMidnightGuard(int $time, int $uncertainty): bool
    {
        $local = $time + (new DateTimeZone(self::TIMEZONE))->getOffset(new DateTimeImmutable('@' . $time));
        // The latest local midnight whose guard can start before the interval ends.
        $midnight = intdiv($local + $uncertainty + self::MIDNIGHT_GUARD_SECONDS, 86400) * 86400;

        return $midnight >= $local - $uncertainty - self::MIDNIGHT_GUARD_SECONDS;
    }

    /** @return array{time: int, uncertainty: int} */
    private static function reading(mixed $value, array $fields): array
    {
        if (! is_array($value) || array_keys($value) !== $fields) {
            throw new LegalTimeException('time_reading_fields');
        }
        $uncertainty = $value['uncertainty_seconds'];
        // Readings have whole seconds, so no reading is exact.
        if (! is_int($uncertainty) || $uncertainty < 1 || $uncertainty > self::MAX_UNCERTAINTY_SECONDS) {
            throw new LegalTimeException('time_uncertainty_invalid');
        }
        $utc = $value['utc'];
        $parsed = is_string($utc)
            ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $utc, new DateTimeZone('UTC')) : false;
        if ($parsed === false || $parsed->format('Y-m-d\TH:i:s\Z') !== $utc) {
            throw new LegalTimeException('time_reading_invalid');
        }
        $time = $parsed->getTimestamp();
        if ($value['moscow'] !== self::moscow($time)) {
            throw new LegalTimeException('time_moscow_mismatch');
        }

        return ['time' => $time, 'uncertainty' => $uncertainty];
    }

    private static function moscow(int $time): string
    {
        return (new DateTimeImmutable('@' . $time))->setTimezone(new DateTimeZone(self::TIMEZONE))->format('Y-m-d\TH:i:sP');
    }

    /** The same devices and sources, and no clock that went backwards. */
    private function assertFollows(array $before, array $after): void
    {
        foreach ($before as $clock => $reading) {
            if (! isset($after[$clock]) || $after[$clock]['source'] !== $reading['source']) {
                throw new LegalTimeException('time_reference_changed');
            }
            if ($after[$clock]['time'] < $reading['time']) {
                throw new LegalTimeException('time_order_invalid');
            }
        }
    }

    private function evidenceEntries(mixed $entries): void
    {
        if (! is_array($entries) || ! array_is_list($entries) || $entries === []) {
            throw new LegalTimeException('time_evidence_required');
        }
        foreach ($entries as $entry) {
            if (! is_array($entry) || array_keys($entry) !== ['file', 'bytes', 'sha256'] || ! is_string($entry['file'])) {
                throw new LegalTimeException('time_evidence_fields');
            }
            $supplied = $this->evidence[$entry['file']] ?? null;
            if ($supplied === null) {
                throw new LegalTimeException('time_evidence_missing');
            }
            if ($supplied['bytes'] !== $entry['bytes'] || $supplied['sha256'] !== $entry['sha256']) {
                throw new LegalTimeException('time_evidence_mismatch');
            }
            $this->referenced[$entry['file']] = true;
        }
    }
}
