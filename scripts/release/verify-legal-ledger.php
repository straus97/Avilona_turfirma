<?php
/**
 * NOV-PUBLIC-LEGAL-01 S1-B / Gates 1 and 2: verify-only command for a publication ledger copy and for a manual
 * time-observation record. It authorizes nothing and is not wired into the release builder or any runtime.
 *
 *   php scripts/release/verify-legal-ledger.php <command> --name=value ...
 *
 *   ledger      --domain --chain-dir --anchor --head-sha256 --evidence-dir
 *   time        --domain --observation --evidence-dir      (before and after observations)
 *   time-start  --domain --observation --evidence-dir      (the before observation only)
 *
 * Every option of a command is required exactly once; there is no other option, default, configuration or
 * environment input. Paths are absolute local paths without links or redirections. The anchor lies outside the
 * chain and evidence directories, which do not contain one another. A separate path does not prove separate
 * custody.
 *
 * Trust boundary (procedural, not verifiable here): --head-sha256 is the head the owner retained separately.
 * It is never taken from the chain, the anchor or an output of this command, which prints no hash at all.
 *
 * Reads the given files, writes nothing but standard output, starts no process, opens no network connection,
 * reads no clock and boots no application. The inputs are assumed not to change during the run; run it on
 * copies. Mapped network drives are not detected.
 *
 * Exit 0 = consistent, 1 = inconsistent, 2 = usage error. Diagnostics are reason codes and record sequence
 * numbers: no paths, record content or argument values. Every report states authorizes_release=false.
 */
declare(strict_types=1);

require_once __DIR__ . '/read-tar.php';
foreach (['LegalArchiveException', 'LegalRegistry'] as $legalClass) {
    if (! class_exists('App\\Services\\Legal\\' . $legalClass)) {
        require_once dirname(__DIR__, 2) . '/app/Services/Legal/' . $legalClass . '.php';
    }
}
unset($legalClass);
require_once __DIR__ . '/legal-ledger-check.php';
require_once __DIR__ . '/legal-time-check.php';

/** A usage error (exit 2) or a rejected input (exit 1), identified by a reason code only. */
final class LegalLedgerInputFailure extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly int $exit,
        public readonly ?string $option = null,
    ) {
        parent::__construct($reason);
    }
}

final class LegalLedgerVerifier
{
    public const EXIT_CONSISTENT = 0;
    public const EXIT_INCONSISTENT = 1;
    public const EXIT_USAGE = 2;
    public const MAX_EVIDENCE_FILES = 4096;
    public const MAX_EVIDENCE_BYTES = 1073741824;

    private const COMMANDS = [
        'ledger' => ['domain', 'chain-dir', 'anchor', 'head-sha256', 'evidence-dir'],
        'time' => ['domain', 'observation', 'evidence-dir'],
        'time-start' => ['domain', 'observation', 'evidence-dir'],
    ];
    private const PATH_OPTIONS = ['chain-dir', 'anchor', 'evidence-dir', 'observation'];
    private const MAX_PATH_BYTES = 4096;
    private const CHUNK_BYTES = 1048576;

    /** What a consistent result does not establish. */
    private const LEDGER_NOT_VERIFIED = ['independent_custody_of_anchor_and_head', 'write_denial_of_the_real_ledger',
        'human_approvals_and_acceptances', 'provenance_of_pins_and_evidence', 'actual_publication_and_exposure',
        'legal_approval'];
    private const TIME_NOT_VERIFIED = ['time_source_authenticity', 'reference_device_independence',
        'readings_actually_taken_at_the_step', 'continuity_between_observations'];

