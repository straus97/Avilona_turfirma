<?php

namespace Tests\Unit;

use App\Services\Legal\LegalArchiveException;
use App\Services\Legal\LegalRegistry;
use LegalBuildStage;
use PHPUnit\Framework\TestCase;
use ReleaseTarReader;

require_once dirname(__DIR__, 2) . '/scripts/release/legal-build-stage.php';

/**
 * NOV-PUBLIC-LEGAL-01 S1-B / S1B-PKG-PREP-01: synthetic composition of the unwired legal build stage
 * (scripts/release/legal-build-stage.php). Pure PHPUnit, no application boot. Every document, reference and date
 * is synthetic. The only git repository used here is a disposable fixture in a unique temporary directory outside
 * the project: it has no remote, reads no system or global git configuration and is removed by the same test.
 *
 * The recording stub that stands for the general visitor proves the fan-out contract only. It is NOT evidence of
 * an integration with the release builder, which does not load the stage.
 */
class LegalBuildStageTest extends TestCase
{
    /** The builder's content-scan limit, which is also the reader's maximum (checked in the wiring test). */
    private const CONTENT_LIMIT = 2_000_000;
    private const DAY = '2031-02-03';
    private const NOON = '2031-02-03T12:00:00+03:00';

    private const ARCHIVE = 'resources/legal-archive';
    private const REGISTRY = self::ARCHIVE . '/registry.json';
    private const FRAGMENT_PATH = self::ARCHIVE . '/versions/inquiry-consent-text/rev-0001/fragment.html';
    private const EXCLUSION_RULE = 'resources/legal-archive/** -text';
    private const COMPONENT = 'scripts/release/legal-build-stage.php';

    private const ASSETS = [
        'personal-data-policy' => 'documents/Policy_regarding_the_protection_and_processing_of_personal_data.pdf',
        'separate-services-terms' => 'documents/Public_offer_for_ticket_sales_and_hotel_bookings.pdf',
        'tour-product-terms' => 'documents/Public_offer_to_conclude_an_agreement_on_the_sale_of_a_tourism_product.pdf',
        'travel-memo-general' => 'documents/Reminder_for_those_traveling_abroad_general.pdf',
        'user-agreement' => 'documents/User_Agreement.pdf',
    ];

    private const FRAGMENT = "<h1>Synthetic stage consent</h1>\n"
        . "<p>Read the <a href=\"%%LEGAL_LINK:POLICY%%\" target=\"_blank\" rel=\"noopener\">synthetic policy</a>.</p>\n";

    // Predetermined [bytes, sha256] of the authored fixtures; never derived from a git blob or a TAR.
    private const FRAGMENT_PIN = [134, '3c04ab194f0b52b81fac03cab82e659af386747ad94b8cb3e2ceebed84d651be'];
    private const PDF_PINS = [
        'personal-data-policy' => [63, '47f348cedaff9e017ebc9bf4c2b59111ef72a89fb9d99d5e50b53bf26235c377'],
        'separate-services-terms' => [66, '22e6f1997d8af3d1d893f7e22bb7bf8c44abc0c1ffa7ca5c768327d846e69ef4'],
        'tour-product-terms' => [61, '830d3acf2b03f6ee30c33a72747a08254b7e38437fe4326b6635685b6d474489'],
        'travel-memo-general' => [62, '6f4bd173e4434f7db871c47e49a6b926da3fe141865ba83abcedecd8f428e5bd'],
        'user-agreement' => [57, 'e3ce436d7d6e9db8ed053839b8b419244760c3e0f7a4c7739d2fafbac7723536'],
    ];
    /** All six documents activated on DAY. */
    private const REGISTRY_PIN = [6843, '0d7b3abfd4242f967fa8a27acdb4c30b56bab0f30ef3fe1490e41c1e6a4a7ef2'];
    /** The same, but user-agreement activated one day later. */
    private const LATER_REGISTRY_PIN = [6843, '16a4fe1b247beb3ff29913bcc8988316db42ad91681ec50b213f01c17bea10db'];

    /** @var array<string, array{0: int, 1: int}> canonical directory owned by this test => [dev, ino] at creation */
    private array $owned = [];

    // ------------------------------------------------------------------- 1 and 2. real git archive, one repository

