<?php

namespace Tests\Unit;

use App\Services\Legal\LegalArchiveException;
use App\Services\Legal\LegalCurrentConsent;
use App\Services\Legal\LegalRegistry;
use LegalHistoryCheck;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/scripts/release/legal-history-check.php';

/**
 * NOV-PUBLIC-LEGAL-01 S1-B / B1b-R: fail-closed loader of the current inquiry-consent text
 * (App\Services\Legal\LegalCurrentConsent). Pure PHPUnit, no application boot. Every archive is synthetic
 * (invented references, dates and text; no real document, public PDF or private archive) and lives in a unique
 * task-owned temporary directory outside the repository. Cleanup removes only what this run created and never
 * recurses into a link the test created.
 */
class LegalCurrentConsentTest extends TestCase
{
    private const FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
    private const FIRST_DAY = '2027-01-15';
    private const UPDATE_DAY = '2027-03-10';
    private const NOW = '2027-03-10T12:00:00+03:00';
    private const CONSENT = 0;
    private const POLICY = 1;
    private const UA = 5;
    private const PIN_WRONG = 'f00dfeedf00dfeedf00dfeedf00dfeedf00dfeedf00dfeedf00dfeedf00dfeed';
    private const ASSETS = [
        'personal-data-policy' => 'documents/Policy_regarding_the_protection_and_processing_of_personal_data.pdf',
        'separate-services-terms' => 'documents/Public_offer_for_ticket_sales_and_hotel_bookings.pdf',
        'tour-product-terms' => 'documents/Public_offer_to_conclude_an_agreement_on_the_sale_of_a_tourism_product.pdf',
        'travel-memo-general' => 'documents/Reminder_for_those_traveling_abroad_general.pdf',
        'user-agreement' => 'documents/User_Agreement.pdf',
    ];

    private ?string $base = null;
    private int $counter = 0;
    /** @var list<string> links created by a test; removed first and never recursed into */
    private array $links = [];
    /** @var list<resource> */
    private array $locks = [];

