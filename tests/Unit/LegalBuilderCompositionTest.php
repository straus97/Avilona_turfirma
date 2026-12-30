<?php

namespace Tests\Unit;

use App\Services\Legal\LegalRegistry;
use PHPUnit\Framework\TestCase;
use ReleaseTarReader;

require_once dirname(__DIR__, 2) . '/scripts/release/read-tar.php';

/**
 * NOV-PUBLIC-LEGAL-01 S1-B: the explicit legal archive state of scripts/release/build-public-package.php and its
 * composition with the legal stage. Pure PHPUnit, no application boot.
 *
 * The real builder and its dependencies are copied into a disposable git repository in a unique temporary directory
 * outside the project and run there as a separate process. Every document, reference, date and manifest is
 * synthetic. The repository has no remote, reads no system or global git configuration and is removed by the same
 * test. GIT_TRACE is set only for the builder process, to see whether `git archive` was reached.
 */
class LegalBuilderCompositionTest extends TestCase
{
    private const DAY = '2001-02-03';
    private const ARCHIVE = 'resources/legal-archive';
    private const RULE = '^resources/legal-archive/';
    private const MANIFEST = 'scripts/release/public-package-manifest.json';
    private const REGISTRY = self::ARCHIVE . '/registry.json';
    private const FRAGMENT_PATH = self::ARCHIVE . '/versions/inquiry-consent-text/rev-0001/fragment.html';
    private const UA_ARCHIVED = self::ARCHIVE . '/versions/user-agreement/rev-0001/document.pdf';
    private const UA_PUBLIC = 'public/documents/User_Agreement.pdf';

    /** The candidate files the builder process needs, copied as they are now. */
    private const TOOLS = [
        'scripts/release/build-public-package.php',
        'scripts/release/read-tar.php',
        'scripts/release/legal-build-stage.php',
        'scripts/release/legal-package-check.php',
        'app/Services/Legal/LegalArchiveException.php',
        'app/Services/Legal/LegalFragment.php',
        'app/Services/Legal/LegalRegistry.php',
    ];
    private const LEGAL_STAGE_TOOLS = ['scripts/release/legal-build-stage.php', 'scripts/release/legal-package-check.php'];

    private const ASSETS = [
        'personal-data-policy' => 'documents/Policy_regarding_the_protection_and_processing_of_personal_data.pdf',
        'separate-services-terms' => 'documents/Public_offer_for_ticket_sales_and_hotel_bookings.pdf',
        'tour-product-terms' => 'documents/Public_offer_to_conclude_an_agreement_on_the_sale_of_a_tourism_product.pdf',
        'travel-memo-general' => 'documents/Reminder_for_those_traveling_abroad_general.pdf',
        'user-agreement' => 'documents/User_Agreement.pdf',
    ];

    private const FRAGMENT = "<h1>Synthetic composition consent</h1>\n"
        . "<p>Read the <a href=\"%%LEGAL_LINK:POLICY%%\" target=\"_blank\" rel=\"noopener\">synthetic policy</a>.</p>\n";

    // Prepared in advance: [bytes, sha256] of the authored fixtures. The pin is never read from a candidate.
    private const FRAGMENT_PIN = [140, '98f33c5592258b138ac31ae88737f83b682f445b6e0fdf61d23f7db68aeaf58f'];
    private const PDF_PINS = [
        'personal-data-policy' => [69, '25bc3334ed261a417086494546462f982bdbdd8a8125f4a7165441f7c9c499b3'],
        'separate-services-terms' => [72, 'd411ba1d64844d5a96c7c78382785834a6ae0f1d35894177586523cd834811bd'],
        'tour-product-terms' => [67, '4cfb19d51e0323d880a7d13a1ff9af5469eb93458c2c90a001cae5fadb3d79ca'],
        'travel-memo-general' => [68, '670e26f434e5ee60e96efb901f2382ff6eb34e5613d50cdd737f5009887bc829'],
        'user-agreement' => [63, '8e93c4816a9158b39dfb5bc387eaa3b34ac9367253424610d4dd37cf79a6ef5d'],
    ];
    private const REGISTRY_PIN = [6843, '5e6365291c41f0d54f946b137c62cd6e8a9c467e5d10a18d8bcfd9b26b1dc584'];

    private ?string $root = null;
    /** @var array{0: int, 1: int} [dev, ino] of the fixture directory at creation */
    private array $identity;

    protected function tearDown(): void
    {
        $retained = [];
        if ($this->root !== null) {
            $retained = self::removeTree($this->root, $this->root, $this->identity);
            $this->root = null;
        }
        parent::tearDown();
        $this->assertSame([], $retained, 'fixture cleanup failed; these paths were retained');
    }

    // ------------------------------------------------------------------------------- 1. NOT_ACTIVE compatibility