    /**
     * The whole run: arguments after the script name.
     *
     * @param list<string> $arguments
     * @return array{exit: int, output: string}
     */
    public static function run(array $arguments): array
    {
        $command = null;
        try {
            [$command, $options] = self::arguments($arguments);
            $report = ['result' => 'consistent', 'command' => $command, 'authorizes_release' => false,
                'domain' => $options['domain']];
            $report += $command === 'ledger' ? self::ledger($options) : self::time($command, $options);

            return self::result(self::EXIT_CONSISTENT, $report);
        } catch (LegalLedgerInputFailure $e) {
            // A usage error leaves $command unset; the first argument still says whether a step was being checked.
            return self::failure($e->exit, $e->reason, $command, ['option' => $e->option],
                self::isTimeCommand($command ?? $arguments[0] ?? null));
        } catch (LegalLedgerException $e) {
            return self::failure(self::EXIT_INCONSISTENT, $e->reason, $command, ['sequence' => $e->sequence]);
        } catch (LegalTimeException $e) {
            return self::failure(self::EXIT_INCONSISTENT, $e->reason, $command, ['phase' => $e->phase,
                'required_action' => $e->requiredAction, 'if_attempt_occurred' => $e->ifAttemptOccurred], true);
        } catch (Throwable) {
            return self::failure(self::EXIT_INCONSISTENT, 'internal_error', $command, [], self::isTimeCommand($command));
        }
    }

    private static function isTimeCommand(?string $command): bool
    {
        return $command === 'time' || $command === 'time-start';
    }

    /**
     * @param list<string> $arguments
     * @return array{0: string, 1: array<string, string>} command and option name => value
     */
    private static function arguments(array $arguments): array
    {
        $command = $arguments[0] ?? '';
        if (! isset(self::COMMANDS[$command])) {
            throw new LegalLedgerInputFailure('usage_command', self::EXIT_USAGE);
        }
        $required = self::COMMANDS[$command];
        $known = array_merge(...array_values(self::COMMANDS));

        $options = [];
        foreach (array_slice($arguments, 1) as $argument) {
            if (preg_match('/^--([a-z0-9-]+)=(.*)$/Ds', $argument, $m) !== 1) {
                throw new LegalLedgerInputFailure('usage_argument', self::EXIT_USAGE);
            }
            [, $name, $value] = $m;
            if (! in_array($name, $known, true)) {
                throw new LegalLedgerInputFailure('usage_unknown_option', self::EXIT_USAGE);
            }
            if (! in_array($name, $required, true)) {
                throw new LegalLedgerInputFailure('usage_option_not_for_command', self::EXIT_USAGE, $name);
            }
            if (isset($options[$name])) {
                throw new LegalLedgerInputFailure('usage_duplicate_option', self::EXIT_USAGE, $name);
            }
            if ($value === '') {
                throw new LegalLedgerInputFailure('usage_empty_option', self::EXIT_USAGE, $name);
            }
            if (in_array($name, self::PATH_OPTIONS, true)) {
                $value = self::localPath($value);
                $valid = $value !== null;
            } elseif ($name === 'domain') {
                $valid = in_array($value, LegalLedgerCheck::DOMAINS, true);
            } else {
                $valid = preg_match('/^[0-9a-f]{64}$/D', $value) === 1;
            }
            if (! $valid) {
                throw new LegalLedgerInputFailure('usage_invalid_value', self::EXIT_USAGE, $name);
            }
            $options[$name] = $value;
        }
        foreach ($required as $name) {
            if (! isset($options[$name])) {
                throw new LegalLedgerInputFailure('usage_missing_option', self::EXIT_USAGE, $name);
            }
        }

        return [$command, $options];
    }

    /**
     * An absolute local path in "/" form, or null: relative paths, stream wrappers, UNC paths, "." and ".."
     * segments, device names and alternate data streams are not accepted.
     */
    private static function localPath(string $value): ?string
    {
        if (strlen($value) > self::MAX_PATH_BYTES) {
            return null;
        }
        $windows = PHP_OS_FAMILY === 'Windows';
        $path = rtrim($windows ? str_replace('\\', '/', $value) : $value, '/');
        if (preg_match($windows ? '~^([A-Za-z]:/)(.+)$~sD' : '~^(/)([^/].*)$~sD', $path, $m) !== 1
            || ReleaseTarReader::pathViolation($m[2]) !== null) {
            return null;
        }

        return $path;
    }