    protected function tearDown(): void
    {
        foreach ($this->locks as $lock) {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
        $this->locks = [];
        foreach (array_reverse($this->links) as $link) {
            if (@rmdir($link) === false) {
                @unlink($link);
            }
        }
        $this->links = [];
        if ($this->base !== null) {
            self::removeTree($this->base);
            $this->base = null;
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------------------------- A. success and shape

    public function test_a_valid_archive_loads_the_current_consent_deterministically(): void
    {
        [$root, $pin] = $this->install(self::data());

        $consent = $this->load($root, $pin);

        $this->assertSame('rev-0001', $consent->versionId());
        $this->assertSame(self::FIRST_DAY, $consent->effectiveFrom());
        $this->assertSame($pin, $consent->registrySha256());
        $this->assertSame(hash('sha256', self::fragment(1)), $consent->fragmentSha256());
        $this->assertSame('Synthetic consent title 1', $consent->title());
        $this->assertSame([
            ['tag' => 'p', 'html' => 'Synthetic paragraph with &#039;single&#039; and &quot;double&quot; quotes, «guillemets» — a dash.'],
            ['tag' => 'h2', 'html' => '1. Synthetic section'],
            ['tag' => 'p', 'html' => 'Read the <a href="/' . self::ASSETS['personal-data-policy']
                . '" target="_blank" rel="noopener">synthetic policy 1</a>.'],
        ], $consent->blocks());
        $this->assertSame(array_fill_keys(LegalRegistry::DOCUMENT_KEYS, 'rev-0001'), $consent->currentVersions());
        $this->assertCount(6, $consent->currentVersions());

        $this->assertEquals($consent, $this->load($root, $pin), 'the same input gives the same result');
        $this->assertSame($consent->blocks(), $this->load($root, $pin)->blocks());

        $blocks = $consent->blocks();
        $blocks[] = ['tag' => 'p', 'html' => 'tampered'];
        $versions = $consent->currentVersions();
        $versions['user-agreement'] = 'rev-9999';
        $this->assertCount(3, $consent->blocks(), 'a returned copy cannot change the result');
        $this->assertSame('rev-0001', $consent->currentVersions()['user-agreement']);

        $this->assertSame([], glob($root . '/versions/*/*/*.pdf') ?: [], 'the archive holds no PDF: none is ever read');
    }

    public function test_the_factory_takes_exactly_the_four_required_arguments_and_the_class_is_immutable(): void
    {
        $class = new \ReflectionClass(LegalCurrentConsent::class);

        $this->assertTrue($class->isFinal());
        $this->assertTrue($class->isReadOnly());
        $this->assertFalse($class->isAbstract());
        $this->assertFalse($class->getParentClass());
        $this->assertSame([], $class->getInterfaceNames());
        $this->assertTrue($class->getConstructor()->isPrivate(), 'the factory is the only way to obtain an instance');
        foreach ($class->getProperties() as $property) {
            $this->assertTrue($property->isReadOnly() && $property->isPrivate(), $property->getName());
        }

        $load = $class->getMethod('load');
        $this->assertTrue($load->isStatic() && $load->isPublic());
        $this->assertSame(['archiveRoot', 'assetRoot', 'now', 'registrySha256Pin'],
            array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $load->getParameters()));
        $this->assertSame('string,string,DateTimeInterface,string',
            implode(',', array_map(static fn (\ReflectionParameter $p): string => (string) $p->getType(), $load->getParameters())));
        foreach ($load->getParameters() as $parameter) {
            $this->assertFalse($parameter->isOptional(), $parameter->getName());
        }
        // PHP 8.5 reports the resolved class name where earlier versions report "self".
        $this->assertContains((string) $load->getReturnType(), ['self', LegalCurrentConsent::class]);

        $public = [];
        foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $public[] = $method->getName();
        }
        sort($public);
        $this->assertSame(
            ['blocks', 'currentVersions', 'effectiveFrom', 'fragmentSha256', 'load', 'registrySha256', 'title', 'versionId'],
            $public,
            'no historical, arbitrary-version, registry, path or setter API'
        );

        $this->assertThrows(\Error::class, static fn () => new LegalCurrentConsent());
    }

    // ------------------------------------------------------------------------------------- B. registry and pin

    public function test_an_invalid_pin_is_rejected_before_any_document_is_read(): void
    {
        // The root and registry do not exist: only argument validation can reject first.
        $missing = $this->base() . DIRECTORY_SEPARATOR . 'does-not-exist';
        $valid = str_repeat('a', 64);
        foreach ([
            '', strtoupper($valid), substr($valid, 1), $valid . 'a', str_repeat('g', 64), $valid . "\n", ' ' . $valid,
            "$valid\0", 'sha256:' . $valid,
        ] as $pin) {
            $this->assertLoadRejected('loader_argument', $missing, $pin, label: var_export($pin, true));
        }
        [$root] = $this->install(self::data());
        unlink($root . '/registry.json');
        $this->assertLoadRejected('loader_argument', $root, strtoupper($valid), label: 'registry absent, pin invalid');
        $this->assertLoadRejected('loader_registry_unreadable', $root, $valid, label: 'registry absent, pin valid');
    }

    public function test_the_pin_is_checked_on_the_exact_bytes_before_anything_is_parsed(): void
    {
        [$root, $pin] = $this->install(self::data());
        $this->assertLoadRejected('loader_registry_pin', $root, self::PIN_WRONG, label: 'incorrect pin');

        // Changed after the pin was generated: still a perfectly canonical, valid registry.
        $changed = self::data();
        $changed['documents'][self::UA]['versions'][0]['approval_reference'] = 'SYN-APR-CHANGED';
        [$otherRoot] = $this->install($changed);
        $this->assertLoadRejected('loader_registry_pin', $otherRoot, $pin, label: 'registry changed after pin generation');
        $this->assertSame('rev-0001', $this->load($otherRoot, hash('sha256', self::encode($changed)))->versionId(), 'valid under its own pin');

        // Garbage bytes: with a wrong pin the pin decides; only with the right pin does the parser speak.
        $garbage = $this->newRoot();
        $this->put($garbage . '/registry.json', "not json\n");
        $this->assertLoadRejected('loader_registry_pin', $garbage, $pin, label: 'pin before parse');
        $this->assertLoadRejected('registry_json', $garbage, hash('sha256', "not json\n"), label: 'right pin, malformed');
    }

    public function test_missing_empty_oversized_and_non_regular_registries_are_rejected(): void
    {
        $pin = str_repeat('c', 64);

        $absent = $this->newRoot();
        $this->assertLoadRejected('loader_registry_unreadable', $absent, $pin, label: 'missing');

        $empty = $this->newRoot();
        $this->put($empty . '/registry.json', '');
        $this->assertLoadRejected('loader_registry_unreadable', $empty, hash('sha256', ''), label: 'empty, even with its own pin');

        $oversized = $this->newRoot();
        $bytes = str_repeat(' ', LegalRegistry::MAX_BYTES) . "\n";
        $this->put($oversized . '/registry.json', $bytes);
        $this->assertLoadRejected('loader_registry_unreadable', $oversized, hash('sha256', $bytes), label: 'one byte above the maximum');

        $atLimit = $this->newRoot();
        $bytes = str_repeat(' ', LegalRegistry::MAX_BYTES - 1) . "\n";
        $this->put($atLimit . '/registry.json', $bytes);
        $this->assertLoadRejected('registry_json', $atLimit, hash('sha256', $bytes), label: 'exactly the maximum reaches the validator');

        $directory = $this->newRoot();
        mkdir($directory . '/registry.json');
        $this->assertLoadRejected('loader_registry_unreadable', $directory, $pin, label: 'directory instead of file');
    }

    public function test_prepared_and_mixed_state_registries_are_rejected_with_the_validator_reason(): void
    {
        $prepared = self::data();
        foreach (array_keys($prepared['documents']) as $i) {
            $prepared['documents'][$i]['activations'] = [];
        }
        [$root, $pin] = $this->install($prepared);
        $this->assertLoadRejected('registry_activation', $root, $pin, label: 'prepared');

        $mixed = self::data();
        $mixed['documents'][self::UA]['activations'] = [];
        [$root, $pin] = $this->install($mixed);
        $this->assertLoadRejected('registry_activation', $root, $pin, label: 'mixed');
    }

    public function test_malformed_and_noncanonical_registries_keep_their_validator_reason_without_its_message(): void
    {
        $valid = self::encode(self::data());
        foreach ([
            'registry_noncanonical' => json_encode(self::data(), JSON_UNESCAPED_SLASHES) . "\n",
            'registry_encoding' => "\xEF\xBB\xBF" . $valid,
            'registry_json' => "{\n    \"format\": 1,\n",
        ] as $reason => $bytes) {
            $root = $this->newRoot();
            $this->put($root . '/registry.json', $bytes);
            $this->assertLoadRejected($reason, $root, hash('sha256', $bytes), label: $reason);
        }

        $keys = self::data();
        array_pop($keys['documents']);
        [$root, $pin] = $this->install($keys);
        try {
            $this->load($root, $pin);
            $this->fail('a registry with five documents must be rejected');
        } catch (LegalArchiveException $e) {
            $this->assertSame('registry_documents', $e->reason);
            $this->assertSame('legal archive rejected: registry_documents', $e->getMessage(), 'the validator detail is not forwarded');
            $this->assertNull($e->getPrevious());
        }
    }

    // ------------------------------------------------------------------------------------- C. fragment

    public function test_a_missing_or_non_regular_or_empty_fragment_is_rejected(): void
    {
        [$root, $pin] = $this->install(self::data(), [1 => null]);
        $this->assertLoadRejected('loader_fragment_unreadable', $root, $pin, label: 'missing');

        [$root, $pin] = $this->install(self::data(), [1 => null]);
        mkdir($root . '/versions/inquiry-consent-text/rev-0001/fragment.html', 0777, true);
        $this->assertLoadRejected('loader_fragment_unreadable', $root, $pin, label: 'directory instead of file');

        [$root, $pin] = $this->install(self::data(), [1 => '']);
        $this->assertLoadRejected('loader_fragment_unreadable', $root, $pin, label: 'empty');
    }

    public function test_fragment_size_and_hash_must_match_the_version_record_exactly(): void
    {
        $original = self::fragment(1);
        $same = str_replace('Synthetic section', 'Synthetic sectiom', $original);
        $this->assertSame(strlen($original), strlen($same));

        foreach ([
            'longer by one byte' => $original . "\n",
            'shorter by one byte' => substr($original, 0, -1),
            'same size, different bytes' => $same,
            'oversized' => $original . str_repeat('x', 200000),
            'other valid fragment' => self::fragment(2),
        ] as $label => $bytes) {
            [$root, $pin] = $this->install(self::data(), [1 => $bytes]);
            $this->assertLoadRejected('loader_fragment_mismatch', $root, $pin, label: $label);
        }
    }

    public function test_fragment_grammar_and_placeholder_binding_keep_their_validator_reason(): void
    {
        foreach ([
            'fragment_markup' => "<h1>T</h1>\n<div>x</div>\n",
            'fragment_placeholder' => "<h1>T</h1>\n<p>No link at all.</p>\n",
            'fragment_structure' => "<p>No heading.</p>\n",
            'fragment_character' => "<h1>T</h1>\n<p>zero\u{200B}width</p>\n",
        ] as $reason => $bytes) {
            $data = self::withFragment(self::data(), 1, $bytes);
            [$root, $pin] = $this->install($data, [1 => $bytes]);
            $this->assertLoadRejected($reason, $root, $pin, label: $reason);
        }
    }

    public function test_only_the_current_fragment_is_read_so_history_is_not_a_full_archive_check(): void
    {
        $data = self::second(self::data());
        foreach ([
            'missing' => null,
            'tampered' => str_replace('Synthetic', 'Tampered', self::fragment(1)),
            'empty' => '',
        ] as $label => $historical) {
            [$root, $pin] = $this->install($data, [1 => $historical]);
            $consent = $this->load($root, $pin);

            $this->assertSame('rev-0002', $consent->versionId(), $label);
            $this->assertSame(self::UPDATE_DAY, $consent->effectiveFrom(), $label);
            $this->assertSame('Synthetic consent title 2', $consent->title(), $label);
        }

        [$root, $pin] = $this->install($data);
        mkdir($root . '/versions/personal-data-policy/rev-0002/document.pdf', 0777, true);
        $this->assertSame('rev-0002', $this->load($root, $pin)->versionId(), 'a PDF artifact is never opened');
    }

    // ------------------------------------------------------------------------------------- D. calendar and versions

    public function test_activations_dated_today_or_earlier_are_accepted_and_later_ones_reject_the_whole_load(): void
    {
        [$root, $pin] = $this->install(self::second(self::data()));
        $this->assertSame('rev-0002', $this->load($root, $pin, instant: '2027-03-10T00:00:00+03:00')->versionId(), 'today');
        $this->assertSame('rev-0002', $this->load($root, $pin, instant: '2030-01-01T00:00:00Z')->versionId(), 'history');
        $this->assertLoadRejected('loader_future_activation', $root, $pin, instant: '2027-03-09T12:00:00+03:00', label: 'tomorrow');

        // A future activation in ANY document rejects the whole load, also where the consent itself is fine.
        foreach (array_keys(LegalRegistry::DOCUMENT_KEYS) as $i) {
            $data = self::data();
            $data['documents'][$i]['activations'][0]['effective_from'] = '2027-03-11';
            [$root, $pin] = $this->install($data);
            $this->assertLoadRejected('loader_future_activation', $root, $pin, label: "document $i");
        }

        // The latest non-future activation is never chosen: there is no scheduled activation.
        $scheduled = self::second(self::data());
        $scheduled['documents'][self::CONSENT]['activations'][1]['effective_from'] = '2027-03-11';
        $scheduled['documents'][self::POLICY]['activations'][1]['effective_from'] = '2027-03-11';
        [$root, $pin] = $this->install($scheduled);
        $this->assertLoadRejected('loader_future_activation', $root, $pin, label: 'scheduled revision');
    }

    public function test_the_moscow_calendar_day_changes_at_midnight_moscow_time_for_any_representation(): void
    {
        [$root, $pin] = $this->install(self::second(self::data()));

        foreach ([
            '2027-03-09T21:00:00Z', '2027-03-10T00:00:00+03:00', '2027-03-09T11:00:00-10:00', '2027-03-10T11:00:00+14:00',
            '2027-03-10T23:59:59+03:00', '2027-03-10T20:59:59Z',
        ] as $instant) {
            $this->assertSame('rev-0002', $this->load($root, $pin, instant: $instant)->versionId(), $instant);
        }
        foreach (['2027-03-09T20:59:59Z', '2027-03-09T23:59:59+03:00', '2027-03-09T10:59:59-10:00', '2027-03-10T10:59:59+14:00'] as $instant) {
            $this->assertLoadRejected('loader_future_activation', $root, $pin, instant: $instant, label: $instant);
        }

        $mutable = new \DateTime('2027-03-09T21:00:00Z');
        $this->assertSame('rev-0002', LegalCurrentConsent::load($root, '', $mutable, $pin)->versionId(), 'any DateTimeInterface');
    }

    public function test_the_process_default_timezone_does_not_matter_and_is_restored(): void
    {
        [$root, $pin] = $this->install(self::second(self::data()));
        $boundary = (new \DateTimeImmutable('2027-03-09T21:00:00Z'))->getTimestamp();
        $previous = date_default_timezone_get();
        try {
            foreach (['UTC', 'Europe/Moscow', 'Pacific/Kiritimati', 'America/Adak', 'Asia/Kolkata'] as $zone) {
                date_default_timezone_set($zone);
                $at = static fn (int $timestamp): \DateTimeImmutable => (new \DateTimeImmutable('@' . $timestamp))
                    ->setTimezone(new \DateTimeZone($zone));

                $this->assertSame('rev-0002', LegalCurrentConsent::load($root, '', $at($boundary), $pin)->versionId(), $zone);
                $this->assertThrows(LegalArchiveException::class,
                    static fn () => LegalCurrentConsent::load($root, '', $at($boundary - 1), $pin), $zone);
            }
        } finally {
            date_default_timezone_set($previous);
        }
        $this->assertSame($previous, date_default_timezone_get());
    }

    public function test_an_unsupported_derived_calendar_date_is_rejected_before_any_document_io(): void
    {
        $missing = $this->base() . DIRECTORY_SEPARATOR . 'does-not-exist';
        $valid = str_repeat('a', 64);
        $base = new \DateTimeImmutable('2027-03-10T12:00:00Z');

        foreach ([0, -1, 10000, 12345] as $year) {
            $instant = $base->setDate($year, 3, 10);
            try {
                LegalCurrentConsent::load($missing, '', $instant, $valid);
                $this->fail("year $year must be rejected");
            } catch (LegalArchiveException $e) {
                $this->assertSame('loader_argument', $e->reason, "year $year");
            }
        }
        $this->assertSame('loader_root', $this->reasonOf(static fn () => LegalCurrentConsent::load($missing, '', $base->setDate(1000, 1, 1), $valid)),
            'the lowest four-digit year is a supported date');
    }

    public function test_forward_reactivation_of_an_earlier_unrestricted_version_is_current(): void
    {
        $data = self::reactivateFirst(self::second(self::data()));
        [$root, $pin] = $this->install($data, [2 => str_replace('Synthetic', 'Tampered', self::fragment(2))]);

        $consent = $this->load($root, $pin);

        $this->assertSame('rev-0001', $consent->versionId());
        $this->assertSame(self::UPDATE_DAY, $consent->effectiveFrom(), 'the LAST activation of the current version');
        $this->assertSame('rev-0001', $consent->currentVersions()['personal-data-policy']);
        $this->assertSame('Synthetic consent title 1', $consent->title());
    }

    public function test_restricted_current_versions_and_wrong_current_links_are_rejected(): void
    {
        $restricted = self::data();
        $restricted['documents'][self::CONSENT]['restrictions'][] = ['version_id' => 'rev-0001', 'reference' => 'SYN-RES-CONSENT-1'];
        [$root, $pin] = $this->install($restricted);
        $this->assertLoadRejected('registry_current_restricted', $root, $pin, label: 'restricted current consent');

        $reactivated = self::reactivateFirst(self::second(self::data()));
        $reactivated['documents'][self::CONSENT]['restrictions'][] = ['version_id' => 'rev-0001', 'reference' => 'SYN-RES-CONSENT-1'];
        [$root, $pin] = $this->install($reactivated);
        $this->assertLoadRejected('registry_current_restricted', $root, $pin, label: 'restricted version made current again');

        $historical = self::second(self::data());
        $historical['documents'][self::CONSENT]['restrictions'][] = ['version_id' => 'rev-0001', 'reference' => 'SYN-RES-CONSENT-1'];
        [$root, $pin] = $this->install($historical);
        $this->assertSame('rev-0002', $this->load($root, $pin)->versionId(), 'a restricted superseded version is fine');

        $link = self::data();
        $link['documents'][self::POLICY]['versions'][] = self::version('personal-data-policy', 2);
        $link['documents'][self::POLICY]['activations'][] = self::activation(2, 'SYN-ACT-POLICY-2', self::UPDATE_DAY);
        [$root, $pin] = $this->install($link);
        $this->assertLoadRejected('registry_current_link', $root, $pin, label: 'current consent links a superseded policy');
    }

    public function test_future_activation_semantics_match_the_accepted_offline_history_contract(): void
    {
        foreach ([
            '2027-03-09' => false, '2027-03-10' => false, '2027-03-11' => true, '2026-01-01' => false,
        ] as $date => $future) {
            $data = self::data();
            $data['documents'][self::UA]['activations'][0]['effective_from'] = $date;
            $raw = self::encode($data);
            [$root, $pin] = $this->install($data);

            $history = $this->reasonOf(static fn () => LegalHistoryCheck::rebuild($raw, $raw, self::UPDATE_DAY));
            $loader = $this->reasonOf(fn () => $this->load($root, $pin));

            $this->assertSame($future ? 'history_date_future' : null, $history, $date);
            $this->assertSame($future ? 'loader_future_activation' : null, $loader, $date);
        }
    }

    // ------------------------------------------------------------------------------------- E. asset roots

    public function test_an_explicit_asset_root_only_prefixes_the_registered_public_paths(): void
    {
        [$root, $pin] = $this->install(self::data());

        foreach (['', '/base', 'https://example.invalid', 'http://localhost:8000/base/app', 'https://example.invalid:8443/a_b-c~d'] as $assetRoot) {
            $blocks = $this->load($root, $pin, $assetRoot)->blocks();
            $this->assertSame(
                'Read the <a href="' . $assetRoot . '/' . self::ASSETS['personal-data-policy']
                . '" target="_blank" rel="noopener">synthetic policy 1</a>.',
                $blocks[2]['html'],
                var_export($assetRoot, true)
            );
        }
    }

    public function test_unsafe_asset_roots_are_rejected_before_any_document_io(): void
    {
        $missing = $this->base() . DIRECTORY_SEPARATOR . 'does-not-exist';
        $pin = str_repeat('a', 64);
        foreach ([
            'https://example.invalid/', '//evil.invalid', 'javascript:alert(1)', 'https://user@example.invalid',
            'https://example.invalid?x=1', 'https://example.invalid#x', '/base/../x', '/./x', 'base', 'ftp://example.invalid',
            "/base\n", '/a b', '"onmouseover="x', str_repeat('/a', 600), '/base/', "/a\0b",
        ] as $assetRoot) {
            $this->assertLoadRejected('loader_argument', $missing, $pin, $assetRoot, label: var_export($assetRoot, true));
        }
    }

    // ------------------------------------------------------------------------------------- F. filesystem boundary

    public function test_a_platform_absolute_root_is_accepted_including_windows_drive_paths(): void
    {
        [$root, $pin] = $this->install(self::data());

        if (PHP_OS_FAMILY === 'Windows') {
            $this->assertSame(1, preg_match('~^[A-Za-z]:\\\\~', $root), 'a legitimate drive-absolute path');
            $this->assertSame('rev-0001', $this->load(str_replace('\\', '/', $root), $pin)->versionId(), 'forward slashes');
            $this->assertSame('rev-0001', $this->load(strtolower($root), $pin)->versionId(), 'case-insensitive volume');
        } else {
            $this->assertStringStartsWith('/', $root);
        }
        $this->assertSame('rev-0001', $this->load($root, $pin)->versionId());
    }

    public function test_unsafe_root_shapes_are_rejected_before_any_io(): void
    {
        [$root, $pin] = $this->install(self::data());
        $s = DIRECTORY_SEPARATOR;
        $cases = [
            'empty' => '',
            'relative' => 'archive',
            'dot relative' => '.' . $s . 'archive',
            'parent relative' => '..' . $s . 'archive',
            'stream wrapper php' => 'php://memory',
            'stream wrapper data' => 'data:text/plain,x',
            'stream wrapper file' => 'file://' . $root,
            'stream wrapper phar' => 'phar://' . $root . '/x.phar',
            'stream wrapper glob' => 'glob://' . $root . '*',
            'compression wrapper' => 'compress.zlib://' . $root,
            'NUL' => $root . "\0",
            'line feed' => $root . "\n",
            'tab' => $root . "\t",
            'delete character' => $root . "\x7F",
            'over-long' => $root . $s . str_repeat('a', LegalCurrentConsent::MAX_ROOT_BYTES),
            'UNC backslashes' => '\\\\server\\share\\archive',
            'UNC slashes' => '//server/share/archive',
            'device namespace' => '\\\\.\\C:\\archive',
            'extended-length' => '\\\\?\\C:\\archive',
            'double separator' => str_replace($s . 'archive-', $s . $s . 'archive-', $root),
            'trailing separator' => $root . $s,
            'dot component' => $root . $s . '.',
            'parent component' => $root . $s . '..' . $s . basename($root),
            'asterisk' => $root . $s . 'a*',
            'question mark' => $root . $s . 'a?',
            'angle bracket' => $root . $s . 'a<',
            'pipe' => $root . $s . 'a|',
            'quote' => $root . $s . 'a"',
            'colon' => $root . $s . 'a:b',
        ];
        if (PHP_OS_FAMILY === 'Windows') {
            $cases += [
                'drive-relative' => 'C:archive',
                'drive only' => 'C:',
                'drive root' => 'C:\\',
                'rooted without drive' => '\\archive',
                'alternate data stream' => $root . ':stream',
                'trailing dot' => $root . '.',
                'trailing space' => $root . ' ',
                'reserved name' => dirname($root) . '\\CON',
                'reserved name with extension' => dirname($root) . '\\nul.txt',
                'reserved numbered name' => dirname($root) . '\\COM1',
            ];
        } else {
            $cases += [
                'windows drive path' => 'C:\\archive',
                'backslash component' => $root . '/a\\b',
                'double slash start' => '/' . $root,
            ];
        }

        foreach ($cases as $label => $candidate) {
            $this->assertLoadRejected('loader_root', $candidate, $pin, label: $label);
        }
    }

    public function test_a_missing_or_non_directory_root_is_rejected(): void
    {
        [$root, $pin] = $this->install(self::data());

        $this->assertLoadRejected('loader_root', $root . '-absent', $pin, label: 'missing');
        $this->assertLoadRejected('loader_root', dirname($root) . DIRECTORY_SEPARATOR . 'absent' . DIRECTORY_SEPARATOR . 'archive', $pin, label: 'missing parent');

        $file = $this->base() . DIRECTORY_SEPARATOR . 'a-file';
        $this->put($file, 'x');
        $this->assertLoadRejected('loader_root', $file, $pin, label: 'a file, not a directory');
    }

    public function test_symbolic_links_are_rejected_for_the_root_the_files_and_the_directories(): void
    {
        [$real, $pin] = $this->install(self::data());
        $link = $this->base() . DIRECTORY_SEPARATOR . 'link-root';
        if (! $this->tryLink($real, $link)) {
            $this->markTestSkipped('symbolic links cannot be created by this account on this platform (PHP symlink() failed, '
                . 'Windows needs an elevated or developer-mode token): the symlink branch was NOT exercised; '
                . 'only the resolved-location comparison is covered, by the junction tests on Windows');
        }
        $this->assertLoadRejected('loader_root', $link, $pin, label: 'symlinked root');

        [$root, $pin] = $this->install(self::data());
        $registry = $root . '/registry.json';
        rename($registry, $root . '/registry.real');
        $this->assertTrue($this->tryLink($root . '/registry.real', $registry));
        $this->assertLoadRejected('loader_registry_unreadable', $root, $pin, label: 'symlinked registry');

        [$root, $pin] = $this->install(self::data());
        $fragment = $root . '/versions/inquiry-consent-text/rev-0001/fragment.html';
        rename($fragment, $fragment . '.real');
        $this->assertTrue($this->tryLink($fragment . '.real', $fragment));
        $this->assertLoadRejected('loader_fragment_unreadable', $root, $pin, label: 'symlinked fragment');

        [$root, $pin] = $this->install(self::data());
        rename($root . '/versions', $root . '/versions.real');
        $this->assertTrue($this->tryLink($root . '/versions.real', $root . '/versions'));
        $this->assertLoadRejected('loader_fragment_unreadable', $root, $pin, label: 'symlinked intermediate directory');
    }

    public function test_windows_junctions_are_rejected_through_the_resolved_location_check(): void
    {
        $this->requireWindows('NTFS junctions exist only on Windows');
        [$real, $pin] = $this->install(self::data());

        $junctionRoot = $this->base() . DIRECTORY_SEPARATOR . 'junction-root';
        $this->junction($junctionRoot, $real);
        $this->assertLoadRejected('loader_root', $junctionRoot, $pin, label: 'junction as the root');

        [$root, $pin] = $this->install(self::data());
        $elsewhere = $this->base() . DIRECTORY_SEPARATOR . 'elsewhere';
        mkdir($elsewhere);
        rename($root . '/versions', $elsewhere . '/versions');
        $this->junction($root . '/versions', $elsewhere . '/versions');
        $this->assertLoadRejected('loader_fragment_unreadable', $root, $pin, label: 'junction as an intermediate directory');
        $this->assertFileExists($elsewhere . '/versions/inquiry-consent-text/rev-0001/fragment.html', 'the target was never touched');
    }

    public function test_redirection_in_the_ancestors_of_the_trusted_root_is_accepted_as_a_documented_limit(): void
    {
        $this->requireWindows('NTFS junctions exist only on Windows');
        $store = $this->base() . DIRECTORY_SEPARATOR . 'store';
        mkdir($store);
        [$root, $pin] = $this->install(self::data(), at: $store . DIRECTORY_SEPARATOR . 'archive');
        $via = $this->base() . DIRECTORY_SEPARATOR . 'via';
        $this->junction($via, $store);

        $this->assertSame('rev-0001', $this->load($via . DIRECTORY_SEPARATOR . 'archive', $pin)->versionId(),
            'the root is trusted caller input; only its own location and its content are checked');
        $this->assertFileExists($root . '/registry.json');
    }

    public function test_the_opened_handle_must_be_a_regular_file(): void
    {
        $isRegular = new \ReflectionMethod(LegalCurrentConsent::class, 'isRegularHandle');
        $file = $this->base() . DIRECTORY_SEPARATOR . 'plain';
        $this->put($file, 'x');
        $handle = fopen($file, 'rb');
        $this->assertTrue($isRegular->invoke(null, $handle));
        fclose($handle);

        // A pipe to a short-lived PHP child: neither a device nor a network endpoint.
        $process = proc_open([PHP_BINARY, '-n', '-r', 'usleep(200000);'], [1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        try {
            $this->assertFalse($isRegular->invoke(null, $pipes[1]), 'a pipe is not a regular file');
        } finally {
            fclose($pipes[1]);
            proc_close($process);
        }
    }

    public function test_reads_are_bounded_and_every_handle_is_closed(): void
    {
        $read = new \ReflectionMethod(LegalCurrentConsent::class, 'read');
        $file = $this->base() . DIRECTORY_SEPARATOR . 'big';
        $this->put($file, str_repeat('x', 5000));

        $this->assertSame(11, strlen($read->invoke(null, $file, 11, 'loader_x')), 'never more than the limit');
        $this->assertSame(5000, strlen($read->invoke(null, $file, 6000, 'loader_x')));

        [$root, $pin] = $this->install(self::data());
        $open = count(get_resources('stream'));
        $this->load($root, $pin);
        $this->assertSame($open, count(get_resources('stream')), 'success leaves no handle open');
        foreach ([self::PIN_WRONG] as $wrong) {
            $this->assertLoadRejected('loader_registry_pin', $root, $wrong);
        }
        [$other, $otherPin] = $this->install(self::data(), [1 => 'x']);
        $this->assertLoadRejected('loader_fragment_mismatch', $other, $otherPin);
        $this->assertSame($open, count(get_resources('stream')), 'failure leaves no handle open');
    }

    public function test_files_that_cannot_be_read_are_rejected(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('relies on the mandatory byte-range locking of Windows; no portable unreadable-file '
                . 'fixture exists without permission changes, which this slice does not make');
        }
        [$root, $pin] = $this->install(self::data());
        foreach ([
            'loader_registry_unreadable' => $root . '/registry.json',
            'loader_fragment_unreadable' => $root . '/versions/inquiry-consent-text/rev-0001/fragment.html',
        ] as $reason => $file) {
            $lock = fopen($file, 'c+b');
            $this->locks[] = $lock;
            $this->assertTrue(flock($lock, LOCK_EX));
            $this->assertLoadRejected($reason, $root, $pin, label: $reason);
            flock($lock, LOCK_UN);
            fclose($lock);
            $this->locks = [];
            $this->assertSame('rev-0001', $this->load($root, $pin)->versionId(), 'readable again once released');
        }
    }

    // ------------------------------------------------------------------------------------- G. error isolation

    public function test_failures_carry_only_a_fixed_reason_and_no_path_pin_argument_or_content(): void
    {
        $marker = 'SECRET-MARK-' . bin2hex(random_bytes(4));
        $root = $this->base() . DIRECTORY_SEPARATOR . $marker;
        mkdir($root);
        $data = self::data();
        $data['documents'][self::UA]['versions'][0]['approval_reference'] = $marker;
        $raw = self::encode($data);
        $this->put($root . '/registry.json', $raw);
        $pin = hash('sha256', $raw);

        $cases = [
            'loader_registry_pin' => [$root, self::PIN_WRONG, ''],
            'loader_argument' => [$root, strtoupper($pin), ''],
            'loader_root' => [$root . '-absent', $pin, ''],
            'loader_fragment_unreadable' => [$root, $pin, ''],
            'loader_registry_unreadable' => [$this->newRoot(), $pin, ''],
        ];
        foreach ($cases as $reason => [$candidateRoot, $candidatePin, $assetRoot]) {
            $this->assertLoadRejected($reason, $candidateRoot, $candidatePin, $assetRoot, label: $reason, hide: [$marker, $raw]);
        }
        $this->assertLoadRejected('loader_argument', $root, $pin, '/' . $marker . '/../x', label: 'asset root', hide: [$marker]);
    }

    public function test_an_unexpected_internal_failure_becomes_a_controlled_rejection(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('uses the mandatory byte-range locking of Windows to provoke a PHP notice inside the loader');
        }
        [$root, $pin] = $this->install(self::data());
        $lock = fopen($root . '/registry.json', 'c+b');
        $this->locks[] = $lock;
        $this->assertTrue(flock($lock, LOCK_EX));

        $secret = 'SECRET-HANDLER-TEXT-' . bin2hex(random_bytes(4));
        set_error_handler(static function (int $number, string $message) use ($secret): never {
            throw new \RuntimeException($secret . ' ' . $message);
        });
        try {
            try {
                LegalCurrentConsent::load($root, '', new \DateTimeImmutable(self::NOW), $pin);
                $this->fail('the provoked failure must be rejected');
            } catch (LegalArchiveException $e) {
                $this->assertSame('loader_internal', $e->reason);
                $this->assertSame('legal archive rejected: loader_internal', $e->getMessage());
                $this->assertNull($e->getPrevious(), 'the original exception is not attached');
                $this->assertStringNotContainsString($secret, $e->getMessage());
            }
        } finally {
            restore_error_handler();
            flock($lock, LOCK_UN);
            fclose($lock);
            $this->locks = [];
        }
    }

    public function test_the_closed_reason_set_matches_the_accepted_validators_and_the_loader_exactly(): void
    {
        $reasons = (new \ReflectionClassConstant(LegalCurrentConsent::class, 'REASONS'))->getValue();
        $this->assertSame(count($reasons), count(array_unique($reasons)), 'no duplicate');

        // Vocabulary of the accepted validators, derived from their sources (literal reasons, helper-passed ones included).
        $validator = self::validatorReasons();
        $this->assertGreaterThan(30, count($validator));
        foreach (self::PREPARED_ONLY as $reason) {
            $this->assertContains($reason, $validator, 'the exclusion list is not stale');
            $this->assertNotContains($reason, $reasons, 'prepared-state codes are not producible here');
        }
        $expected = array_values(array_diff($validator, self::PREPARED_ONLY));
        $actual = array_values(array_filter($reasons, static fn (string $r): bool => ! str_starts_with($r, 'loader_')));
        sort($expected);
        sort($actual);
        $this->assertSame($expected, $actual, 'the validator part of the set is exactly the accepted vocabulary');

        // The loader part is exactly the loader_* codes the class itself uses.
        preg_match_all("/'(loader_[a-z0-9_]+)'/", $this->source(), $found);
        $used = array_values(array_unique($found[1]));
        $listed = array_values(array_filter($reasons, static fn (string $r): bool => str_starts_with($r, 'loader_')));
        sort($used);
        sort($listed);
        $this->assertSame($used, $listed);

        foreach ($reasons as $reason) {
            $this->assertSame(1, preg_match('/^(?:loader|registry|fragment)_[a-z0-9_]+$/D', $reason), $reason);
            $this->assertStringStartsNotWith('package_', $reason, 'no package-specific code');
        }
    }

    public function test_every_known_reason_is_preserved_exactly_and_without_its_detail(): void
    {
        $this->requireWindowsLock();
        $reasons = (new \ReflectionClassConstant(LegalCurrentConsent::class, 'REASONS'))->getValue();

        $this->withLockedRegistry(function (string $root, string $pin) use ($reasons): void {
            foreach ($reasons as $reason) {
                $secret = 'SECRET-DETAIL-' . bin2hex(random_bytes(4));
                $e = $this->loadWithHandlerThrowing($root, $pin, new LegalArchiveException($reason, $secret));
                $this->assertSame($reason, $e->reason, $reason);
                $this->assertSame('legal archive rejected: ' . $reason, $e->getMessage(), "$reason: no detail");
                $this->assertNull($e->getPrevious(), $reason);
                $this->assertStringNotContainsString($secret, $this->loaderFrame($e), $reason);
            }
        });
    }

    public function test_unknown_foreign_and_malformed_reasons_become_loader_internal_whatever_their_prefix(): void
    {
        $this->requireWindowsLock();
        $cases = [
            'unknown registry code' => 'registry_future_reason',
            'unknown fragment code' => 'fragment_future_reason',
            'unknown loader code' => 'loader_future_reason',
            'package code' => 'package_hash',
            'package code, registry-like' => 'package_registry_json',
            'known code with a suffix' => 'registry_json_extra',
            'known code with a prefix' => 'x_registry_json',
            'uppercase' => 'REGISTRY_JSON',
            'bare prefix' => 'registry_',
            'empty' => '',
            'trailing line feed' => "registry_json\n",
            'leading space' => ' registry_json',
            'hyphen instead of underscore' => 'registry-json',
            'over-long, otherwise valid shape' => 'registry_' . str_repeat('a', 80),
            'prepared-state registry code' => 'registry_not_prepared',
            'prepared-state version code' => 'registry_prepared_version',
            'prepared-state current code' => 'registry_prepared_no_current',
            'free text' => 'a path C:\\secret\\archive and a pin',
        ];

        $this->withLockedRegistry(function (string $root, string $pin) use ($cases): void {
            foreach ($cases as $label => $reason) {
                $secret = 'SECRET-DETAIL-' . bin2hex(random_bytes(4));
                $e = $this->loadWithHandlerThrowing($root, $pin, new LegalArchiveException($reason, $secret));
                $this->assertSame('loader_internal', $e->reason, $label);
                $this->assertSame('legal archive rejected: loader_internal', $e->getMessage(), $label);
                $this->assertNull($e->getPrevious(), $label);
                $trace = $this->loaderFrame($e);
                $this->assertStringNotContainsString($secret, $e->getMessage(), $label);
                $this->assertStringNotContainsString($secret, $trace, $label);
                if ($reason !== '') {
                    $this->assertStringNotContainsString($reason, $e->getMessage(), $label);
                }
            }
        });
    }

    public function test_other_throwables_and_previous_exceptions_still_become_loader_internal_without_a_previous(): void
    {
        $this->requireWindowsLock();

        $this->withLockedRegistry(function (string $root, string $pin): void {
            $secret = 'SECRET-THROWABLE-' . bin2hex(random_bytes(4));
            foreach ([
                'runtime' => new \RuntimeException($secret),
                'error' => new \Error($secret),
                'known reason inside a wrapper' => new \RuntimeException($secret, 0, new LegalArchiveException('registry_json', $secret)),
                'validator exception as previous' => new \LogicException($secret, 3, new \RuntimeException($secret)),
            ] as $label => $thrown) {
                $e = $this->loadWithHandlerThrowing($root, $pin, $thrown);
                $this->assertSame('loader_internal', $e->reason, $label);
                $this->assertSame('legal archive rejected: loader_internal', $e->getMessage(), $label);
                $this->assertNull($e->getPrevious(), $label);
                $this->assertStringNotContainsString($secret, $this->loaderFrame($e), $label);
            }
        });
    }

    // ------------------------------------------------------------------------------------- H. scope and sources

    public function test_the_source_never_names_the_prepared_state_entry_points(): void
    {
        $raw = $this->source();

        foreach (['parsePrepared', 'checkPreparedTar', 'verifyPrepared'] as $identifier) {
            $this->assertStringNotContainsString($identifier, $raw, 'not even in a comment');
        }
        $this->assertStringContainsString('LegalRegistry::parse(', $raw);
    }

    public function test_the_class_has_no_clock_request_environment_framework_process_network_write_or_activation_code(): void
    {
        $code = (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $this->source());

        foreach ([
            'clock' => '/\b(?:time|date|gmdate|mktime|strtotime|microtime|hrtime|date_create\w*|date_default_timezone_\w+)\s*\(|\bCarbon\b|\bnow\s*\(|new\s+DateTime(?:Immutable)?\s*\(/i',
            'request, environment, configuration' => '/\b(?:request|asset|url|route|config|env|getenv|putenv|app|base_path|storage_path|public_path|resource_path|ini_set|ini_get)\s*\(|\$_(?:ENV|SERVER|GET|POST|COOKIE|REQUEST|SESSION)\b|\$GLOBALS|\$argv\b/',
            'framework' => '/\b(?:Illuminate|Facades|Log::|logger\s*\(|report\s*\(|abort\s*\(|response\s*\(|view\s*\(|Cache::|Storage::|DB::)/',
            'process and network' => '/\b(?:proc_open|popen|exec|shell_exec|system|passthru|curl_\w+|fsockopen|pfsockopen|stream_socket_\w+|gethostby\w+|mail|file_get_contents)\s*\(|`/',
            'writes' => '/\b(?:fwrite|fputs|file_put_contents|unlink|rename|copy|mkdir|rmdir|touch|chmod|chown|tempnam|tmpfile|symlink|link|ftruncate|flock)\s*\(/',
            'includes' => '/\b(?:require|require_once|include|include_once)\b/',
            'enumeration' => '/\b(?:scandir|glob|opendir|readdir|dir)\s*\(|\b(?:DirectoryIterator|RecursiveDirectoryIterator|FilesystemIterator|GlobIterator)\b/',
            'caching and error handlers' => '/\bstatic\s+\$|\b(?:apcu_\w+|set_error_handler|set_exception_handler|error_log|trigger_error|assert)\s*\(/',
            'output' => '/\b(?:echo|print|printf|var_dump|var_export|print_r|dd|dump)\b/',
            'public PDF access' => '/CONTENT_PDF|publicFiles|PUBLIC_FILE_BINDINGS|\.pdf|public\//',
        ] as $label => $pattern) {
            $this->assertSame(0, preg_match($pattern, $code, $found), "$label: " . ($found[0] ?? ''));
        }
        $this->assertSame(1, substr_count($code, "fopen("), 'one read handle');
    }

    public function test_nothing_else_in_the_application_references_the_loader(): void
    {
        $root = dirname(__DIR__, 2);
        $found = [];
        $this->assertStringNotContainsString('LegalCurrentConsent', (string) file_get_contents("$root/public/index.php"));
        foreach (['app', 'routes', 'resources/views', 'config', 'bootstrap', 'database', 'scripts'] as $directory) {
            if (! is_dir("$root/$directory")) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$directory", \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (! $file->isFile() || ! preg_match('/\.(?:php|json)$/', $file->getFilename())) {
                    continue;
                }
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                // S1B-RT-PREP-01: the unwired page-response component is the loader's one permitted consumer.
                if (in_array($relative, ['app/Services/Legal/LegalCurrentConsent.php',
                    'app/Services/Legal/LegalConsentPageResponse.php'], true)) {
                    continue;
                }
                if (str_contains((string) file_get_contents($file->getPathname()), 'LegalCurrentConsent')) {
                    $found[] = $relative;
                }
            }
        }