    public function test_not_active_output_keeps_the_previous_contract_and_loads_no_legal_stage(): void
    {
        $this->fixture(withLegalStage: false);
        $files = self::plainFiles();
        $this->commits(['base' => self::tree($files, self::manifest())]);
        $sha = $this->revision('base');
        $out = $this->root . DIRECTORY_SEPARATOR . 'out';

        [$code, $stdout, $stderr, $trace] = $this->build(["--out=$out", '--rev=base']);

        $this->assertSame([0, ''], [$code, $stderr]);
        $this->assertStringContainsString('built-in: git archive', $trace, 'control: the trace does record git archive');
        $base = 'avilona-public-' . substr($sha, 0, 12);
        $this->assertSame([".", "..", "$base.files.txt", "$base.tar.gz", "$base.tar.gz.sha256"], scandir($out));

        // The listing, package, checksum and report that the builder without the state field produced.
        $paths = array_keys($files);
        sort($paths, SORT_STRING);
        $this->assertSame(
            "commit $sha\nfiles " . count($paths) . "\nlegal_archive NOT_ACTIVE\n" . implode("\n", $paths) . "\n",
            file_get_contents("$out/$base.files.txt")
        );
        $expected = $this->root . '/io/expected.tar';
        $this->git(['archive', '--format=tar', "--prefix=$base/", '-o', $expected, $sha, '--', 'artisan', 'app', 'public']);
        $gz = gzopen("$expected.gz", 'wb9');
        gzwrite($gz, (string) file_get_contents($expected));
        gzclose($gz);
        $package = (string) file_get_contents("$out/$base.tar.gz");
        $this->assertSame(hash_file('sha256', "$expected.gz"), hash('sha256', $package), 'git archive, gzip level 9');
        $this->assertSame(hash('sha256', $package) . "  $base.tar.gz\n", file_get_contents("$out/$base.tar.gz.sha256"));
        $this->assertSame(
            sprintf("OK commit=%s files=%d bytes=%d sha256=%s legal_archive=NOT_ACTIVE\n%s\n", $sha, count($paths),
                strlen($package), hash('sha256', $package), realpath($out) . "/$base.tar.gz"),
            $stdout
        );
        $this->assertSame([], $this->leftInBuilderTemp());
    }

    // ------------------------------------------------------------------------------- 2. the state field

    public function test_the_state_must_be_declared_exactly_once_in_the_selected_revision(): void
    {
        $this->fixture();
        $valid = self::manifest();
        $field = '"legal_archive": "NOT_ACTIVE"';
        $this->assertSame(1, substr_count($valid, $field));
        $escaped = '"legal\u005farchive": "NOT_ACTIVE"';
        $with = static fn (string $replacement): string => str_replace($field, $replacement, $valid);

        $variants = [
            'missing' => $with('"other": "NOT_ACTIVE"'),
            'unsupported' => $with('"legal_archive": "ON"'),
            'lowercase' => $with('"legal_archive": "not_active"'),
            'boolean' => $with('"legal_archive": false'),
            'null' => $with('"legal_archive": null'),
            'list' => $with('"legal_archive": ["NOT_ACTIVE"]'),
            'duplicated' => $with('"legal_archive": "ACTIVE", ' . $field),
            'nested-only' => $with('"nested": {' . $field . '}'),
            'nested-too' => $with($field . ', "nested": {' . $field . '}'),
            'escaped-only' => $with($escaped),
            'escaped-duplicate' => $with($field . ', "legal\u005farchive": "ACTIVE"'),
            'escape-elsewhere' => $with($field . ', "note": "\u0041"'),
        ];
        $trees = ['good' => self::tree(self::plainFiles(), $valid)];
        foreach ($variants as $label => $manifest) {
            $this->assertIsArray(json_decode($manifest, true), "$label is valid JSON, so only the state rule can reject it");
            $trees[$label] = self::tree(self::plainFiles(), $manifest);
        }
        $trees['not-json'] = self::tree(self::plainFiles(), substr($valid, 0, -3));
        $this->commits($trees);

        foreach (array_keys($variants) as $label) {
            $this->assertRejected([$this->newOut(), "--rev=$label"], 'must declare "legal_archive" exactly once', $label);
        }
        $this->assertRejected([$this->newOut(), '--rev=not-json'], 'is not valid JSON', 'not-json');

        // The working-tree manifest of the fixture is not JSON at all: only the selected revision's is read.
        [$code, , $stderr] = $this->build(['--out=' . $this->root . '/out', '--rev=good']);
        $this->assertSame([0, ''], [$code, $stderr]);
    }

    // ------------------------------------------------------------------------------- 3. state and lists