    /** @return array<string, mixed> */
    private static function ledger(array $options): array
    {
        $chain = self::directory($options['chain-dir']);
        $evidenceDir = self::directory($options['evidence-dir']);
        $anchor = self::file($options['anchor']);
        if (self::within($chain, $evidenceDir) || self::within($evidenceDir, $chain)
            || self::within($anchor, $chain) || self::within($anchor, $evidenceDir)) {
            throw new LegalLedgerInputFailure('input_not_separated', self::EXIT_INCONSISTENT);
        }

        $records = [];
        foreach (self::entries($chain, LegalLedgerCheck::MAX_RECORDS) as $name) {
            $records[$name] = self::read("$chain/$name", LegalLedgerCheck::MAX_RECORD_BYTES);
        }
        $checked = LegalLedgerCheck::check(
            $options['domain'],
            $records,
            self::read($anchor, LegalLedgerCheck::MAX_ANCHOR_BYTES),
            $options['head-sha256'],
            self::evidence($evidenceDir),
            static function (string $name, string $sha256, int $bytes) use ($evidenceDir): bool {
                try {
                    ReleaseGzipVerifier::assertMatches("$evidenceDir/$name", $sha256, $bytes);
                } catch (ReleaseTarException) {
                    return false;
                }

                return true;
            },
        );

        return $checked + ['not_verified' => self::LEDGER_NOT_VERIFIED];
    }

    /** @return array<string, mixed> */
    private static function time(string $command, array $options): array
    {
        // The record is read first: a later input failure can then still say what its step requires.
        $observation = self::file($options['observation']);
        $record = self::read($observation, LegalTimeCheck::MAX_RECORD_BYTES);
        try {
            $evidenceDir = self::directory($options['evidence-dir']);
            if (self::within($observation, $evidenceDir)) {
                throw new LegalLedgerInputFailure('input_not_separated', self::EXIT_INCONSISTENT);
            }
            $evidence = self::evidence($evidenceDir);
        } catch (LegalLedgerInputFailure $e) {
            throw LegalTimeCheck::rejection($e->reason, null, $command === 'time',
                LegalTimeCheck::declaredStep($record));
        }
        $checked = $command === 'time'
            ? LegalTimeCheck::check($options['domain'], $record, $evidence)
            : LegalTimeCheck::checkStart($options['domain'], $record, $evidence);

        return $checked + ['not_verified' => self::TIME_NOT_VERIFIED];
    }

    private static function directory(string $path): string
    {
        return self::canonical($path, 'dir');
    }

    private static function file(string $path): string
    {
        return self::canonical($path, 'file');
    }

    /** An existing entry of that type whose resolved path is the given one (no link or redirection). */
    private static function canonical(string $path, string $type): string
    {
        clearstatcache(true, $path);
        if (@filetype($path) !== $type) {
            throw new LegalLedgerInputFailure($type === 'dir' ? 'input_not_directory' : 'input_not_regular_file',
                self::EXIT_INCONSISTENT);
        }
        $real = realpath($path);
        if ($real === false || self::comparable($real) !== self::comparable($path)) {
            throw new LegalLedgerInputFailure('input_not_canonical', self::EXIT_INCONSISTENT);
        }

        return $path;
    }

    private static function comparable(string $path): string
    {
        return PHP_OS_FAMILY === 'Windows' ? strtolower(rtrim(str_replace('\\', '/', $path), '/')) : rtrim($path, '/');
    }

    private static function within(string $path, string $directory): bool
    {
        return str_starts_with(self::comparable($path) . '/', self::comparable($directory) . '/');
    }

