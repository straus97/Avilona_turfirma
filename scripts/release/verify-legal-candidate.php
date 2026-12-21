<?php
/**
 * NOV-PUBLIC-LEGAL-01 S1-B / B1b-V: offline verification of a legal candidate archive. It is NOT a release
 * authorization and is not wired into the release builder or any runtime.
 *
 *   php scripts/release/verify-legal-candidate.php <command> --name=value ...
 *
 *   prepared          --candidate-tar --candidate-prefix --candidate-tar-sha256
 *                     --candidate-registry-sha256 --candidate-commit
 *   first-activation  the five --candidate-* options, the same five as --baseline-*, --publication-date
 *   update            the same options as first-activation
 *   rebuild           the five --candidate-* and five --baseline-* options
 *
 * Every option of a command is required exactly once; there is no other option, default, configuration,
 * environment input or override, and no option sets the clock.
 *
 * Each side is an uncompressed TAR read in one pass by ReleaseTarReader, which feeds a fresh LegalPackageCheck
 * and keeps the registry bytes of that same pass. The externally supplied TAR hash, registry hash and commit id
 * must all match; only then do the registry bytes reach LegalHistoryCheck. Loose registry files are not
 * accepted.
 *
 * Trust boundary (procedural, not verifiable here): the pins must come from the operator's authorized external
 * ledger, never from the archive, the repository or an earlier output of this tool. The commit comment of a TAR
 * is metadata binding, not proof of Git provenance. The tool hashes in the report describe the files loaded by
 * this run; they are not independent provenance.
 *
 * Reads the given TAR files, its own tool files and the clock (once). Writes nothing but standard output, starts
 * no process, opens no network connection and boots no application.
 *
 * Exit 0 = verified, 1 = evidence rejected, 2 = usage error. Diagnostics are reason codes: no document text,
 * registry content, paths or argument values. Every report states authorizes_release=false.
 */
declare(strict_types=1);

use App\Services\Legal\LegalArchiveException;
use App\Services\Legal\LegalFragment;
use App\Services\Legal\LegalRegistry;

require_once __DIR__ . '/legal-package-check.php';
require_once __DIR__ . '/legal-history-check.php';

/** A usage error (exit 2) or a rejection of the supplied evidence (exit 1), identified by a reason code only. */
final class LegalCandidateFailure extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly int $exit,
        public readonly ?string $option = null,
    ) {
        parent::__construct($reason);
    }
}

final class LegalCandidateVerifier
{
    public const EXIT_VERIFIED = 0;
    public const EXIT_REJECTED = 1;
    public const EXIT_USAGE = 2;
    public const TIMEZONE = 'Europe/Moscow';

    private const PREPARED = LegalPackageCheck::STATE_PREPARED;
    private const ACTIVE = 'ACTIVE';

    private const COMMANDS = [
        'prepared' => ['baseline' => null, 'candidate' => self::PREPARED, 'publication_date' => false],
        'first-activation' => ['baseline' => self::PREPARED, 'candidate' => self::ACTIVE, 'publication_date' => true],
        'update' => ['baseline' => self::ACTIVE, 'candidate' => self::ACTIVE, 'publication_date' => true],
        'rebuild' => ['baseline' => self::ACTIVE, 'candidate' => self::ACTIVE, 'publication_date' => false],
    ];
    private const SIDES = ['baseline', 'candidate'];
    private const SIDE_OPTIONS = ['tar', 'prefix', 'tar-sha256', 'registry-sha256', 'commit'];
    private const MAX_PATH_BYTES = 4096;

    /**
     * The whole run without any global input: arguments after the script name, and the current instant, from
     * which the Europe/Moscow calendar date is derived regardless of the process default timezone.
     *
     * @param list<string> $arguments
     * @return array{exit: int, output: string}
     */
    public static function run(array $arguments, DateTimeInterface $now): array
    {
        $command = null;
        $side = null;
        try {
            [$command, $options] = self::arguments($arguments);
            $rules = self::COMMANDS[$command];
            $today = DateTimeImmutable::createFromInterface($now)->setTimezone(new DateTimeZone(self::TIMEZONE))->format('Y-m-d');

            $sides = [];
            foreach (self::SIDES as $name) {
                if ($rules[$name] !== null) {
                    $side = $name;
                    $sides[$name] = self::verifySide($options, $name, $rules[$name]);
                }
            }
            $side = null;

            $history = match ($command) {
                'prepared' => null,
                'first-activation' => LegalHistoryCheck::firstActivation($sides['baseline']['registry'],
                    $sides['candidate']['registry'], $options['publication-date'], $today),
                'update' => LegalHistoryCheck::update($sides['baseline']['registry'],
                    $sides['candidate']['registry'], $options['publication-date'], $today),
                'rebuild' => LegalHistoryCheck::rebuild($sides['baseline']['registry'],
                    $sides['candidate']['registry'], $today),
            };

            $report = ['result' => 'verified', 'command' => $command, 'authorizes_release' => false];
            if ($history !== null) {
                $report['moscow_date'] = $today;
                if ($rules['publication_date']) {
                    $report['publication_date'] = $options['publication-date'];
                }
            }
            foreach ($sides as $name => $evidence) {
                $report[$name] = $evidence['report'];
            }
            if ($history !== null) {
                $report['history'] = $history;
            }
            $report['tools'] = self::tools();

            return self::result(self::EXIT_VERIFIED, $report);
        } catch (LegalCandidateFailure $e) {
            return self::failure($e->exit, $e->reason, $command, $side, $e->option);
        } catch (LegalArchiveException | ReleaseTarException $e) {
            return self::failure(self::EXIT_REJECTED, $e->reason, $command, $side);
        } catch (Throwable) {
            return self::failure(self::EXIT_REJECTED, 'internal_error', $command, $side);
        }
    }