    public function test_the_manifest_lists_must_agree_with_the_state(): void
    {
        $this->fixture();
        $spec = static fn (string ...$add): callable => static fn (array $m): array => ['archive_pathspecs' => [...$m['archive_pathspecs'], ...$add]] + $m;
        $rule = static fn (string ...$add): callable => static fn (array $m): array => ['allow_regex' => [...$m['allow_regex'], ...$add]] + $m;
        $without = static fn (string $list, string $value): callable => static fn (array $m): array => [$list => array_values(array_diff($m[$list], [$value]))] + $m;

        $notActive = [
            'na-pathspec' => $spec(self::ARCHIVE),
            'na-exclude' => $spec(':(exclude)resources/Legal-Archive'),
            'na-rule' => $rule(self::RULE),
            'na-escaped-rule' => $rule('^resources/legal\-archive/'),
        ];
        $active = [
            'a-no-pathspec' => $without('archive_pathspecs', self::ARCHIVE),
            'a-no-rule' => $without('allow_regex', self::RULE),
            'a-two-pathspecs' => $spec(self::ARCHIVE),
            'a-extra-pathspec' => $spec(self::ARCHIVE . '/versions'),
            'a-extra-rule' => $rule('^resources/legal-archive/versions/'),
            'a-required' => static fn (array $m): array => ['required_files' => [...$m['required_files'], self::REGISTRY]] + $m,
            'a-loose-rule' => static fn (array $m): array => ['allow_regex' => str_replace(self::RULE, '^resources/legal-archive', $m['allow_regex'])] + $m,
        ];
        $trees = [];
        foreach ($notActive as $label => $change) {
            $trees[$label] = self::tree(self::plainFiles(), self::manifest($change));
        }
        foreach ($active as $label => $change) {
            $trees[$label] = self::tree(self::activeFiles(), self::manifest($change, 'ACTIVE'));
        }
        $this->commits($trees);

        foreach (array_keys($notActive) as $label) {
            $this->assertRejected([$this->newOut(), "--rev=$label"], 'legal_archive=NOT_ACTIVE must not name', $label);
        }
        foreach (array_keys($active) as $label) {
            $this->assertRejected([$this->newOut(), "--rev=$label", self::pin()], 'legal_archive=ACTIVE must name the archive exactly', $label);
        }
    }

    // ------------------------------------------------------------------------------- 4. NOT_ACTIVE

    public function test_not_active_rejects_any_archive_spelling_and_any_pin(): void
    {
        $this->fixture();
        $this->commits([
            'base' => self::tree(self::plainFiles(), self::manifest()),
            'entry' => self::tree(self::plainFiles() + [self::REGISTRY => "{}\n"], self::manifest()),
            'alias' => self::tree(self::plainFiles() + ['resources/Legal-Archive/note.txt' => "synthetic\n"], self::manifest()),
        ]);

        foreach (['entry', 'alias'] as $label) {
            $this->assertRejected([$this->newOut(), "--rev=$label"], 'NOT_ACTIVE forbids any entry', $label);
        }
        $this->assertRejected([$this->newOut(), '--rev=base', self::pin()], 'does not accept --legal-registry-sha256', 'pin supplied');
    }

    // ------------------------------------------------------------------------------- 5. ACTIVE without an archive

    public function test_active_without_the_archive_fails_before_git_archive(): void
    {
        $this->fixture();
        $this->commits(['empty' => self::tree(self::plainFiles(), self::manifest(state: 'ACTIVE'))]);

        $this->assertRejected([$this->newOut(), '--rev=empty', self::pin()],
            'legal_archive=ACTIVE requires the directory resources/legal-archive', 'no archive');
    }

    // ------------------------------------------------------------------------------- 6. arguments and pin

    public function test_only_strict_arguments_and_a_well_formed_matching_pin_are_accepted(): void
    {
        $this->fixture();
        $this->commits(['ok' => self::tree(self::activeFiles(), self::manifest(state: 'ACTIVE'))]);
        $out = $this->newOut();
        $rev = '--rev=ok';
        $pin = self::pin();
        $path = substr($out, strlen('--out='));
        $refused = 'unknown, malformed or empty argument';

        foreach ([
            'unknown option' => [$out, $rev, $pin, '--unknown=1'],
            'unknown flag' => [$out, $rev, $pin, '--verbose'],
            'short option' => [$out, $rev, $pin, '-x'],
            'bare separator' => [$out, $rev, $pin, '--'],
            'positional' => [$out, $rev, $pin, 'positional'],
            'empty argument' => [$out, $rev, $pin, ''],
            'other letter case' => [$out, '--Rev=ok', $pin],
            'separated out' => ['--out', $path, $rev, $pin],
            'separated rev' => [$out, '--rev', 'ok', $pin],
            'separated pin' => [$out, $rev, '--legal-registry-sha256', self::REGISTRY_PIN[1]],
            'empty out' => ['--out=', $rev, $pin],
            'empty rev' => [$out, '--rev=', $pin],
            'empty pin' => [$out, $rev, '--legal-registry-sha256='],
        ] as $label => $arguments) {
            $this->assertRejected($arguments, $refused, $label);
        }
        foreach (['--out' => $out, '--rev' => $rev, '--legal-registry-sha256' => $pin] as $name => $argument) {
            $this->assertRejected([$out, $rev, $pin, $argument], "repeated argument $name;", "repeated $name");
        }
        $this->assertRejected([$rev, $pin], 'usage: --out=', 'no output directory');
        foreach (['--rev=-ok', '--rev=o k', "--rev=ok\n"] as $invalid) {
            $this->assertRejected([$out, $invalid, $pin], 'invalid --rev', "rev $invalid");
        }

        $valid = self::REGISTRY_PIN[1];
        foreach ([
            'missing' => null, 'uppercase' => strtoupper($valid), 'short' => substr($valid, 1), 'long' => $valid . 'a',
            'non-hex' => str_repeat('g', 64), 'trailing line feed' => $valid . "\n",
        ] as $label => $value) {
            $arguments = $value === null ? [$out, $rev] : [$out, $rev, "--legal-registry-sha256=$value"];
            $this->assertRejected($arguments, 'legal_archive=ACTIVE requires --legal-registry-sha256', "pin $label");
        }
        $this->assertRejected([$out, $rev, '--legal-registry-sha256=' . str_repeat('0', 64)],
            'legal archive rejected: package_registry_pin', 'wrong pin', reachesArchive: true);
    }