    public function test_the_committed_bytes_survive_a_real_git_archive_only_because_of_the_text_exclusion_rule(): void
    {
        $root = $this->fixtureRoot();
        try {
            $repository = $this->initRepository($root);
            $first = $this->commitFixture($root, $repository);
            $this->assertExactByteChainAndComposition($root, $repository, $first);
            $this->assertRemovingTheExclusionRuleBreaksTheChain($root, $repository, $first);
        } finally {
            $retained = $this->removeOwned($root);
            if ($retained !== []) {
                fwrite(STDERR, "\nFIXTURE CLEANUP FAILED, retained:\n" . implode("\n", $retained) . "\n");
            }
        }
        $this->assertSame([], $retained);
        $this->assertDirectoryDoesNotExist($root);
    }

    /** Group 1: authored bytes = committed blobs = TAR entries, and the stage accepts them beside another visitor. */
    private function assertExactByteChainAndComposition(string $root, string $repository, string $commit): void
    {
        $files = self::files();
        $this->assertCount(12, self::pins(), 'registry, fragment, five archived and five public PDFs');
        foreach (self::pins() as $path => $pin) {
            $this->assertSame($pin, self::identity($files[$path]), "authored: $path");
            $this->assertSame($pin, self::identity($this->git($root, ['cat-file', 'blob', "$commit:$path"])), "blob: $path");
        }

        $stage = new LegalBuildStage(self::REGISTRY_PIN[1], new \DateTimeImmutable(self::NOON));
        [$result, $seen] = $this->readThroughStage($root, $repository, $commit, $stage);

        $this->assertSame($commit, $result['global_comment']);
        $this->assertSame($result['entries'], array_column($seen, 0), 'the general visitor sees every entry, unfiltered');
        $delivered = [];
        foreach ($seen as [$entry, $content]) {
            $delivered[$entry['relative']] = [$entry, $content];
        }
        foreach (self::pins() as $path => $pin) {
            $this->assertSame($pin, [$delivered[$path][0]['size'], $delivered[$path][0]['sha256']], "TAR: $path");
        }
        // The content selector is "general OR stage": each half alone delivers its own files.
        $this->assertNotNull($delivered['artisan'][1], 'asked for by the general selector only');
        $this->assertSame($files[self::REGISTRY], $delivered[self::REGISTRY][1], 'asked for by the stage only');
        $this->assertSame($files[self::FRAGMENT_PATH], $delivered[self::FRAGMENT_PATH][1]);
        $this->assertNull($delivered['public/' . self::ASSETS['user-agreement']][1], 'asked for by neither');

        $this->assertSame([
            'registry_sha256' => self::REGISTRY_PIN[1],
            'current' => array_fill_keys(LegalRegistry::DOCUMENT_KEYS, 'rev-0001'),
            'artifacts' => 6,
            'public_files' => 5,
            'moscow_date' => self::DAY,
            'authorizes_release' => false,
        ], $stage->verify());
    }

    /** Group 2: the same blobs, archived without the one rule, come out with CRLF and are rejected. */
    private function assertRemovingTheExclusionRuleBreaksTheChain(string $root, string $repository, string $first): void
    {
        $attributes = (string) file_get_contents("$repository/.gitattributes");
        $rule = '~^' . preg_quote(self::EXCLUSION_RULE, '~') . '\r?\n~m';
        $this->assertSame(1, preg_match_all($rule, $attributes), 'the rule exists exactly once before removal');
        $without = (string) preg_replace($rule, '', $attributes);
        $this->assertSame(0, preg_match($rule, $without));
        $this->write("$repository/.gitattributes", $without);
        $this->git($root, ['add', '--', '.gitattributes']);
        $this->git($root, ['commit', '-q', '-m', 'synthetic fixture without the text exclusion']);
        $second = trim($this->git($root, ['rev-parse', '--verify', 'HEAD']));

        $this->assertNotSame($first, $second);
        $this->assertSame(".gitattributes\n", $this->git($root, ['diff', '--name-only', $first, $second]));
        foreach (self::pins() as $path => $pin) {
            $this->assertSame($pin, self::identity($this->git($root, ['cat-file', 'blob', "$second:$path"])), "blob: $path");
        }

        $stage = new LegalBuildStage(self::REGISTRY_PIN[1], new \DateTimeImmutable(self::NOON));
        [, $seen] = $this->readThroughStage($root, $repository, $second, $stage);
        $delivered = [];
        foreach ($seen as [$entry, $content]) {
            $delivered[$entry['relative']] = [$entry, $content];
        }

        $files = self::files();
        foreach ([self::REGISTRY, self::FRAGMENT_PATH] as $path) {
            $converted = str_replace("\n", "\r\n", $files[$path]);
            [$entry, $content] = $delivered[$path];
            $this->assertSame($converted, $content, "LF became CRLF: $path");
            $this->assertSame(strlen($files[$path]) + substr_count($files[$path], "\n"), $entry['size'], $path);
            $this->assertSame(hash('sha256', $converted), $entry['sha256'], $path);
            $this->assertNotSame(self::pins()[$path][1], $entry['sha256'], $path);
        }
        foreach (self::pins() as $path => $pin) {
            if (str_ends_with($path, '.pdf')) {
                $this->assertSame($pin, [$delivered[$path][0]['size'], $delivered[$path][0]['sha256']], "PDF unchanged: $path");
            }
        }
        $this->assertStageRejected('registry_encoding', static fn () => $stage->verify(), 'converted registry');
    }