    /** @return list<string> the names in a flat directory of regular files */
    private static function entries(string $directory, int $limit): array
    {
        $names = @scandir($directory);
        if ($names === false) {
            throw new LegalLedgerInputFailure('input_unreadable', self::EXIT_INCONSISTENT);
        }
        $names = array_values(array_diff($names, ['.', '..']));
        if (count($names) > $limit) {
            throw new LegalLedgerInputFailure('input_limit', self::EXIT_INCONSISTENT);
        }
        foreach ($names as $name) {
            self::file("$directory/$name");
        }

        return $names;
    }

    /** At most one byte more than the limit, so that the checker rejects an oversized file. */
    private static function read(string $file, int $limit): string
    {
        $data = @file_get_contents($file, false, null, 0, $limit + 1);
        if ($data === false) {
            throw new LegalLedgerInputFailure('input_unreadable', self::EXIT_INCONSISTENT);
        }

        return $data;
    }

    /** @return array<string, array{bytes: int, sha256: string, content: ?string}> */
    private static function evidence(string $directory): array
    {
        $evidence = [];
        foreach (self::entries($directory, self::MAX_EVIDENCE_FILES) as $name) {
            $handle = @fopen("$directory/$name", 'rb');
            if ($handle === false) {
                throw new LegalLedgerInputFailure('input_unreadable', self::EXIT_INCONSISTENT);
            }
            try {
                $hash = hash_init('sha256');
                $bytes = 0;
                $content = '';
                while (! feof($handle)) {
                    $chunk = @fread($handle, self::CHUNK_BYTES);
                    if ($chunk === false || ($chunk === '' && ! feof($handle))) {
                        throw new LegalLedgerInputFailure('input_unreadable', self::EXIT_INCONSISTENT);
                    }
                    $bytes += strlen($chunk);
                    if ($bytes > self::MAX_EVIDENCE_BYTES) {
                        throw new LegalLedgerInputFailure('input_limit', self::EXIT_INCONSISTENT);
                    }
                    hash_update($hash, $chunk);
                    $content = $content !== null && $bytes <= LegalLedgerCheck::MAX_CONTENT_BYTES
                        ? $content . $chunk : null;
                }
            } finally {
                fclose($handle);
            }
            $evidence[$name] = ['bytes' => $bytes, 'sha256' => hash_final($hash), 'content' => $content];
        }

        return $evidence;
    }

    /** @return array{exit: int, output: string} */
    private static function failure(int $exit, string $reason, ?string $command, array $details,
        bool $timeCheck = false): array
    {
        $report = ['result' => $exit === self::EXIT_USAGE ? 'usage_error' : 'inconsistent'];
        // $command is set only after it matched a known command; an option is only ever a known option name.
        foreach (['command' => $command] + $details as $field => $value) {
            if ($value !== null) {
                $report[$field] = $value;
            }
        }
        // A time check that never reached the record cannot tell whether an attempt occurred.
        if ($timeCheck && ! isset($report['required_action'])) {
            $report['required_action'] = LegalTimeCheck::ACTION_STOP;
            $report['if_attempt_occurred'] = LegalTimeCheck::ACTION_UNCERTAIN;
        }
        $report += ['reason' => $reason, 'authorizes_release' => false];
        if ($timeCheck) {
            $report += ['stop' => true, 'automatic_retry' => false];
        }

        return self::result($exit, $report);
    }

    /** @return array{exit: int, output: string} */
    private static function result(int $exit, array $report): array
    {
        return ['exit' => $exit, 'output' => json_encode($report,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"];
    }
}

// Run only when executed as the script itself; including this file just declares the classes above.
if (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1) === []) {
    // Exit 0 means "consistent": another PHP binary must not end that way without having checked anything.
    if (PHP_SAPI !== 'cli') {
        exit(LegalLedgerVerifier::EXIT_USAGE);
    }
    ini_set('display_errors', '0');
    ini_set('log_errors', '0');
    $outcome = LegalLedgerVerifier::run(array_values(array_slice($argv, 1)));
    echo $outcome['output'];
    exit($outcome['exit']);
}