    // ------------------------------------------------------------------------------- 7. tree inventory

    public function test_active_rejects_aliases_irregular_entries_and_export_ignored_files(): void
    {
        $this->fixture();
        $manifest = self::manifest(state: 'ACTIVE');
        $tree = self::tree(self::activeFiles(), $manifest);
        $extra = self::ARCHIVE . '/drafts/extra.txt';
        $ignoring = static fn (string $path): string => $tree['.gitattributes'] . "\n$path export-ignore\n";

        $this->commits([
            'alias' => $tree + ['resources/Legal-Archive/extra.pdf' => "synthetic\n"],
            'executable' => [self::UA_ARCHIVED => ['100755', self::pdf('user-agreement')]] + $tree,
            'symlink' => $tree + [self::ARCHIVE . '/current' => ['120000', 'registry.json']],
            'submodule' => $tree + [self::ARCHIVE . '/module' => ['160000', str_repeat('1', 40)]],
            'root-file' => self::tree(self::plainFiles() + [self::ARCHIVE => "synthetic\n"], $manifest),
            'ignored-extra' => ['.gitattributes' => $ignoring($extra)] + $tree + [$extra => "synthetic\n"],
            'ignored-required' => ['.gitattributes' => $ignoring(self::UA_ARCHIVED)] + $tree,
        ]);

        foreach ([
            'alias' => 'alias of resources/legal-archive',
            'executable' => 'non-executable file, found 100755 blob',
            'symlink' => 'non-executable file, found 120000 blob',
            'submodule' => 'non-executable file, found 160000 commit',
            'root-file' => 'non-executable file, found 100644 blob',
        ] as $label => $needle) {
            $this->assertRejected([$this->newOut(), "--rev=$label", self::pin()], $needle, $label);
        }
        foreach (['ignored-extra' => $extra, 'ignored-required' => self::UA_ARCHIVED] as $label => $path) {
            $this->assertRejected([$this->newOut(), "--rev=$label", self::pin()],
                "legal archive file in the commit but not in the archive: $path", $label, reachesArchive: true);
        }
    }

    // ------------------------------------------------------------------------------- 8. valid ACTIVE

    public function test_a_valid_synthetic_active_archive_builds_reproducibly_with_exact_legal_bytes(): void
    {
        $this->fixture();
        $files = self::activeFiles();
        $this->assertSame(self::REGISTRY_PIN, self::identityOf($files[self::REGISTRY]), 'the prepared pin fits the fixture');
        $this->commits(['ok' => self::tree($files, self::manifest(state: 'ACTIVE'))]);
        $sha = $this->revision('ok');
        $base = 'avilona-public-' . substr($sha, 0, 12);

        $outputs = [];
        foreach (['a', 'b'] as $run) {
            $out = $this->root . DIRECTORY_SEPARATOR . $run;
            [$code, $stdout, $stderr] = $this->build(["--out=$out", '--rev=ok', self::pin()]);
            $this->assertSame([0, ''], [$code, $stderr], $run);
            $this->assertSame([".", "..", "$base.files.txt", "$base.tar.gz", "$base.tar.gz.sha256"], scandir($out), $run);
            $outputs[$run] = [
                'package' => (string) file_get_contents("$out/$base.tar.gz"),
                'listing' => (string) file_get_contents("$out/$base.files.txt"),
                'checksum' => (string) file_get_contents("$out/$base.tar.gz.sha256"),
            ];
            $this->assertSame(
                sprintf("OK commit=%s files=%d bytes=%d sha256=%s legal_archive=ACTIVE legal_registry_sha256=%s\n%s\n",
                    $sha, count($files), strlen($outputs[$run]['package']), hash('sha256', $outputs[$run]['package']),
                    self::REGISTRY_PIN[1], realpath($out) . "/$base.tar.gz"),
                $stdout, $run
            );
        }
        $this->assertSame($outputs['a'], $outputs['b'], 'two builds of one commit are byte-identical');

        $paths = array_keys($files);
        sort($paths, SORT_STRING);
        $this->assertSame(
            "commit $sha\nfiles " . count($paths) . "\nlegal_archive ACTIVE\nlegal_registry_sha256 " . self::REGISTRY_PIN[1]
                . "\n" . implode("\n", $paths) . "\n",
            $outputs['a']['listing'], 'no date and nothing else beyond the state, the hash and the paths'
        );

        $tar = $this->root . '/io/package.tar';
        $this->write($tar, (string) gzdecode($outputs['a']['package']));
        $packaged = [];
        foreach (ReleaseTarReader::read($tar, ['prefix' => "$base/"])['entries'] as $entry) {
            if ($entry['type'] === 'file' && str_starts_with($entry['relative'], self::ARCHIVE . '/')) {
                $packaged[$entry['relative']] = [$entry['size'], $entry['sha256']];
            }
        }
        $expected = [self::REGISTRY => self::REGISTRY_PIN, self::FRAGMENT_PATH => self::FRAGMENT_PIN];
        foreach (self::PDF_PINS as $key => $pin) {
            $expected[self::ARCHIVE . "/versions/$key/rev-0001/document.pdf"] = $pin;
        }
        ksort($expected, SORT_STRING);
        ksort($packaged, SORT_STRING);
        $this->assertSame($expected, $packaged, 'exactly the legal artifacts, byte for byte');
        $this->assertSame([], $this->leftInBuilderTemp());
    }