    // ------------------------------------------------------------------------------------- 3. independent pin

    public function test_the_independent_registry_pin_must_be_well_formed_and_match(): void
    {
        $files = self::files();
        $now = new \DateTimeImmutable(self::NOON);
        $this->assertSame(self::REGISTRY_PIN, self::identity($files[self::REGISTRY]));
        $this->assertSame(self::DAY, $this->feed(new LegalBuildStage(self::REGISTRY_PIN[1], $now), $files)->verify()['moscow_date'],
            'control: the archive itself is valid');

        foreach (['pin of another registry' => self::LATER_REGISTRY_PIN[1], 'zeros' => str_repeat('0', 64)] as $label => $pin) {
            $stage = $this->feed(new LegalBuildStage($pin, $now), $files);
            $this->assertStageRejected('package_registry_pin', static fn () => $stage->verify(), $label);
        }

        $valid = self::REGISTRY_PIN[1];
        foreach ([
            'empty' => '', 'uppercase' => strtoupper($valid), 'short' => substr($valid, 1), 'long' => $valid . 'a',
            'non-hex' => str_repeat('g', 64), 'trailing line feed' => $valid . "\n", 'leading space' => ' ' . $valid,
            'trailing NUL' => $valid . "\0", 'prefixed' => 'sha256:' . $valid,
        ] as $label => $pin) {
            $e = $this->assertStageRejected('package_stage_argument', static fn () => new LegalBuildStage($pin, $now), $label);
            $this->assertSame('legal archive rejected: package_stage_argument', $e->getMessage(), "$label: no input in the message");
        }
    }

    // ------------------------------------------------------------------------------------- 4. calendar boundary

    public function test_no_activation_may_be_dated_after_the_moscow_calendar_day(): void
    {
        $files = self::files();
        foreach (['2031-02-02T21:00:00Z', '2031-02-03T00:00:00+03:00', '2031-02-02T11:00:00-10:00', self::NOON] as $instant) {
            $stage = $this->feed(new LegalBuildStage(self::REGISTRY_PIN[1], new \DateTimeImmutable($instant)), $files);
            $this->assertSame(self::DAY, $stage->verify()['moscow_date'], $instant);
        }
        foreach (['2031-02-02T20:59:59Z', '2031-02-02T23:59:59+03:00', '2031-02-02T10:59:59-10:00'] as $instant) {
            $stage = $this->feed(new LegalBuildStage(self::REGISTRY_PIN[1], new \DateTimeImmutable($instant)), $files);
            $this->assertStageRejected('package_future_activation', static fn () => $stage->verify(), $instant);
        }

        // A valid, separately pinned registry in which only one non-consent document is dated later.
        $later = self::files(['user-agreement' => '2031-02-04']);
        $this->assertSame(self::LATER_REGISTRY_PIN, self::identity($later[self::REGISTRY]));
        $stage = $this->feed(new LegalBuildStage(self::LATER_REGISTRY_PIN[1], new \DateTimeImmutable(self::NOON)), $later);
        $e = $this->assertStageRejected('package_future_activation', static fn () => $stage->verify(), 'non-consent document');
        $this->assertSame('legal archive rejected: package_future_activation (user-agreement)', $e->getMessage());
        $onTheDay = new \DateTimeImmutable('2031-02-04T00:00:00+03:00');
        $this->assertSame('2031-02-04',
            $this->feed(new LegalBuildStage(self::LATER_REGISTRY_PIN[1], $onTheDay), $later)->verify()['moscow_date'],
            'the same registry is accepted once that day has begun, so only the date rejected it');

        $noon = new \DateTimeImmutable(self::NOON);
        foreach ([
            'year 0' => $noon->setDate(0, 2, 3),
            'negative year' => $noon->setDate(-1, 2, 3),
            'five-digit year' => $noon->setDate(10000, 2, 3),
            'five digits only in Moscow' => new \DateTimeImmutable('9999-12-31T22:00:00Z'),
        ] as $label => $instant) {
            $this->assertStageRejected('package_stage_argument',
                static fn () => new LegalBuildStage(self::REGISTRY_PIN[1], $instant), $label);
        }
    }