        $this->assertSame([], $found, 'the loader is unwired: no route, view, controller, provider, command or script uses it');
    }

    public function test_the_builder_manifest_and_application_archive_are_untouched_by_this_slice(): void
    {
        $root = dirname(__DIR__, 2);
        $builder = (string) file_get_contents("$root/scripts/release/build-public-package.php");
        $manifest = (string) file_get_contents("$root/scripts/release/public-package-manifest.json");

        $this->assertStringContainsString('NOT_ACTIVE', $builder, 'legal_archive=NOT_ACTIVE is unchanged');
        $this->assertStringNotContainsString('LegalCurrentConsent', $builder);
        $this->assertStringNotContainsString('LegalCurrentConsent', $manifest);
        $this->assertStringNotContainsString('legal-archive', $manifest, 'the manifest still does not package an archive');
        $this->assertFalse(file_exists("$root/resources/legal-archive") || is_link("$root/resources/legal-archive"),
            'no application archive, registry or placeholder exists');
        $this->assertFalse(is_dir("$root/storage/legal-archive"));
    }

    // ------------------------------------------------------------------------------------- helpers

    private function load(string $root, string $pin, string $assetRoot = '', string $instant = self::NOW): LegalCurrentConsent
    {
        return LegalCurrentConsent::load($root, $assetRoot, new \DateTimeImmutable($instant), $pin);
    }

    /**
     * @param list<string> $hide values that must not appear in the message or in the arguments of the load() frame
     */
    private function assertLoadRejected(
        string $reason,
        string $root,
        string $pin,
        string $assetRoot = '',
        string $instant = self::NOW,
        string $label = '',
        array $hide = [],
    ): void {
        try {
            $this->load($root, $pin, $assetRoot, $instant);
        } catch (LegalArchiveException $e) {
            $this->assertSame($reason, $e->reason, "$label: " . $e->getMessage());
            $this->assertSame('legal archive rejected: ' . $reason, $e->getMessage(), "$label: no detail is forwarded");
            $this->assertNull($e->getPrevious(), $label);
            $frame = $e->getTrace()[0] ?? [];
            $this->assertSame('load', $frame['function'] ?? null, $label);
            $arguments = print_r($frame['args'] ?? [], true);
            // Only distinctive values: a short relative root such as "archive" legitimately occurs in the fixed message.
            foreach (array_filter([$root, $pin, $assetRoot, ...$hide], static fn (string $v): bool => strlen($v) >= 12) as $value) {
                $this->assertStringNotContainsString($value, $e->getMessage(), $label);
                $this->assertStringNotContainsString($value, $arguments, "$label: sensitive arguments are redacted in the trace");
            }

            return;
        }
        $this->fail("$label: must be rejected with $reason");
    }

    /** Fixed reasons of the registry's prepared-state path: not producible through the active-state entry point. */
    private const PREPARED_ONLY = ['registry_not_prepared', 'registry_prepared_version', 'registry_prepared_no_current'];

    /** @return list<string> every literal registry_* / fragment_* reason of the accepted validators, sorted */
    private static function validatorReasons(): array
    {
        $directory = dirname(__DIR__, 2) . '/app/Services/Legal/';
        $reasons = [];
        foreach (['LegalRegistry.php', 'LegalFragment.php'] as $file) {
            preg_match_all("/'((?:registry|fragment)_[a-z0-9_]+)'/", (string) file_get_contents($directory . $file), $found);
            $reasons = [...$reasons, ...$found[1]];
        }
        $reasons = array_values(array_unique($reasons));
        sort($reasons);

        return $reasons;
    }

    private function requireWindowsLock(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('uses the mandatory byte-range locking of Windows to provoke a PHP notice inside the loader');
        }
    }

    /**
     * Runs $body with a valid archive whose registry.json is exclusively locked, so that every load() raises a PHP
     * notice inside the loader (the same deterministic mechanism as the internal-failure test above).
     *
     * @param callable(string, string): void $body
     */
    private function withLockedRegistry(callable $body): void
    {
        [$root, $pin] = $this->install(self::data());
        $lock = fopen($root . '/registry.json', 'c+b');
        $this->locks[] = $lock;
        $this->assertTrue(flock($lock, LOCK_EX));
        try {
            $body($root, $pin);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            $this->locks = [];
        }
    }

    /**
     * The load() frame of the exception's trace, printed with its arguments. Only this frame belongs to the loader:
     * the frames above it are the caller's (here: test helpers that legitimately hold the provoked exception).
     */
    private function loaderFrame(LegalArchiveException $e): string
    {
        $frame = $e->getTrace()[0] ?? [];
        $this->assertSame('load', $frame['function'] ?? null);

        return print_r($frame, true);
    }

    /** load() with an error handler that throws $thrown from inside the loader; returns the exception load() throws. */
    private function loadWithHandlerThrowing(string $root, string $pin, \Throwable $thrown): LegalArchiveException
    {
        set_error_handler(static function () use ($thrown): never {
            throw $thrown;
        });
        try {
            LegalCurrentConsent::load($root, '', new \DateTimeImmutable(self::NOW), $pin);
        } catch (LegalArchiveException $e) {
            return $e;
        } finally {
            restore_error_handler();
        }
        $this->fail('the provoked failure must be rejected');
    }

    private function reasonOf(callable $call): ?string
    {
        try {
            $call();
        } catch (LegalArchiveException $e) {
            return $e->reason;
        }

        return null;
    }

    /** @param class-string<\Throwable> $class */
    private function assertThrows(string $class, callable $call, string $label = ''): void
    {
        try {
            $call();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($class, $e, $label);

            return;
        }
        $this->fail("$label: expected $class");
    }

    private function source(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/app/Services/Legal/LegalCurrentConsent.php');
    }

    private function base(): string
    {
        if ($this->base === null) {
            $this->base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'avilona-b1br-' . bin2hex(random_bytes(8));
            $this->assertTrue(mkdir($this->base, 0700));
        }

        return $this->base;
    }

    private function newRoot(): string
    {
        $root = $this->base() . DIRECTORY_SEPARATOR . 'archive-' . ++$this->counter;
        $this->assertTrue(mkdir($root, 0700));

        return $root;
    }

    private function put(string $path, string $bytes): void
    {
        $directory = dirname($path);
        if (! is_dir($directory)) {
            $this->assertTrue(mkdir($directory, 0700, true));
        }
        $this->assertSame(strlen($bytes), file_put_contents($path, $bytes));
    }

    /**
     * Writes registry.json and the consent fragments, and returns the root and the independent pin.
     *
     * @param array<int, ?string> $disk consent version number => bytes on disk (null: absent); default fragment($n)
     * @return array{0: string, 1: string}
     */
    private function install(array $data, array $disk = [], ?string $at = null): array
    {
        $root = $at ?? $this->newRoot();
        if ($at !== null) {
            $this->assertTrue(mkdir($at, 0700, true));
        }
        $raw = self::encode($data);
        $this->put($root . '/registry.json', $raw);
        foreach ($data['documents'][self::CONSENT]['versions'] as $i => $version) {
            $bytes = array_key_exists($i + 1, $disk) ? $disk[$i + 1] : self::fragment($i + 1);
            if ($bytes !== null) {
                $this->put($root . '/' . $version['path'], $bytes);
            }
        }

        return [$root, hash('sha256', $raw)];
    }

    private function requireWindows(string $reason): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped($reason);
        }
    }

    private function tryLink(string $target, string $link): bool
    {
        if (@symlink($target, $link)) {
            $this->links[] = $link;

            return true;
        }

        return false;
    }

    private function junction(string $link, string $target): void
    {
        $link = str_replace('/', '\\', $link);
        $target = str_replace('/', '\\', $target);
        // mklink is a cmd built-in: the array form would quote it, so the command line is built here. Both paths
        // are task-owned temporary paths; anything that needs quoting or expansion is refused.
        $this->assertSame(0, preg_match('~["%^&|<>!]~', $link . $target));
        $process = proc_open('cmd /c mklink /J "' . $link . '" "' . $target . '"', [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($process)) {
            $this->markTestSkipped('mklink could not be started');
        }
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        if ($code !== 0 || ! file_exists($link)) {
            $this->markTestSkipped('mklink /J failed (exit ' . $code . '): the junction scenario was NOT exercised');
        }
        $this->links[] = $link;
    }

    /** Removes a directory tree this test created. Links were removed beforehand and are never followed. */
    private static function removeTree(string $path): void
    {
        if (is_link($path) || (! is_dir($path))) {
            if (is_file($path) || is_link($path)) {
                @unlink($path);
            }

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path . DIRECTORY_SEPARATOR . $entry);
            }
        }
        @rmdir($path);
    }

    // ------------------------------------------------------------------------------------- fixtures

    private static function encode(array $data): string
    {
        return json_encode($data, self::FLAGS) . "\n";
    }

    /** The canonical synthetic consent fragment of version number $n (links the policy placeholder POLICY). */
    private static function fragment(int $n): string
    {
        return "<h1>Synthetic consent title $n</h1>\n"
            . "<p>Synthetic paragraph with 'single' and \"double\" quotes, «guillemets» — a dash.</p>\n"
            . "<h2>1. Synthetic section</h2>\n"
            . '<p>Read the <a href="%%LEGAL_LINK:POLICY%%" target="_blank" rel="noopener">synthetic policy ' . $n . "</a>.</p>\n";
    }

    /** Six documents, one synthetic rev-0001 each, all activated on the first day. */
    private static function data(): array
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

    /** Appends policy rev-0002 and consent rev-0002 (linking it), both activated on the update day. */
    private static function second(array $data): array
    {
        $data['documents'][self::POLICY]['versions'][] = self::version('personal-data-policy', 2);
        $data['documents'][self::POLICY]['activations'][] = self::activation(2, 'SYN-ACT-POLICY-2', self::UPDATE_DAY);
        $data['documents'][self::CONSENT]['versions'][] = self::version('inquiry-consent-text', 2);
        $data['documents'][self::CONSENT]['activations'][] = self::activation(2, 'SYN-ACT-CONSENT-2', self::UPDATE_DAY);

        return $data;
    }

    /** Forward activations returning the policy and the consent to rev-0001. */
    private static function reactivateFirst(array $data): array
    {
        $data['documents'][self::POLICY]['activations'][] = self::activation(1, 'SYN-ACT-POLICY-BACK', self::UPDATE_DAY);
        $data['documents'][self::CONSENT]['activations'][] = self::activation(1, 'SYN-ACT-CONSENT-BACK', self::UPDATE_DAY);

        return $data;
    }

    /** Records other fragment bytes (hash and size) for consent version $n. */
    private static function withFragment(array $data, int $n, string $bytes): array
    {
        $record = &$data['documents'][self::CONSENT]['versions'][$n - 1];
        $record['sha256'] = hash('sha256', $bytes);
        $record['bytes'] = strlen($bytes);
        unset($record);

        return $data;
    }

    private static function version(string $key, int $n): array
    {
        $id = sprintf('rev-%04d', $n);
        $page = $key === 'inquiry-consent-text';
        $bytes = $page ? self::fragment($n) : "synthetic $key $id";

        return [
            'version_id' => $id,
            'locked' => true,
            'approval_reference' => "SYN-APR-$n",
            'content_type' => $page ? LegalRegistry::CONTENT_HTML : LegalRegistry::CONTENT_PDF,
            'path' => "versions/$key/$id/" . ($page ? 'fragment.html' : 'document.pdf'),
            'sha256' => hash('sha256', $bytes),
            'bytes' => $page ? strlen($bytes) : 1200,
            'links' => $page ? [['placeholder' => 'POLICY', 'document_key' => 'personal-data-policy', 'version_id' => $id]] : [],
        ];
    }

    private static function activation(int $n, string $reference, string $date): array
    {
        return ['version_id' => sprintf('rev-%04d', $n), 'reference' => $reference, 'effective_from' => $date];
    }
}