    // ------------------------------------------------------------------------------- 9 to 11. failures mid-pass

    public function test_a_reader_failure_mid_pass_leaves_nothing(): void
    {
        $this->fixture();
        $this->commits(['link' => self::tree(self::activeFiles(), self::manifest(state: 'ACTIVE')) + ['app/link' => ['120000', 'Synthetic.php']]]);

        $this->assertMidPassRejected('link', 'tar rejected: tar_type (symbolic link');
    }

    public function test_a_legal_visitor_failure_mid_pass_leaves_nothing(): void
    {
        $this->fixture();
        $files = self::activeFiles();
        for ($i = 0; $i < 60; $i++) { // with the five registered ones: one more than the stage's limit of 64
            $files[sprintf('public/documents/extra-%02d.pdf', $i)] = "%PDF-1.4\n% synthetic extra\n%%EOF\n";
        }
        $this->commits(['pdfs' => self::tree($files, self::manifest(state: 'ACTIVE'))]);

        $this->assertMidPassRejected('pdfs', 'legal archive rejected: package_limit (too many public PDFs)');
    }

    public function test_a_general_visitor_failure_mid_pass_leaves_nothing(): void
    {
        $this->fixture();
        // A real engine error: the rule compiles and passes manifest validation on an empty subject, then exhausts
        // its own match limit on the one packaged file that holds its control characters.
        $manifest = self::manifest(static function (array $m): array {
            $m['content_scan_regex']['synthetic engine error'] = '(*LIMIT_MATCH=1)(?:\x01|\x02)+\x03';

            return $m;
        }, 'ACTIVE');
        $this->commits(['engine' => self::tree(self::activeFiles() + ['app/Aa-engine.txt' => "\x01\x02\x01\x02 \x03\n"], $manifest)]);

        $this->assertMidPassRejected('engine', 'regex evaluation failed (Backtrack limit exhausted)');
    }

    // ------------------------------------------------------------------------------- 12. both validations

    public function test_general_and_legal_validation_must_both_pass(): void
    {
        $this->fixture();
        $manifest = self::manifest(state: 'ACTIVE');
        $this->commits([
            'general' => self::tree(self::activeFiles() + ['public/stray.sql' => "synthetic\n"], $manifest),
            'legal' => self::tree([self::UA_PUBLIC => "%PDF-1.4\n% synthetic drift\n%%EOF\n"] + self::activeFiles(), $manifest),
        ]);

        $this->assertMidPassRejected('general', 'forbidden path: public/stray.sql');
        $this->assertMidPassRejected('legal', 'legal archive rejected: package_public_mismatch');
    }

    // ------------------------------------------------------------------------------- assertions

    /**
     * A failed build: non-zero exit for the expected reason, the output directory it created removed, the existing
     * parent and its sentinel untouched, nothing left in its temporary directory and no registry hash disclosed.
     *
     * @param list<string> $arguments
     */
    private function assertRejected(array $arguments, string $needle, string $label, bool $reachesArchive = false): void
    {
        $keep = $this->root . DIRECTORY_SEPARATOR . 'keep';
        [$code, $stdout, $stderr, $trace] = $this->build($arguments);

        $this->assertSame(1, $code, "$label: $stdout$stderr");
        $this->assertSame('', $stdout, $label);
        $this->assertStringContainsString('PACKAGE FAILED: ', $stderr, $label);
        $this->assertStringContainsString($needle, $stderr, $label);
        $this->assertStringNotContainsString('CLEANUP FAILED', $stderr, $label);
        $this->assertStringNotContainsStringIgnoringCase(self::REGISTRY_PIN[1], $stderr, "$label: the registry hash is not shown");
        $this->assertSame($reachesArchive, str_contains($trace, 'built-in: git archive'), "$label: git archive reached");
        clearstatcache();
        $this->assertSame(['.', '..', 'sentinel'], scandir($keep), "$label: no package, sidecar, partial or created directory");
        $this->assertSame('sentinel', file_get_contents("$keep/sentinel"), $label);
        $this->assertSame([], $this->leftInBuilderTemp(), "$label: temporary files");
    }