    // ------------------------------------------------------------------------------------- 5. wiring boundary

    public function test_the_stage_is_pure_and_referenced_only_by_the_builder(): void
    {
        $root = dirname(__DIR__, 2);
        $strip = static fn (string $source): string => (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $source);
        $builder = (string) file_get_contents("$root/scripts/release/build-public-package.php");
        $builderCode = $strip($builder);

        // Only the builder loads the stage. Nothing in the application and no other script loads or names it, except
        // that the ledger checker lists its path, once, as a required tool identity.
        $referencing = [];
        foreach (['app', 'routes', 'resources/views', 'config', 'bootstrap', 'database', 'scripts'] as $directory) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$directory", \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (! $file->isFile() || ! preg_match('/\.(?:php|json)$/', $file->getFilename())) {
                    continue;
                }
                if (preg_match('/LegalBuildStage|legal-build-stage/', (string) file_get_contents($file->getPathname())) === 1) {
                    $referencing[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                }
            }
        }
        // Exactly the component, the builder and the ledger checker; finding them also shows that the scan sees matches.
        $ledger = 'scripts/release/legal-ledger-check.php';
        sort($referencing, SORT_STRING);
        $this->assertSame(['scripts/release/build-public-package.php', self::COMPONENT, $ledger], $referencing);
        $this->assertDoesNotMatchRegularExpression('/LegalBuildStage|legal-build-stage/',
            (string) file_get_contents("$root/public/index.php"));

        // In the ledger checker only that one metadata declaration may name the stage, in any letter case, and the
        // file loads and evaluates nothing. These are source checks, not a proof against every dynamic execution.
        $declaration = "private const BUILD_TOOLS = ['scripts/release/build-public-package.php', '"
            . "scripts/release/legal-build-stage.php'];";
        $ledgerSource = (string) file_get_contents("$root/$ledger");
        $this->assertSame(1, substr_count($ledgerSource, $declaration));
        $this->assertDoesNotMatchRegularExpression('/LegalBuildStage|legal-build-stage/i',
            str_replace($declaration, '', $ledgerSource));
        $loading = static fn (string $source): array => array_values(array_map(
            static fn (\PhpToken $token): string => (string) $token->getTokenName(),
            array_filter(\PhpToken::tokenize($source), static fn (\PhpToken $token): bool => $token->is(
                [T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE, T_EVAL])),
        ));
        $this->assertSame(['T_REQUIRE_ONCE'], $loading((string) file_get_contents("$root/" . self::COMPONENT)),
            'control: the token scan sees the component\'s one include');
        $this->assertSame([], $loading($ledgerSource));

        // The NOT_ACTIVE protection, the manifest and the application are as before.
        $this->assertSame(1, substr_count($builderCode, 'assert_legal_archive_not_active($sha);'));
        $this->assertStringContainsString('legal_archive=NOT_ACTIVE', $builderCode);
        $this->assertStringContainsString("legal_archive NOT_ACTIVE\\n", $builderCode);
        $raw = (string) file_get_contents("$root/scripts/release/public-package-manifest.json");
        $this->assertStringNotContainsString('legal-archive', $raw);
        $manifest = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        $this->assertNotContains('resources', $manifest['archive_pathspecs']);
        foreach ($manifest['allow_regex'] as $allowed) {
            $this->assertSame(0, preg_match("~$allowed~", self::REGISTRY), $allowed);
        }
        foreach ([self::ARCHIVE, 'storage/legal-archive'] as $path) {
            $this->assertFalse(file_exists("$root/$path") || is_link("$root/$path"), "$path must not exist");
        }

        // One fixed include and no other way out of the process.
        $code = $strip((string) file_get_contents("$root/" . self::COMPONENT));
        $this->assertStringContainsString('final class LegalBuildStage', $code);
        preg_match_all('/\b(?:require|require_once|include|include_once)\b[^;]*;/', $code, $includes);
        $this->assertSame(["require_once __DIR__ . '/legal-package-check.php';"], $includes[0]);
        foreach ([
            'filesystem' => '/\b(?:fopen|fread|fwrite|fgets|file|file_get_contents|file_put_contents|file_exists|is_file|is_dir|is_link|filesize|filetype|hash_file|realpath|glob|scandir|opendir|unlink|rename|copy|mkdir|rmdir|touch|tempnam|tmpfile|parse_ini_file)\s*\(|\b(?:SplFileObject|DirectoryIterator|RecursiveDirectoryIterator|FilesystemIterator)\b/',
            'environment, request, configuration' => '/\b(?:getenv|putenv|env|config|ini_set|ini_get|getopt|request|asset|url|route|app|base_path)\s*\(|\$_[A-Z]+\b|\$GLOBALS|\$argv\b|\bPHP_SAPI\b/',
            'clock' => '/\b(?:time|date|gmdate|mktime|strtotime|microtime|hrtime|date_create\w*|date_default_timezone_\w+|now)\s*\(|[\'"]now[\'"]|new\s+DateTime(?:Immutable)?\s*\(|\bCarbon\b/i',
            'process and network' => '/\b(?:proc_open|popen|exec|shell_exec|system|passthru|pcntl_\w+|curl_\w+|fsockopen|pfsockopen|stream_socket_\w+|gethostby\w+|mail)\s*\(|`/',
            'output, logging, exit' => '/\b(?:echo|print|printf|var_dump|var_export|print_r|error_log|trigger_error|exit|die|logger|report|STDOUT|STDERR)\b/',
            'caught or suppressed failures' => '/\b(?:try|catch|set_error_handler|set_exception_handler)\b|@\w+\s*\(/',
            'history or prepared state' => '/LegalHistoryCheck|legal-history-check|\brebuild\b|prepared/i',
            'application boot' => '~vendor/autoload|bootstrap/app|Illuminate~',
        ] as $label => $pattern) {
            $this->assertSame(0, preg_match($pattern, $code, $found), "$label: " . ($found[0] ?? ''));
        }

        // The limit used by these tests is the builder's and the reader's.
        $this->assertSame(self::CONTENT_LIMIT, ReleaseTarReader::MAX_CONTENT_BYTES);
        $this->assertSame(1, substr_count($builderCode, 'const SCAN_LIMIT = 2_000_000;'));
        $this->assertStringContainsString("'content_limit' => SCAN_LIMIT,", $builderCode);
    }

    // ------------------------------------------------------------------------------------- fixture cleanup safety

    public function test_cleanup_refuses_anything_but_the_recorded_fixture_directory(): void
    {
        $area = $this->fixtureRoot(); // containment: everything below is synthetic and task-owned
        $links = [];
        try {
            $s = DIRECTORY_SEPARATOR;

            // A directory that was never recorded.
            $foreign = $this->sentinel("$area{$s}foreign");
            $this->assertSame(["$area{$s}foreign"], $this->removeOwned("$area{$s}foreign"), 'unrecorded');
            $this->assertSentinelUntouched($foreign);

            // Another directory now sits at the recorded path: same canonical path, different identity.
            $replaced = $this->own("$area{$s}replaced");
            $this->assertTrue(rename($replaced, "$replaced-moved"));
            $impostor = $this->sentinel($replaced);
            $this->assertSame([$replaced], $this->removeOwned($replaced), 'replaced directory');
            $this->assertSentinelUntouched($impostor);

            // The right directory under a path that is not its canonical one (needs no link).
            $original = $this->own("$area{$s}original");
            $kept = $this->sentinel($original);
            $alias = "$original{$s}..{$s}original";
            $this->owned[$alias] = $this->owned[$original];
            $this->assertSame([$alias], $this->removeOwned($alias), 'non-canonical path');
            $this->assertSentinelUntouched($kept);

            // The recorded path redirected to the very same directory: identity matches, the path does not.
            $redirected = $this->own("$area{$s}redirected");
            $this->sentinel($redirected);
            $this->assertTrue(rename($redirected, "$redirected-moved"));
            $moved = "$redirected-moved{$s}sentinel";
            $rootLinked = $this->tryRedirect($redirected, "$redirected-moved");
            if ($rootLinked) {
                $links[] = $redirected;
                $this->assertSame([$redirected], $this->removeOwned($redirected), 'redirected root');
                $this->assertSentinelUntouched($moved);
                $this->assertDirectoryExists($redirected, 'the rejected link itself is not removed');
            }

            // A redirection below a valid root is neither followed nor removed.
            $parent = $this->own("$area{$s}parent");
            $outside = $this->sentinel("$area{$s}outside");
            $childLinked = $this->tryRedirect("$parent{$s}child", "$area{$s}outside");
            if ($childLinked) {
                $links[] = "$parent{$s}child";
                $this->assertSame(["$parent{$s}child", $parent], $this->removeOwned($parent), 'redirected child');
                $this->assertSentinelUntouched($outside);
                $this->assertDirectoryExists("$parent{$s}child");
            }
            if (! $rootLinked || ! $childLinked) {
                fwrite(STDERR, "\nREDIRECTED FIXTURE PATH NOT EXERCISED: no junction or link could be created\n");
            }

            // Control: a recorded, unchanged directory with a read-only file is removed.
            $control = $this->own("$area{$s}control");
            $this->sentinel($control);
            $this->assertSame([], $this->removeOwned($control));
            $this->assertDirectoryDoesNotExist($control);
        } finally {
            foreach ($links as $link) {
                if (! @rmdir($link)) { // removes a junction itself, never its target
                    @unlink($link);
                }
            }
            $retained = $this->removeOwned($area);
            if ($retained !== []) {
                fwrite(STDERR, "\nFIXTURE CLEANUP FAILED, retained:\n" . implode("\n", $retained) . "\n");
            }
        }
        $this->assertSame([], $retained);
        $this->assertDirectoryDoesNotExist($area);
    }

    /** Creates a directory if needed and puts a read-only sentinel file in it; returns the file. */
    private function sentinel(string $directory): string
    {
        $file = $directory . DIRECTORY_SEPARATOR . 'sentinel';
        $this->write($file, 'sentinel');
        $this->assertTrue(chmod($file, 0444));

        return $file;
    }

    private function assertSentinelUntouched(string $file): void
    {
        clearstatcache(true);
        $this->assertSame('sentinel', file_get_contents($file));
        $this->assertSame(0, fileperms($file) & 0222, 'still read-only: not chmod-ed');
    }

    /** A junction on Windows (no privilege needed), a symbolic link elsewhere. */
    private function tryRedirect(string $link, string $target): bool
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return @symlink($target, $link);
        }
        $this->assertSame(0, preg_match('~["%^&|<>!]~', $link . $target));
        $process = proc_open('cmd /c mklink /J "' . $link . '" "' . $target . '"',
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($process)) {
            return false;
        }
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($process) === 0;
    }

    // ------------------------------------------------------------------------------------- synthetic archive

    /** @return array<string, string> repository path => authored bytes (explicit LF, whatever this file uses) */
    private static function files(array $activationDates = []): array
    {
        $files = [
            'artisan' => "synthetic\n",
            self::REGISTRY => self::registry($activationDates),
            self::FRAGMENT_PATH => self::FRAGMENT,
        ];
        foreach (self::ASSETS as $key => $asset) {
            $pdf = "%PDF-1.4\n% synthetic stage fixture: $key\n%%EOF\n";
            $files[self::ARCHIVE . "/versions/$key/rev-0001/document.pdf"] = $pdf;
            $files["public/$asset"] = $pdf;
        }

        return $files;
    }

    /** @return array<string, array{0: int, 1: string}> repository path => predetermined [bytes, sha256] */
    private static function pins(): array
    {
        $pins = [self::REGISTRY => self::REGISTRY_PIN, self::FRAGMENT_PATH => self::FRAGMENT_PIN];
        foreach (self::ASSETS as $key => $asset) {
            $pins[self::ARCHIVE . "/versions/$key/rev-0001/document.pdf"] = self::PDF_PINS[$key];
            $pins["public/$asset"] = self::PDF_PINS[$key];
        }

        return $pins;
    }

    /** A valid ACTIVE registry over the predetermined pins, one rev-0001 per document. */
    private static function registry(array $activationDates): string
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
                'activations' => [[
                    'version_id' => 'rev-0001',
                    'reference' => 'SYN-ACT-1',
                    'effective_from' => $activationDates[$key] ?? self::DAY,
                ]],
                'restrictions' => [],
            ];
        }

        return json_encode(['format' => 1, 'hash_algorithm' => 'sha256', 'documents' => $documents],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    /** @return array{0: int, 1: string} */
    private static function identity(string $bytes): array
    {
        return [strlen($bytes), hash('sha256', $bytes)];
    }

    /** Hands the files to the stage as entries shaped like the reader's, asking its selector for the content. */
    private function feed(LegalBuildStage $stage, array $files): LegalBuildStage
    {
        foreach ($files as $path => $bytes) {
            [$size, $sha256] = self::identity($bytes);
            $entry = ['path' => $path, 'relative' => $path, 'type' => 'file', 'size' => $size, 'sha256' => $sha256,
                'mode' => 0664, 'mtime' => 0];
            $stage->visit($entry, $stage->wantsContent($path, $size) ? $bytes : null);
        }

        return $stage;
    }

    private function assertStageRejected(string $reason, callable $call, string $label): LegalArchiveException
    {
        try {
            $call();
        } catch (LegalArchiveException $e) {
            $this->assertSame($reason, $e->reason, "$label: " . $e->getMessage());

            return $e;
        }
        $this->fail("$label: must be rejected with $reason");
    }

    // ------------------------------------------------------------------------------------- disposable git fixture

    /** A new task-owned directory with the empty configuration inputs git will be given. */
    private function fixtureRoot(): string
    {
        $temp = (string) realpath(sys_get_temp_dir());
        $project = (string) realpath(dirname(__DIR__, 2));
        $this->assertNotSame('', $temp);
        $this->assertStringStartsNotWith(strtolower($project . DIRECTORY_SEPARATOR), strtolower($temp . DIRECTORY_SEPARATOR));
        $this->assertStringNotContainsStringIgnoringCase('Avilona_private', $temp);

        $root = $temp . DIRECTORY_SEPARATOR . 'avilona-pkgstage-' . bin2hex(random_bytes(8));
        return $this->own($root);
    }

    /** Creates a new directory and records its canonical path and identity; only such a directory is ever removed. */
    private function own(string $path): string
    {
        $this->assertTrue(mkdir($path, 0700));
        $identity = self::directoryIdentity($path);
        $this->assertNotNull($identity, "not at its expected canonical location: $path");
        $this->owned[$path] = $identity;

        return $path;
    }

    /** git init with an empty template and fixture-local settings only; returns the work tree. */
    private function initRepository(string $root): string
    {
        foreach (['repo', 'home', 'config', 'template', 'hooks', 'io'] as $directory) {
            $this->assertTrue(mkdir("$root/$directory", 0700));
        }
        foreach (['gitconfig', 'attributes', 'excludes'] as $file) {
            $this->write("$root/config/$file", '');
        }
        $repository = "$root/repo";
        $this->git($root, ['init', '-q', "--template=$root/template", $repository], false);
        foreach ([
            'core.autocrlf' => 'true',
            'core.hooksPath' => str_replace('\\', '/', "$root/hooks"),
            'core.attributesFile' => str_replace('\\', '/', "$root/config/attributes"),
            'core.excludesFile' => str_replace('\\', '/', "$root/config/excludes"),
            'core.fsmonitor' => 'false',
            'gc.auto' => '0',
            'commit.gpgsign' => 'false',
            'user.name' => 'Synthetic Fixture',
            'user.email' => 'fixture@example.invalid',
        ] as $name => $value) {
            $this->git($root, ['config', $name, $value]);
        }

        foreach (explode("\n", trim($this->git($root, ['config', '--list', '--show-scope']))) as $setting) {
            $this->assertStringStartsWith("local\t", $setting, 'no system, global or command configuration');
        }
        $this->assertSame('', $this->git($root, ['remote']), 'no remote');
        $this->assertFileDoesNotExist("$repository/.git/objects/info/alternates");

        return $repository;
    }

    /** Commits the synthetic archive with the project's .gitattributes, copied byte for byte. */
    private function commitFixture(string $root, string $repository): string
    {
        $files = self::files();
        $files['.gitattributes'] = (string) file_get_contents(dirname(__DIR__, 2) . '/.gitattributes');
        $this->assertNotSame('', $files['.gitattributes']);
        foreach ($files as $path => $bytes) {
            $this->write("$repository/$path", $bytes);
        }
        $this->git($root, ['add', '--', ...array_keys($files)]);
        $this->git($root, ['commit', '-q', '-m', 'synthetic fixture']);

        return trim($this->git($root, ['rev-parse', '--verify', 'HEAD']));
    }

    /**
     * git archive with the builder's prefix convention, one ReleaseTarReader pass, and the fan-out contract: a
     * general selector OR the stage's, then the general visitor (a recording stub) followed by the stage.
     *
     * @return array{0: array<string, mixed>, 1: list<array{0: array<string, mixed>, 1: ?string}>}
     */
    private function readThroughStage(string $root, string $repository, string $commit, LegalBuildStage $stage): array
    {
        $prefix = 'avilona-public-' . substr($commit, 0, 12) . '/';
        $tar = "$root/io/$commit.tar";
        $this->git($root, ['archive', '--format=tar', "--prefix=$prefix", '-o', $tar, $commit]);

        $seen = [];
        $general = static function (array $entry, ?string $content) use (&$seen): void {
            $seen[] = [$entry, $content];
        };
        $result = ReleaseTarReader::read($tar, [
            'prefix' => $prefix,
            'content_limit' => self::CONTENT_LIMIT,
            'want_content' => static fn (string $relative, int $size): bool => $relative === 'artisan'
                || $stage->wantsContent($relative, $size),
            'visit' => static function (array $entry, ?string $content) use ($general, $stage): void {
                $general($entry, $content);
                $stage->visit($entry, $content);
            },
        ]);

        return [$result, $seen];
    }

    /**
     * Run git without a shell and without any inherited GIT_* or user configuration; stdout is returned as raw
     * bytes. A missing git or a non-zero exit fails the test.
     */
    private function git(string $root, array $arguments, bool $inRepository = true): string
    {
        $environment = [];
        foreach (getenv() as $name => $value) {
            if ($name !== '' && ! str_contains($name, '=')
                && preg_match('/^(?:GIT_.*|XDG_.*|HOME|HOMEDRIVE|HOMEPATH|USERPROFILE)$/i', $name) !== 1) {
                $environment[$name] = $value;
            }
        }
        $environment += [
            'HOME' => "$root/home",
            'USERPROFILE' => "$root/home",
            'XDG_CONFIG_HOME' => "$root/home",
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => "$root/config/gitconfig",
            'GIT_ATTR_NOSYSTEM' => '1',
            'GIT_CEILING_DIRECTORIES' => $root,
            'GIT_TERMINAL_PROMPT' => '0',
        ];
        $location = $inRepository ? ["--git-dir=$root/repo/.git", "--work-tree=$root/repo"] : [];
        $process = proc_open(
            ['git', ...$location, ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['file', "$root/io/stdout", 'wb'], 2 => ['file', "$root/io/stderr", 'wb']],
            $pipes,
            $inRepository ? "$root/repo" : $root,
            $environment
        );
        $this->assertIsResource($process, 'git cannot be started');
        fclose($pipes[0]);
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

    /**
     * Removes a directory this test recorded, after checking that its path is still canonical and still names the
     * same directory. Anything else is left exactly as it is and reported. These are checks made just before each
     * operation, not an atomic guarantee: a concurrent change between a check and the operation is not excluded.
     *
     * @return list<string> what was retained
     */
    private function removeOwned(string $root): array
    {
        if (! isset($this->owned[$root])) {
            return [$root];
        }

        return self::removeTree($root, $root, $this->owned[$root]);
    }

    /**
     * $path is always the recorded root or a name appended to it, so comparing it with its resolved form detects a
     * link or junction at any level. A parent is never resolved to build the expectation.
     *
     * @param array{0: int, 1: int} $identity
     * @return list<string>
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