    /**
     * @param list<string> $arguments
     * @return array{0: string, 1: array<string, string>} command and option name => value
     */
    private static function arguments(array $arguments): array
    {
        $command = $arguments[0] ?? '';
        if (! isset(self::COMMANDS[$command])) {
            throw new LegalCandidateFailure('usage_command', self::EXIT_USAGE);
        }
        $required = self::optionNames(self::COMMANDS[$command]);
        $known = [];
        foreach (self::COMMANDS as $rules) {
            $known = array_merge($known, self::optionNames($rules));
        }

        $options = [];
        foreach (array_slice($arguments, 1) as $argument) {
            if (preg_match('/^--([a-z0-9-]+)=(.*)$/Ds', $argument, $m) !== 1) {
                throw new LegalCandidateFailure('usage_argument', self::EXIT_USAGE);
            }
            [, $name, $value] = $m;
            if (! in_array($name, $known, true)) {
                throw new LegalCandidateFailure('usage_unknown_option', self::EXIT_USAGE);
            }
            if (! in_array($name, $required, true)) {
                throw new LegalCandidateFailure('usage_option_not_for_command', self::EXIT_USAGE, $name);
            }
            if (isset($options[$name])) {
                throw new LegalCandidateFailure('usage_duplicate_option', self::EXIT_USAGE, $name);
            }
            if ($value === '') {
                throw new LegalCandidateFailure('usage_empty_option', self::EXIT_USAGE, $name);
            }
            if (! self::validValue($name, $value)) {
                throw new LegalCandidateFailure('usage_invalid_value', self::EXIT_USAGE, $name);
            }
            $options[$name] = $value;
        }
        foreach ($required as $name) {
            if (! isset($options[$name])) {
                throw new LegalCandidateFailure('usage_missing_option', self::EXIT_USAGE, $name);
            }
        }

        return [$command, $options];
    }

    /** @return list<string> */
    private static function optionNames(array $rules): array
    {
        $names = [];
        foreach (self::SIDES as $side) {
            if ($rules[$side] !== null) {
                foreach (self::SIDE_OPTIONS as $option) {
                    $names[] = "$side-$option";
                }
            }
        }
        if ($rules['publication_date']) {
            $names[] = 'publication-date';
        }

        return $names;
    }

    private static function validValue(string $name, string $value): bool
    {
        if ($name === 'publication-date') {
            return preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $m) === 1
                && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
        }
        if (str_ends_with($name, '-sha256')) {
            return preg_match('/^[0-9a-f]{64}$/D', $value) === 1;
        }
        if (str_ends_with($name, '-commit')) {
            return preg_match('/^[0-9a-f]{40}(?:[0-9a-f]{24})?$/D', $value) === 1;
        }
        if (str_ends_with($name, '-prefix')) {
            return str_ends_with($value, '/') && ReleaseTarReader::pathViolation(substr($value, 0, -1)) === null;
        }