    /** A failure after git archive, into a new directory and into an existing one. */
    private function assertMidPassRejected(string $branch, string $needle): void
    {
        foreach ([$this->newOut(), '--out=' . $this->root . DIRECTORY_SEPARATOR . 'keep'] as $out) {
            $this->assertRejected([$out, "--rev=$branch", self::pin()], $needle, "$branch $out", reachesArchive: true);
        }
    }

    // ------------------------------------------------------------------------------- synthetic content

    /** An output directory that does not exist yet, below an existing one that holds an unrelated file. */
    private function newOut(): string
    {
        return '--out=' . $this->root . DIRECTORY_SEPARATOR . 'keep' . DIRECTORY_SEPARATOR . 'new';
    }

    private static function pin(): string
    {
        return '--legal-registry-sha256=' . self::REGISTRY_PIN[1];
    }

    private static function pdf(string $key): string
    {
        return "%PDF-1.4\n% synthetic composition fixture: $key\n%%EOF\n";
    }

    /** @return array<string, string> packaged repository path => authored bytes, without a legal archive */
    private static function plainFiles(): array
    {
        $files = ['artisan' => "synthetic\n", 'app/Synthetic.php' => "<?php\n// synthetic\n", 'public/index.php' => "<?php\n"];
        foreach (self::ASSETS as $key => $asset) {
            $files["public/$asset"] = self::pdf($key);
        }

        return $files;
    }

    /** @return array<string, string> the same plus a complete, valid, synthetic ACTIVE archive */
    private static function activeFiles(): array
    {
        $files = self::plainFiles() + [self::REGISTRY => self::registry(), self::FRAGMENT_PATH => self::FRAGMENT];
        foreach (array_keys(self::ASSETS) as $key) {
            $files[self::ARCHIVE . "/versions/$key/rev-0001/document.pdf"] = self::pdf($key);
        }

        return $files;
    }

