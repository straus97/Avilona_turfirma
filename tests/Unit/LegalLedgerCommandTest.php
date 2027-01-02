<?php

namespace Tests\Unit;

use FilesystemIterator;
use LegalLedgerVerifier;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

require_once dirname(__DIR__, 2) . '/scripts/release/verify-legal-ledger.php';
require_once __DIR__ . '/LegalLedgerCheckTest.php';

/**
 * NOV-PUBLIC-LEGAL-01 S1-B / Gates 1 and 2: the verify-only command (scripts/release/verify-legal-ledger.php).
 * Pure PHPUnit: synthetic ledgers, observations and evidence are written into a disposable directory of the
 * system temporary directory and removed afterwards. No test reads or writes a real ledger or document.
 */
class LegalLedgerCommandTest extends TestCase
{
    private const NOTE = "synthetic observation note\n";

    private string $root;
    private int $sets = 0;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'avilona-ledger-cli-' . bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($this->root, 0700));
    }

    protected function tearDown(): void
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() && ! $entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    // ------------------------------------------------------------------------------------- consistent

    public function test_a_consistent_ledger_copy_is_reported_without_authorizing_anything(): void
    {
        $ledger = self::published();
        $input = $this->materialize($ledger);
        $before = $this->snapshot();

        [$exit, $report, $output] = $this->cli('ledger', $input);

        $this->assertSame(0, $exit);
        $this->assertSame(['result', 'command', 'authorizes_release', 'domain', 'records', 'recorded_states',
            'not_verified'], array_keys($report));
        $this->assertSame(['consistent', 'ledger', false, 'SYNTHETIC', $ledger->count()],
            [$report['result'], $report['command'], $report['authorizes_release'], $report['domain'], $report['records']]);
        $this->assertSame('PUBLISHED', $report['recorded_states']['candidates'][0]['recorded_state']);
        foreach (['independent_custody_of_anchor_and_head', 'write_denial_of_the_real_ledger',
            'human_approvals_and_acceptances', 'provenance_of_pins_and_evidence', 'actual_publication_and_exposure',
            'legal_approval'] as $claim) {
            $this->assertContains($claim, $report['not_verified']);
        }
        $this->assertSanitized($output);
        $this->assertSame($before, $this->snapshot(), 'inputs unchanged and nothing created');
    }

    public function test_evidence_too_large_to_keep_in_memory_is_identified_by_size_and_hash(): void
    {
        $ledger = new SyntheticLegalLedger();
        $large = "%PDF-1.4\n" . str_repeat('synthetic ', 150000) . "\n%%EOF\n";
        $this->assertGreaterThan(\LegalLedgerCheck::MAX_CONTENT_BYTES, strlen($large));
        $ledger->approve('user-agreement');
        $ledger->files = ['large.pdf' => $large];
        $ledger->records[0]['evidence'] = [SyntheticLegalLedger::entry('large.pdf', $large)];
        $ledger->records[0]['identity']['public_artifact']['bytes'] = strlen($large);
        $ledger->records[0]['identity']['public_artifact']['sha256'] = hash('sha256', $large);

        $this->assertSame(0, $this->cli('ledger', $this->materialize($ledger))[0]);
    }

    public function test_time_observations_are_reported_for_the_whole_step_and_for_its_start(): void
    {
        foreach (['time' => ['before', 'after'], 'time-start' => ['before']] as $command => $phases) {
            $input = $this->observation($phases);
            $before = $this->snapshot();

            [$exit, $report, $output] = $this->cli($command, $input);

            $this->assertSame(0, $exit, $output);
            $this->assertSame(['consistent', $command, false, 'SYNTHETIC', 'first-activation'],
                [$report['result'], $report['command'], $report['authorizes_release'], $report['domain'], $report['mode']]);
            $this->assertSame($command === 'time' ? 'before_and_after' : 'before_only', $report['checkpoint']);
            $this->assertContains('time_source_authenticity', $report['not_verified']);
            $this->assertContains('reference_device_independence', $report['not_verified']);
            $this->assertSanitized($output);
            $this->assertSame($before, $this->snapshot());
        }
    }

    // ------------------------------------------------------------------------------------- inconsistent

    public function test_an_inconsistent_ledger_is_reported_by_reason_and_sequence_only(): void
    {
        $ledger = self::published();
        $input = $this->materialize($ledger);
        $record = $input['chain-dir'] . DIRECTORY_SEPARATOR . '0001-ARTIFACT_APPROVAL.json';
        $evidence = $input['evidence-dir'] . DIRECTORY_SEPARATOR . $ledger->records[0]['evidence'][0]['file'];

        $cases = [
            'ledger_head_mismatch' => ['head-sha256' => str_repeat('a', 64)],
            'ledger_domain_mismatch' => ['domain' => 'REAL'],
        ];
        foreach ($cases as $reason => $change) {
            $this->assertInconsistent($reason, $this->cli('ledger', $change + $input), $reason);
        }

        $bytes = file_get_contents($evidence);
        file_put_contents($evidence, $bytes . 'x');
        $this->assertSame(1, $this->assertInconsistent('ledger_evidence_mismatch', $this->cli('ledger', $input))['sequence']);
        unlink($evidence);
        $this->assertInconsistent('ledger_evidence_missing', $this->cli('ledger', $input));
        file_put_contents($evidence, $bytes);
        file_put_contents($input['evidence-dir'] . '/unlisted.txt', "x\n");
        $this->assertInconsistent('ledger_evidence_unreferenced', $this->cli('ledger', $input));
        unlink($input['evidence-dir'] . '/unlisted.txt');
        $this->assertSame(0, $this->cli('ledger', $input)[0]);

        $valid = file_get_contents($record);
        file_put_contents($record, str_replace("\n", "\r\n", $valid));
        $this->assertInconsistent('ledger_record_encoding', $this->cli('ledger', $input));
        file_put_contents($record, str_repeat('x', \LegalLedgerCheck::MAX_RECORD_BYTES + 10));
        $this->assertInconsistent('ledger_record_size', $this->cli('ledger', $input));
        file_put_contents($record, str_replace('synthetic-source', 'synthetic-forged', $valid));
        $this->assertSame(2, $this->assertInconsistent('ledger_chain_broken', $this->cli('ledger', $input))['sequence']);
        file_put_contents($record, $valid);
        file_put_contents($input['chain-dir'] . '/readme.txt', "x\n");
        $this->assertInconsistent('ledger_file_name', $this->cli('ledger', $input));
    }

    public function test_a_gzip_that_does_not_expand_to_the_recorded_tar_is_inconsistent(): void
    {
        $ledger = new SyntheticLegalLedger();
        $base = $ledger->baseline();
        $package = $ledger->package($ledger->candidate('FIRST_ACTIVATION', $base['activePin'], $base['baseline']));
        $ledger->records[$ledger->sequence($package) - 1]['identity']['tar_sha256'] = hash('sha256', 'another TAR');

        $this->assertInconsistent('ledger_gzip_tar_mismatch', $this->cli('ledger', $this->materialize($ledger)));
    }

    public function test_a_rejected_observation_stops_without_retry(): void
    {
        $input = $this->observation(['before', 'after'], ['12:00:00', '23:50:00']);
        $report = $this->assertInconsistent('time_midnight_guard', $this->cli('time', $input));
        $this->assertSame(['after', 'RECORD_OUTCOME_UNCERTAIN_IF_OUTCOME_NOT_ESTABLISHED', true, false],
            [$report['phase'], $report['required_action'], $report['stop'], $report['automatic_retry']]);

        $input = $this->observation(['before'], ['23:50:00']);
        $report = $this->assertInconsistent('time_midnight_guard', $this->cli('time-start', $input));
        $this->assertSame(['before', 'STOP_WITHOUT_RETRY'], [$report['phase'], $report['required_action']]);

        // A failure before the record is even read still stops the step.
        $input['observation'] = $this->root . DIRECTORY_SEPARATOR . 'nowhere.json';
        $report = $this->assertInconsistent('input_not_regular_file', $this->cli('time', $input));
        $this->assertSame(['STOP_WITHOUT_RETRY', true, false],
            [$report['required_action'], $report['stop'], $report['automatic_retry']]);
    }

    public function test_input_failures_never_suggest_abandoning_an_attempted_candidate(): void
    {
        $uncertain = 'RECORD_OUTCOME_UNCERTAIN_IF_OUTCOME_NOT_ESTABLISHED';
        $required = fn (array $report): array
            => [$report['required_action'] ?? null, $report['if_attempt_occurred'] ?? null];

        // A full attempt record that was already expired before the action.
        $full = $this->observation(['before', 'after'], planned: '2027-01-14');
        $report = $this->assertInconsistent('time_expired', $this->cli('time', $full));
        $this->assertSame(['before', [$uncertain, null]], [$report['phase'], $required($report)]);
        // The same expiry found by the pre-action check abandons the candidate.
        $start = $this->observation(['before'], planned: '2027-01-14');
        $report = $this->assertInconsistent('time_expired', $this->cli('time-start', $start));
        $this->assertSame(['ABANDON_CANDIDATE', null], $required($report));

        // Evidence that cannot be used, after the record was read.
        $input = $this->observation(['before', 'after']);
        $note = $input['evidence-dir'] . DIRECTORY_SEPARATOR . 'note.txt';
        $report = $this->assertInconsistent('input_not_directory',
            $this->cli('time', ['evidence-dir' => $note] + $input));
        $this->assertSame([$uncertain, null], $required($report));
        mkdir($input['evidence-dir'] . DIRECTORY_SEPARATOR . 'nested');
        $report = $this->assertInconsistent('input_not_regular_file', $this->cli('time', $input));
        $this->assertSame([$uncertain, null], $required($report));
        rmdir($input['evidence-dir'] . DIRECTORY_SEPARATOR . 'nested');
        file_put_contents($note, "changed\n");
        $report = $this->assertInconsistent('time_evidence_mismatch', $this->cli('time', $input));
        $this->assertSame([$uncertain, null], $required($report));

        // The step is not known: STOP, and the obligation stays in the report.
        $report = $this->assertInconsistent('input_not_regular_file',
            $this->cli('time', ['observation' => $this->root . DIRECTORY_SEPARATOR . 'nowhere.json'] + $input));
        $this->assertSame(['STOP_WITHOUT_RETRY', $uncertain], $required($report));
        file_put_contents($input['observation'], "{\n");
        $report = $this->assertInconsistent('time_record_json', $this->cli('time', $input));
        $this->assertSame(['STOP_WITHOUT_RETRY', $uncertain], $required($report));

        // The pre-action check with unusable evidence, and another step.
        $start = $this->observation(['before']);
        $report = $this->assertInconsistent('input_not_directory',
            $this->cli('time-start', ['evidence-dir' => $this->root . DIRECTORY_SEPARATOR . 'none'] + $start));
        $this->assertSame(['STOP_WITHOUT_RETRY', $uncertain], $required($report));
        $build = $this->observation(['before', 'after'], step: 'build');
        $report = $this->assertInconsistent('input_not_directory',
            $this->cli('time', ['evidence-dir' => $this->root . DIRECTORY_SEPARATOR . 'none'] + $build));
        $this->assertSame(['STOP_WITHOUT_RETRY', null], $required($report));

        // A usage error checked nothing either. Only the time commands carry the obligation.
        foreach (['time', 'time-start'] as $command) {
            foreach ([['--domain=SYNTHETIC'], ['--domain=SYNTHETIC', '--force=1']] as $arguments) {
                $report = json_decode(LegalLedgerVerifier::run([$command, ...$arguments])['output'], true, 16,
                    JSON_THROW_ON_ERROR);
                $this->assertSame(['usage_error', 'STOP_WITHOUT_RETRY', $uncertain, true, false], [$report['result'],
                    ...$required($report), $report['stop'], $report['automatic_retry']], $command);
            }
        }
        $report = json_decode(LegalLedgerVerifier::run(['ledger'])['output'], true, 16, JSON_THROW_ON_ERROR);
        $this->assertSame(['result', 'option', 'reason', 'authorizes_release'], array_keys($report));
    }

    public function test_input_paths_must_be_plain_separated_local_entries(): void
    {
        $input = $this->materialize(self::published());
        $chain = $input['chain-dir'];
        $evidence = $input['evidence-dir'];
        $anchor = $input['anchor'];
        copy($anchor, "$chain/anchor.json");
        mkdir("$evidence/nested-evidence");

        $cases = [
            ['input_not_directory', ['chain-dir' => "$chain-missing"]],
            ['input_not_directory', ['chain-dir' => $anchor]],
            ['input_not_directory', ['evidence-dir' => $anchor]],
            ['input_not_regular_file', ['anchor' => $evidence]],
            ['input_not_separated', ['evidence-dir' => $chain]],
            ['input_not_separated', ['anchor' => "$chain/anchor.json"]],
            ['input_not_separated', ['chain-dir' => dirname($chain)]],
            ['input_not_regular_file', []],
        ];
        foreach ($cases as [$reason, $change]) {
            $this->assertInconsistent($reason, $this->cli('ledger', $change + $input), json_encode(array_keys($change)));
        }
        rmdir("$evidence/nested-evidence");
        unlink("$chain/anchor.json");
        $this->assertSame(0, $this->cli('ledger', $input)[0]);

        // A redirected directory is not the directory it names.
        $link = $this->root . DIRECTORY_SEPARATOR . 'redirected';
        if (PHP_OS_FAMILY === 'Windows') {
            exec('cmd /c mklink /J ' . escapeshellarg($link) . ' ' . escapeshellarg($chain) . ' 2>NUL', $ignored, $made);
        } else {
            $made = symlink($chain, $link) ? 0 : 1;
        }
        $this->assertSame(0, $made, 'the directory link for this test could not be created');
        try {
            [$exit, $report] = $this->cli('ledger', ['chain-dir' => $link] + $input);
            $this->assertSame(1, $exit);
            $this->assertContains($report['reason'], ['input_not_directory', 'input_not_canonical']);
        } finally {
            PHP_OS_FAMILY === 'Windows' ? rmdir($link) : unlink($link);
        }
        $this->assertSame(0, $this->cli('ledger', $input)[0], 'the link target is untouched');

        $time = $this->observation(['before', 'after']);
        $inside = $time['evidence-dir'] . DIRECTORY_SEPARATOR . 'record.json';
        copy($time['observation'], $inside);
        $this->assertInconsistent('input_not_separated', $this->cli('time', ['observation' => $inside] + $time));
    }

    // ------------------------------------------------------------------------------------- usage

    public function test_arguments_are_strict_and_never_defaulted(): void
    {
        $input = $this->materialize(self::published());
        $time = $this->observation(['before', 'after']);
        $valid = self::arguments('ledger', $input);

        $cases = [
            'no command' => [[], 'usage_command'],
            'unknown command' => [['append'], 'usage_command'],
            'draft command' => [['draft', ...array_slice($valid, 1)], 'usage_command'],
            'positional' => [[...$valid, 'extra'], 'usage_argument'],
            'flag without value' => [[...$valid, '--force'], 'usage_argument'],
            'space instead of =' => [['ledger', '--domain', 'SYNTHETIC'], 'usage_argument'],
            'unknown option' => [[...$valid, '--output=x'], 'usage_unknown_option'],
            'option of another command' => [[...$valid, '--observation=' . $time['observation']],
                'usage_option_not_for_command'],
            'duplicate' => [[...$valid, '--domain=SYNTHETIC'], 'usage_duplicate_option'],
            'empty' => [['ledger', '--domain='], 'usage_empty_option'],
            'domain' => [['ledger', '--domain=synthetic'], 'usage_invalid_value'],
            'head' => [['ledger', '--head-sha256=' . str_repeat('A', 64)], 'usage_invalid_value'],
            'short head' => [['ledger', '--head-sha256=abc'], 'usage_invalid_value'],
        ];
        foreach (['relative' => 'chain', 'dot segments' => $input['chain-dir'] . '/../chain',
            'network share' => '\\\\server\\share\\chain', 'stream wrapper' => 'file:///C:/chain',
            'phar' => 'phar://C:/chain', 'data stream' => $input['chain-dir'] . ':stream',
            'device' => $this->root . '/NUL', 'root only' => 'C:/'] as $label => $path) {
            $cases["path: $label"] = [['ledger', "--chain-dir=$path"], 'usage_invalid_value'];
        }
        foreach (['ledger' => $input, 'time' => $time, 'time-start' => $time] as $command => $options) {
            foreach (array_keys($options) as $name) {
                $less = $options;
                unset($less[$name]);
                $cases["$command without $name"] = [self::arguments($command, $less), 'usage_missing_option'];
            }
        }

        $before = $this->snapshot();
        // Nothing is taken from the environment.
        putenv('LEDGER_HEAD_SHA256=' . $input['head-sha256']);
        putenv('HEAD_SHA256=' . $input['head-sha256']);
        try {
            foreach ($cases as $label => [$arguments, $reason]) {
                $outcome = LegalLedgerVerifier::run($arguments);
                $report = json_decode($outcome['output'], true, 16, JSON_THROW_ON_ERROR);
                $this->assertSame([2, 'usage_error', $reason, false],
                    [$outcome['exit'], $report['result'], $report['reason'], $report['authorizes_release']], $label);
                $this->assertSanitized($outcome['output'], $label);
            }
        } finally {
            putenv('LEDGER_HEAD_SHA256');
            putenv('HEAD_SHA256');
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_diagnostics_never_repeat_paths_values_or_record_content(): void
    {
        $marker = 'PRIVATEMARKER';
        $ledger = new SyntheticLegalLedger();
        $ledger->approve('user-agreement');
        $ledger->records[0]['provenance']['derived_by_role'] = $marker;
        $input = $this->materialize($ledger, $marker);

        foreach ([
            $this->cli('ledger', $input),
            $this->cli('ledger', ['anchor' => "{$this->root}/$marker.json"] + $input),
            $this->cli('ledger', ['head-sha256' => $marker] + $input),
        ] as [$exit, $report, $output]) {
            $this->assertContains($exit, [1, 2]);
            $this->assertStringNotContainsString($marker, $output);
            $this->assertSanitized($output);
        }
        $unknown = LegalLedgerVerifier::run(['ledger', "--$marker=1"])['output'];
        $this->assertStringNotContainsStringIgnoringCase($marker, $unknown);
        $command = LegalLedgerVerifier::run([$marker])['output'];
        $this->assertStringNotContainsString($marker, $command);
    }

    // ------------------------------------------------------------------------------------- script and source

    public function test_the_script_runs_standalone_with_the_documented_exit_codes(): void
    {
        $ledger = $this->materialize(self::published());
        $script = dirname(__DIR__, 2) . '/scripts/release/verify-legal-ledger.php';
        $before = $this->snapshot();

        foreach ([
            0 => self::arguments('ledger', $ledger),
            1 => self::arguments('ledger', ['head-sha256' => str_repeat('b', 64)] + $ledger),
            2 => ['ledger'],
        ] as $expected => $arguments) {
            $process = proc_open([PHP_BINARY, $script, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes, $this->root);
            $this->assertIsResource($process);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);

            $this->assertSame($expected, proc_close($process), $stdout . $stderr);
            $this->assertSame('', $stderr);
            $this->assertSame(LegalLedgerVerifier::run($arguments)['output'], $stdout);
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_command_has_no_write_process_network_clock_or_bootstrap_path(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/scripts/release/verify-legal-ledger.php');
        $code = (string) preg_replace('~/\*.*?\*/|(?<![:\'])//[^\n]*~s', '', $source);

        foreach ([
            'writes' => '/\b(?:fwrite|fputs|file_put_contents|unlink|rename|copy|mkdir|rmdir|touch|chmod|ftruncate|tempnam|tmpfile|symlink|link|fputcsv|error_log)\s*\(/',
            'process and network' => '/\b(?:proc_open|popen|exec|shell_exec|system|passthru|curl_\w+|fsockopen|stream_socket_\w+)\s*\(|`/',
            // Function calls only: the command has a method of its own named time().
            'clock' => '/(?<!::)(?<!function )\b(?:time|date|gmdate|mktime|strtotime|microtime|hrtime)\s*\(|\bCarbon|[\'"]now[\'"]|\bDateTime/',
            'bootstrap and environment' => '/bootstrap\/|vendor\/autoload|\b(?:getenv|putenv|env|config)\s*\(|\$_[A-Z]+\b/',
        ] as $label => $pattern) {
            $this->assertSame(0, preg_match($pattern, $code, $found), "$label: " . ($found[0] ?? ''));
        }
        $this->assertSame(1, preg_match_all('/\bfopen\s*\(/', $code));
        $this->assertStringContainsString("fopen(\"\$directory/\$name\", 'rb')", $code);
        foreach (['parsePrepared', 'checkPreparedTar', 'verifyPrepared'] as $entryPoint) {
            $this->assertStringNotContainsString($entryPoint, $code);
        }
    }

    // ------------------------------------------------------------------------------------- helpers

    private static function published(): SyntheticLegalLedger
    {
        $ledger = new SyntheticLegalLedger();
        $ledger->published();

        return $ledger;
    }

    /** @return array<string, string> the ledger options for a fresh copy of the synthetic ledger */
    private function materialize(SyntheticLegalLedger $ledger, string $name = 'set'): array
    {
        $set = $this->root . DIRECTORY_SEPARATOR . $name . '-' . (++$this->sets);
        $chain = $set . DIRECTORY_SEPARATOR . 'chain';
        $evidence = $set . DIRECTORY_SEPARATOR . 'evidence';
        $anchor = $set . DIRECTORY_SEPARATOR . 'anchor.json';
        mkdir($set);
        mkdir($chain);
        mkdir($evidence);
        foreach ($ledger->recordFiles() as $file => $bytes) {
            file_put_contents($chain . DIRECTORY_SEPARATOR . $file, $bytes);
        }
        foreach ($ledger->files as $file => $bytes) {
            file_put_contents($evidence . DIRECTORY_SEPARATOR . $file, $bytes);
        }
        file_put_contents($anchor, $ledger->anchor());

        return ['domain' => $ledger->domain, 'chain-dir' => $chain, 'anchor' => $anchor,
            'head-sha256' => $ledger->head(), 'evidence-dir' => $evidence];
    }

    /**
     * @param list<string> $phases
     * @param list<string>|null $clocks the Moscow time every synthetic clock shows, per phase
     * @return array<string, string>
     */
    private function observation(array $phases, ?array $clocks = null, string $step = 'publication-attempt',
        string $planned = '2027-01-15'): array
    {
        $clocks ??= ['12:00:00', '12:05:00'];
        $observations = [];
        foreach ($phases as $i => $phase) {
            $reading = ['utc' => sprintf('2027-01-15T%02d%sZ', (int) substr($clocks[$i], 0, 2) - 3, substr($clocks[$i], 2)),
                'moscow' => "2027-01-15T{$clocks[$i]}+03:00", 'uncertainty_seconds' => 1];
            $observations[] = [
                'phase' => $phase,
                'observer_role' => 'owner',
                'moscow_date' => '2027-01-15',
                'host' => $reading,
                'references' => [
                    ['device' => 'device-a', 'source' => 'source-a'] + $reading,
                    ['device' => 'device-b', 'source' => 'source-b'] + $reading,
                ],
                'max_deviation_seconds' => 0,
                'evidence' => [['file' => 'note.txt', 'bytes' => strlen(self::NOTE), 'sha256' => hash('sha256', self::NOTE)]],
            ];
        }
        $record = ['record_id' => 'SYN-TIME-1', 'domain' => 'SYNTHETIC', 'step' => $step,
            'mode' => 'first-activation', 'publication_date' => $planned, 'observations' => $observations];

        $set = $this->root . DIRECTORY_SEPARATOR . 'time-' . (++$this->sets);
        $evidence = $set . DIRECTORY_SEPARATOR . 'evidence';
        $file = $set . DIRECTORY_SEPARATOR . 'observation.json';
        mkdir($set);
        mkdir($evidence);
        file_put_contents($evidence . DIRECTORY_SEPARATOR . 'note.txt', self::NOTE);
        file_put_contents($file, json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        return ['domain' => 'SYNTHETIC', 'observation' => $file, 'evidence-dir' => $evidence];
    }

    /** @return list<string> */
    private static function arguments(string $command, array $options): array
    {
        $arguments = [$command];
        foreach ($options as $name => $value) {
            $arguments[] = "--$name=$value";
        }

        return $arguments;
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: string} exit code, decoded report, raw output */
    private function cli(string $command, array $options): array
    {
        $outcome = LegalLedgerVerifier::run(self::arguments($command, $options));

        return [$outcome['exit'], json_decode($outcome['output'], true, 16, JSON_THROW_ON_ERROR), $outcome['output']];
    }

    private function assertInconsistent(string $reason, array $run, string $label = ''): array
    {
        [$exit, $report, $output] = $run;
        $this->assertSame([1, 'inconsistent', $reason, false],
            [$exit, $report['result'], $report['reason'] ?? null, $report['authorizes_release']], $label);
        $this->assertArrayNotHasKey('recorded_states', $report, 'no partial result');
        $this->assertSanitized($output, $label);

        return $report;
    }

    /** No path of the inputs and no hash appears in any report. */
    private function assertSanitized(string $output, string $label = ''): void
    {
        $this->assertStringNotContainsString(basename($this->root), $output, $label);
        $this->assertSame(0, preg_match('/[0-9a-f]{40}/', $output), "$label: a hash is printed");
    }

    /** Every file and directory below the disposable root, with its content hash. */
    private function snapshot(): array
    {
        $found = [];
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST);
        foreach ($entries as $entry) {
            $found[$entry->getPathname()] = $entry->isDir() ? 'dir' : hash_file('sha256', $entry->getPathname());
        }
        ksort($found);

        return $found;
    }
}