        // A local path only: a stream wrapper ("scheme:") or a UNC path could decompress or reach the network.
        return strlen($value) <= self::MAX_PATH_BYTES
            && preg_match('~[\x00-\x1F]|^[A-Za-z][A-Za-z0-9+.-]+:|^[\\\\/]{2}~', $value) === 0;
    }

    /**
     * One reader pass over one archive, bound to its three external pins.
     *
     * @param array<string, string> $options
     * @return array{registry: string, report: array<string, mixed>}
     */
    private static function verifySide(array $options, string $side, string $state): array
    {
        $path = $options["$side-tar"];
        self::assertUncompressedFile($path);

        $check = new LegalPackageCheck();
        $registry = null;
        $registryPath = LegalRegistry::ARCHIVE_ROOT . '/' . LegalRegistry::REGISTRY_FILE;
        $archive = ReleaseTarReader::read($path, [
            'prefix' => $options["$side-prefix"],
            'want_content' => [$check, 'wantsContent'],
            'visit' => static function (array $entry, ?string $content) use ($check, &$registry, $registryPath): void {
                $check->visit($entry, $content);
                if ($entry['type'] === 'file' && $entry['relative'] === $registryPath) {
                    $registry = $content;
                }
            },
        ]);

        if (! hash_equals($options["$side-tar-sha256"], $archive['archive_sha256'])) {
            throw new LegalCandidateFailure('pin_tar_mismatch', self::EXIT_REJECTED);
        }
        if ($archive['global_comment'] === null) {
            throw new LegalCandidateFailure('commit_missing', self::EXIT_REJECTED);
        }
        if (! hash_equals($options["$side-commit"], $archive['global_comment'])) {
            throw new LegalCandidateFailure('commit_mismatch', self::EXIT_REJECTED);
        }

        $summary = $state === self::PREPARED ? $check->verifyPrepared() : $check->verify();
        // verify() has already rejected a missing registry; the pin, the captured bytes and the checker agree.
        $actual = hash('sha256', (string) $registry);
        if ($registry === null || ! hash_equals($options["$side-registry-sha256"], $actual)
            || ! hash_equals($summary['registry_sha256'], $actual)) {
            throw new LegalCandidateFailure('pin_registry_mismatch', self::EXIT_REJECTED);
        }

        $report = ['state' => $state];
        if ($state === self::PREPARED) {
            $report['releasable'] = false;
        }

        return ['registry' => $registry, 'report' => $report + [
            'registry_sha256' => $actual,
            'tar_sha256' => $archive['archive_sha256'],
            'commit' => $archive['global_comment'],
            'artifacts' => $summary['artifacts'],
            'public_files' => $summary['public_files'],
        ]];
    }

    private static function assertUncompressedFile(string $path): void
    {
        clearstatcache(true, $path);
        if (@filetype($path) !== 'file') {
            throw new LegalCandidateFailure('input_not_regular_file', self::EXIT_REJECTED);
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new LegalCandidateFailure('input_unreadable', self::EXIT_REJECTED);
        }
        $magic = @fread($handle, 2);
        fclose($handle);
        if ($magic === false) {
            throw new LegalCandidateFailure('input_unreadable', self::EXIT_REJECTED);
        }
        if ($magic === "\x1f\x8b") {
            throw new LegalCandidateFailure('input_compressed', self::EXIT_REJECTED);
        }
    }

    /** @return array{php: string, sha256: array<string, string>} identities of the files this run loaded */
    private static function tools(): array
    {
        $files = [
            'scripts/release/verify-legal-candidate.php' => self::class,
            'scripts/release/legal-history-check.php' => LegalHistoryCheck::class,
            'scripts/release/legal-package-check.php' => LegalPackageCheck::class,
            'scripts/release/read-tar.php' => ReleaseTarReader::class,
            'app/Services/Legal/LegalArchiveException.php' => LegalArchiveException::class,
            'app/Services/Legal/LegalFragment.php' => LegalFragment::class,
            'app/Services/Legal/LegalRegistry.php' => LegalRegistry::class,
        ];
        $hashes = [];
        foreach ($files as $label => $class) {
            $hash = @hash_file('sha256', (string) (new ReflectionClass($class))->getFileName());
            if ($hash === false) {
                throw new LegalCandidateFailure('tool_unreadable', self::EXIT_REJECTED);
            }
            $hashes[$label] = $hash;
        }

        return ['php' => PHP_VERSION, 'sha256' => $hashes];
    }

    /** @return array{exit: int, output: string} */
    private static function failure(int $exit, string $reason, ?string $command, ?string $side, ?string $option = null): array
    {
        $report = ['result' => $exit === self::EXIT_USAGE ? 'usage_error' : 'rejected'];
        // $command is set only after it matched a known command; $option only ever holds a known option name.
        foreach (['command' => $command, 'side' => $side, 'option' => $option] as $field => $value) {
            if ($value !== null) {
                $report[$field] = $value;
            }
        }

        return self::result($exit, $report + ['reason' => $reason, 'authorizes_release' => false]);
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
    // Exit 0 means "verified": another PHP binary must not end that way without having verified anything.
    if (PHP_SAPI !== 'cli') {
        exit(LegalCandidateVerifier::EXIT_USAGE);
    }
    ini_set('display_errors', '0');
    ini_set('log_errors', '0');
    $outcome = LegalCandidateVerifier::run(array_values(array_slice($argv, 1)), new DateTimeImmutable('now'));
    echo $outcome['output'];
    exit($outcome['exit']);
}