    private static function registry(): string
    {
        $documents = [];
        foreach (['inquiry-consent-text', ...array_keys(self::ASSETS)] as $key) {
            $page = $key === 'inquiry-consent-text';
            [$bytes, $sha256] = $page ? self::FRAGMENT_PIN : self::PDF_PINS[$key];
            $documents[] = [
                'key' => $key,
                'surface' => $page
                    ? ['type' => 'page', 'route_name' => 'personal_data_consent.info']
                    : ['type' => 'public-file', 'asset_path' => self::ASSETS[$key], 'repository_path' => 'public/' . self::ASSETS[$key]],
                'versions' => [[
                    'version_id' => 'rev-0001',
                    'locked' => true,
                    'approval_reference' => 'SYN-APR-1',
                    'content_type' => $page ? LegalRegistry::CONTENT_HTML : LegalRegistry::CONTENT_PDF,
                    'path' => "versions/$key/rev-0001/" . ($page ? 'fragment.html' : 'document.pdf'),
                    'sha256' => $sha256,
                    'bytes' => $bytes,
                    'links' => $page
                        ? [['placeholder' => 'POLICY', 'document_key' => 'personal-data-policy', 'version_id' => 'rev-0001']]
                        : [],
                ]],
                'activations' => [['version_id' => 'rev-0001', 'reference' => 'SYN-ACT-1', 'effective_from' => self::DAY]],
                'restrictions' => [],
            ];
        }

        return json_encode(['format' => 1, 'hash_algorithm' => 'sha256', 'documents' => $documents],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    /** @param (callable(array): array)|null $change */
    private static function manifest(?callable $change = null, string $state = 'NOT_ACTIVE'): string
    {
        $active = $state === 'ACTIVE';
        $manifest = [
            'legal_archive' => $state,
            'archive_pathspecs' => ['artisan', 'app', 'public', ...($active ? [self::ARCHIVE] : [])],
            'allow_regex' => ['^artisan$', '^app/', '^public/', ...($active ? [self::RULE] : [])],
            'allowed_dotfile_basenames' => ['.gitignore'],
            'forbidden_path_regex' => ['\.sql$'],
            'required_files' => ['artisan', 'public/index.php'],
            'content_scan_regex' => ['synthetic marker' => 'SYNTHETIC-FORBIDDEN-MARKER'],
        ];
        if ($change !== null) {
            $manifest = $change($manifest);
        }

        return json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /** @return array<string, string> a commit's tree: the files, their manifest and the project's .gitattributes */
    private static function tree(array $files, string $manifest): array
    {
        return $files + [
            self::MANIFEST => $manifest,
            '.gitattributes' => (string) file_get_contents(dirname(__DIR__, 2) . '/.gitattributes'),
        ];
    }

    /** @return array{0: int, 1: string} */
    private static function identityOf(string $bytes): array
    {
        return [strlen($bytes), hash('sha256', $bytes)];
    }

    // ------------------------------------------------------------------------------- disposable fixture

    /** A new task-owned directory holding an empty repository with the candidate builder in its work tree. */
    private function fixture(bool $withLegalStage = true): void
    {
        $temp = (string) realpath(sys_get_temp_dir());
        $project = (string) realpath(dirname(__DIR__, 2));
        $this->assertNotSame('', $temp);
        $this->assertStringStartsNotWith(strtolower($project . DIRECTORY_SEPARATOR), strtolower($temp . DIRECTORY_SEPARATOR));
        $this->assertStringNotContainsStringIgnoringCase('Avilona_private', $temp);

        $root = $temp . DIRECTORY_SEPARATOR . 'avilona-bldcomp-' . bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($root, 0700));
        $identity = self::directoryIdentity($root);
        $this->assertNotNull($identity, "not at its expected canonical location: $root");
        $this->root = $root;
        $this->identity = $identity;

        foreach (['repo', 'home', 'config', 'template', 'hooks', 'io', 'tmp', 'keep'] as $directory) {
            $this->assertTrue(mkdir("$root/$directory", 0700));
        }
        foreach (['gitconfig', 'attributes', 'excludes'] as $file) {
            $this->write("$root/config/$file", '');
        }
        $this->write("$root/keep/sentinel", 'sentinel');
        $this->git(['init', '-q', "--template=$root/template", "$root/repo"], inRepository: false);
        foreach ([
            'core.autocrlf' => 'true',
            'core.hooksPath' => str_replace('\\', '/', "$root/hooks"),
            'core.attributesFile' => str_replace('\\', '/', "$root/config/attributes"),
            'core.excludesFile' => str_replace('\\', '/', "$root/config/excludes"),
            'core.fsmonitor' => 'false',
            'core.ignorecase' => 'false', // otherwise fast-import on Windows merges case aliases into one directory
            'gc.auto' => '0',
        ] as $name => $value) {
            $this->git(['config', $name, $value]);
        }
        foreach (explode("\n", trim($this->git(['config', '--list', '--show-scope']))) as $setting) {
            $this->assertStringStartsWith("local\t", $setting, 'no system, global or command configuration');
        }
        $this->assertSame('', $this->git(['remote']), 'no remote');

        foreach (self::TOOLS as $tool) {
            if ($withLegalStage || ! in_array($tool, self::LEGAL_STAGE_TOOLS, true)) {
                $this->write("$root/repo/$tool", (string) file_get_contents("$project/$tool"));
            }
        }
        $this->write("$root/repo/" . self::MANIFEST, 'not a manifest: the builder must read the committed one');
    }

    /**
     * One independent root commit per branch, written without a work tree so that any mode and spelling is possible.
     *
     * @param array<string, array<string, string|array{0: string, 1: string}>> $branches path => bytes, or [mode, bytes]
     *     (for mode 160000 the second element is the commit id)
     */
    private function commits(array $branches): void
    {
        $stream = '';
        foreach ($branches as $branch => $tree) {
            $stream .= "commit refs/heads/$branch\n"
                . "committer Synthetic Fixture <fixture@example.invalid> 981158400 +0000\ndata 9\nsynthetic\n";
            foreach ($tree as $path => $node) {
                [$mode, $bytes] = is_array($node) ? $node : ['100644', $node];
                $stream .= $mode === '160000'
                    ? "M 160000 $bytes $path\n"
                    : "M $mode inline $path\ndata " . strlen($bytes) . "\n$bytes\n";
            }
            $stream .= "\n";
        }
        $input = $this->root . '/io/fast-import';
        $this->write($input, $stream);
        $this->git(['fast-import', '--quiet'], input: $input);
    }

    private function revision(string $branch): string
    {
        return trim($this->git(['rev-parse', '--verify', "refs/heads/$branch"]));
    }

    /** @return array<string, string> the process environment without any inherited git or user configuration */
    private function environment(): array
    {
        $environment = [];
        foreach (getenv() as $name => $value) {
            if ($name !== '' && ! str_contains($name, '=')
                && preg_match('/^(?:GIT_.*|XDG_.*|HOME|HOMEDRIVE|HOMEPATH|USERPROFILE|TEMP|TMP|TMPDIR)$/i', $name) !== 1) {
                $environment[$name] = $value;
            }
        }
        $root = $this->root;

        return $environment + [
            'HOME' => "$root/home",
            'USERPROFILE' => "$root/home",
            'XDG_CONFIG_HOME' => "$root/home",
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => "$root/config/gitconfig",
            'GIT_ATTR_NOSYSTEM' => '1',
            'GIT_CEILING_DIRECTORIES' => $root,
            'GIT_TERMINAL_PROMPT' => '0',
            'TEMP' => $root . DIRECTORY_SEPARATOR . 'tmp',
            'TMP' => $root . DIRECTORY_SEPARATOR . 'tmp',
            'TMPDIR' => $root . DIRECTORY_SEPARATOR . 'tmp',
        ];
    }

    /**
     * Run the copied builder with the same PHP binary and ini file.
     *
     * @param list<string> $arguments
     * @return array{0: int, 1: string, 2: string, 3: string} exit code, stdout, stderr, git trace
     */
    private function build(array $arguments): array
    {
        $ini = php_ini_loaded_file();
        $io = $this->root . '/io';
        $this->write("$io/trace", '');
        $process = proc_open(
            [PHP_BINARY, ...($ini === false ? [] : ['-c', $ini]), $this->root . '/repo/scripts/release/build-public-package.php', ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['file', "$io/stdout", 'wb'], 2 => ['file', "$io/stderr", 'wb']],
            $pipes,
            $this->root,
            ['GIT_TRACE' => $this->root . DIRECTORY_SEPARATOR . 'io' . DIRECTORY_SEPARATOR . 'trace'] + $this->environment()
        );
        $this->assertIsResource($process, 'the builder cannot be started');
        fclose($pipes[0]);
        $code = proc_close($process);

        return [$code, (string) file_get_contents("$io/stdout"), (string) file_get_contents("$io/stderr"),
            (string) file_get_contents("$io/trace")];
    }

    /** @return list<string> */
    private function leftInBuilderTemp(): array
    {
        return array_values(array_diff((array) scandir($this->root . '/tmp'), ['.', '..']));
    }

    /** Run git without a shell; stdout is returned as raw bytes. A non-zero exit fails the test. */
    private function git(array $arguments, bool $inRepository = true, ?string $input = null): string
    {
        $root = $this->root;
        $location = $inRepository ? ["--git-dir=$root/repo/.git", "--work-tree=$root/repo"] : [];
        $process = proc_open(
            ['git', ...$location, ...$arguments],
            [0 => $input === null ? ['pipe', 'r'] : ['file', $input, 'rb'],
                1 => ['file', "$root/io/stdout", 'wb'], 2 => ['file', "$root/io/stderr", 'wb']],
            $pipes,
            $inRepository ? "$root/repo" : $root,
            $this->environment()
        );
        $this->assertIsResource($process, 'git cannot be started');
        if ($input === null) {
            fclose($pipes[0]);
        }
        $code = proc_close($process);
        $this->assertSame(0, $code, 'git ' . $arguments[0] . ': ' . file_get_contents("$root/io/stderr"));

        return (string) file_get_contents("$root/io/stdout");
    }

    private function write(string $path, string $bytes): void
    {
        $directory = dirname($path);
        if (! is_dir($directory)) {
            $this->assertTrue(mkdir($directory, 0700, true));
        }
        $this->assertSame(strlen($bytes), file_put_contents($path, $bytes));
    }

    // ------------------------------------------------------------------------------- safe cleanup

    /**
     * $path is always the recorded root or a name appended to it, so comparing it with its resolved form detects a
     * link or junction at any level; anything that fails a check is left as it is and reported. These are checks
     * made just before each operation, not an atomic guarantee.
     *
     * @param array{0: int, 1: int} $identity
     * @return list<string> what was retained
     */
    private static function removeTree(string $path, string $root, array $identity): array
    {
        $verified = static fn (): bool => self::directoryIdentity($root) === $identity && self::isCanonical($path);
        if (! $verified()) {
            return [$path];
        }
        if (! is_dir($path)) {
            if (! is_file($path) || ! $verified()) {
                return [$path];
            }
            @chmod($path, 0666); // git writes read-only objects, which Windows refuses to delete

            return $verified() && @unlink($path) ? [] : [$path];
        }
        $names = @scandir($path);
        if ($names === false) {
            return [$path];
        }
        $retained = [];
        foreach ($names as $name) {
            if ($name !== '.' && $name !== '..') {
                $retained = [...$retained, ...self::removeTree($path . DIRECTORY_SEPARATOR . $name, $root, $identity)];
            }
        }

        return $retained === [] && $verified() && @rmdir($path) ? [] : [...$retained, $path];
    }

    /** True only when the path exists, is not a link and resolves to itself. */
    private static function isCanonical(string $path): bool
    {
        clearstatcache(true); // PHP caches resolved paths, which would hide a later redirection
        if (is_link($path)) {
            return false;
        }
        $resolved = realpath($path);

        return $resolved !== false
            && (PHP_OS_FAMILY === 'Windows' ? strcasecmp($resolved, $path) === 0 : $resolved === $path);
    }

    /** @return array{0: int, 1: int}|null [dev, ino] of a canonical directory; null if it cannot be established */
    private static function directoryIdentity(string $path): ?array
    {
        if (! self::isCanonical($path) || ! is_dir($path)) {
            return null;
        }
        $stat = @stat($path);

        return $stat === false || $stat['ino'] === 0 ? null : [$stat['dev'], $stat['ino']];
    }
}
