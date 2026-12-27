<?php

namespace Tests\Feature;

use App\Services\Legal\LegalArchiveException;
use App\Services\Legal\LegalConsentPageResponse;
use App\Services\Legal\LegalCurrentConsent;
use App\Services\Legal\LegalRegistry;
use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Illuminate\View\ViewException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

/**
 * NOV-PUBLIC-LEGAL-01 S1B-RT-PREP-01: the unwired verified consent page response. The real component, the real
 * loader and real Blade rendering run inside the test application, behind a route that exists only in the test
 * process. Every archive is synthetic and lives in a unique temporary directory outside the repository.
 */
class LegalConsentPageResponseTest extends TestCase
{
    private const FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
    private const TEST_URI = '/__test__/verified-consent';
    private const NOW = '2027-03-10T12:00:00+03:00';
    private const ASSET_ROOT = 'https://legal.example.invalid/site';
    private const POLICY_PATH = 'documents/Policy_regarding_the_protection_and_processing_of_personal_data.pdf';
    private const CONSENT = 0;
    private const POLICY = 1;
    private const UA = 5;
    private const COMPONENT = 'app/Services/Legal/LegalConsentPageResponse.php';
    private const ORIGINAL_VIEW = 'legal.personal-data-consent';
    private const VERSIONED_VIEW = 'legal.personal-data-consent-versioned';
    private const UNAVAILABLE_VIEW = 'legal.personal-data-consent-unavailable';
    private const HEADING = 'Документ временно недоступен';
    private const BODY = 'В настоящий момент не удалось загрузить документ. Пожалуйста, попробуйте открыть страницу позднее.';
    private const ASSETS = [
        'personal-data-policy' => self::POLICY_PATH,
        'separate-services-terms' => 'documents/Public_offer_for_ticket_sales_and_hotel_bookings.pdf',
        'tour-product-terms' => 'documents/Public_offer_to_conclude_an_agreement_on_the_sale_of_a_tourism_product.pdf',
        'travel-memo-general' => 'documents/Reminder_for_those_traveling_abroad_general.pdf',
        'user-agreement' => 'documents/User_Agreement.pdf',
    ];

    private ?string $base = null;
    private int $counter = 0;
    /** @var list<array{0: string, 1: string, 2: array<mixed>}> every record any code logged: level, message, context */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Records are observed through the event; nothing is written to the log files.
        config(['logging.default' => 'null']);
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logged[] = [$event->level, $event->message, $event->context];
        });
    }

    protected function tearDown(): void
    {
        if ($this->base !== null) {
            self::removeTree($this->base);
            $this->base = null;
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------------------------- A. verified page

    public function test_a_verified_consent_is_served_in_the_public_layout_as_the_only_legal_text(): void
    {
        [$root, $pin] = $this->install(self::data());

        $response = $this->page($root, $pin);

        $this->assertVerified($response, 1);
        $response->assertSee('class="e2-header"', false);
        $response->assertSee('class="e2-footer"', false);
        $response->assertDontSee('Я свободно, своей волей', false);
        $response->assertDontSee('Политикой в отношении защиты', false);
        $this->assertSame([], $this->logged);
    }

    public function test_the_public_only_profile_serves_the_same_verified_text(): void
    {
        [$root, $pin] = $this->install(self::data());
        config(['release.public_only' => false]);
        $this->page($root, $pin)->assertSee('bi-box-arrow-in-right', false);

        config(['release.public_only' => true]);
        $response = $this->page($root, $pin);

        $this->assertVerified($response, 1);
        $response->assertDontSee('bi-box-arrow-in-right', false);
    }

    public function test_legal_links_follow_the_explicit_asset_root_and_never_the_request_host(): void
    {
        [$root, $pin] = $this->install(self::data());

        foreach ([self::ASSET_ROOT, '', '/base'] as $assetRoot) {
            $response = $this->page($root, $pin, $assetRoot, 'http://evil.invalid');

            $response->assertOk();
            // The spoofed host did reach the application: the shared layout's navigation follows it.
            $response->assertSee('http://evil.invalid', false);
            $links = $this->xpath($response)->query('//div[contains(@class, "e2-legal-prose")]//a');
            $this->assertSame(1, $links->length);
            $this->assertSame($assetRoot . '/' . self::POLICY_PATH, $links->item(0)->getAttribute('href'));
            $this->assertStringNotContainsString('evil.invalid/documents', (string) $response->getContent());
            $this->assertStringNotContainsString('evil.invalid/' . self::POLICY_PATH, (string) $response->getContent());
        }
    }

    // ------------------------------------------------------------------------------------- B. current version

    public function test_each_request_shows_its_own_verified_version_and_nothing_is_reused(): void
    {
        [$root, $firstPin] = $this->install(self::data());
        $this->assertVerified($this->page($root, $firstPin), 1);

        [, $secondPin] = $this->install(self::second(self::data()), at: $root);
        $second = $this->page($root, $secondPin);
        $this->assertVerified($second, 2);
        $second->assertDontSee('Synthetic paragraph 1', false);

        // The superseded pin no longer matches: no previously served result is used instead.
        $this->assertUnavailable($this->page($root, $firstPin), [$root, $firstPin, $secondPin]);
    }

    // ------------------------------------------------------------------------------------- C. rejected consent

    /** @return array<string, array{0: string, 1: string}> case => [case, expected loader reason] */
    public static function rejectedCases(): array
    {
        $cases = [];
        foreach ([
            'missing registry' => 'loader_registry_unreadable',
            'unreadable registry' => 'loader_registry_unreadable',
            'missing pin' => 'loader_argument',
            'malformed pin' => 'loader_argument',
            'wrong pin' => 'loader_registry_pin',
            'malformed registry' => 'registry_json',
            'prepared registry' => 'registry_activation',
            'future activation' => 'loader_future_activation',
            'missing fragment' => 'loader_fragment_unreadable',
            'tampered fragment' => 'loader_fragment_mismatch',
            'unsafe asset root' => 'loader_argument',
        ] as $case => $reason) {
            $cases[$case] = [$case, $reason];
        }

        return $cases;
    }

    #[DataProvider('rejectedCases')]
    public function test_a_rejected_consent_gives_the_generic_503_even_right_after_a_success(
        string $case,
        string $reason,
    ): void {
        config(['app.debug' => true]);
        [$root, $pin] = $this->install(self::data());
        $this->assertVerified($this->page($root, $pin), 1);
        $this->assertSame([], $this->logged);

        $assetRoot = self::ASSET_ROOT;
        $registry = $root . '/registry.json';
        $fragment = $root . '/versions/inquiry-consent-text/rev-0001/fragment.html';
        switch ($case) {
            case 'missing registry':
                unlink($registry);
                break;
            case 'unreadable registry':
                unlink($registry);
                mkdir($registry);
                break;
            case 'missing pin':
                $pin = '';
                break;
            case 'malformed pin':
                $pin = strtoupper($pin);
                break;
            case 'wrong pin':
                $pin = str_repeat('0', 64);
                break;
            case 'malformed registry':
                $this->writeFile($registry, "not json\n");
                $pin = hash('sha256', "not json\n");
                break;
            case 'prepared registry':
                $data = self::data();
                foreach (array_keys($data['documents']) as $i) {
                    $data['documents'][$i]['activations'] = [];
                }
                [, $pin] = $this->install($data, at: $root);
                break;
            case 'future activation':
                $data = self::data();
                $data['documents'][self::UA]['activations'][0]['effective_from'] = '2027-03-11';
                [, $pin] = $this->install($data, at: $root);
                break;
            case 'missing fragment':
                unlink($fragment);
                break;
            case 'tampered fragment':
                $this->writeFile($fragment, str_replace('Synthetic', 'Tampered', self::fragment(1)));
                break;
            case 'unsafe asset root':
                $assetRoot = 'javascript:alert(1)';
                break;
            default:
                $this->fail("unknown case $case");
        }

        try {
            LegalCurrentConsent::load($root, $assetRoot, new DateTimeImmutable(self::NOW), $pin);
            $this->fail('the fixture must be rejected by the loader');
        } catch (LegalArchiveException $e) {
            $this->assertSame($reason, $e->reason, 'the case exercises what its name says');
        }

        $response = $this->page($root, $pin, $assetRoot);

        $this->assertUnavailable($response, [$root, $pin, 'javascript:']);
        $this->assertSame(
            [['error', 'legal_consent_page_unavailable', ['exception_class' => LegalArchiveException::class]]],
            $this->logged,
            'one record holding the class marker and nothing else'
        );
    }

    // ------------------------------------------------------------------------------------- D. failure resilience

    public function test_a_failure_late_in_the_success_view_leaves_no_partial_page(): void
    {
        config(['app.debug' => true]);
        [$root, $pin] = $this->install(self::data());
        $secret = 'SECRET-RENDER-' . bin2hex(random_bytes(4));
        $legalSectionWasRendered = false;
        // The layout includes this partial after the legal section has been rendered and part of the page written.
        // The section holds the slot marker of the first legal block: the text itself is filled in only afterwards.
        View::composer('includes.cookie-consent', function () use ($secret, &$legalSectionWasRendered): void {
            $content = (string) (app('view')->getSections()['content'] ?? '');
            $legalSectionWasRendered = preg_match('~<p>V[0-9a-f]{32}N1Z</p>~', $content) === 1;
            throw new \RuntimeException($secret);
        });
        $level = ob_get_level();

        $response = $this->page($root, $pin);

        $this->assertTrue($legalSectionWasRendered, 'the failure happened with the legal section already buffered');
        $this->assertUnavailable($response, [$root, $pin, $secret, 'cookie-consent', 'e2-header', 'e2-prose']);
        $this->assertSame($level, ob_get_level(), 'no output buffer is left open');
        $this->assertSame(
            [['error', 'legal_consent_page_unavailable', ['exception_class' => ViewException::class]]],
            $this->logged
        );
    }

    public function test_a_failing_logger_does_not_change_the_outcome_or_leak(): void
    {
        config(['app.debug' => true]);
        [$root] = $this->install(self::data());
        $logger = new class extends AbstractLogger {
            public int $calls = 0;

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->calls++;
                throw new \RuntimeException('SECRET-LOGGER');
            }
        };
        $this->app->instance(LoggerInterface::class, $logger);
        $wrong = str_repeat('0', 64);

        $response = $this->page($root, $wrong);

        $this->assertSame(1, $logger->calls);
        $this->assertUnavailable($response, [$root, $wrong, 'SECRET-LOGGER']);
    }

    public function test_a_failing_unavailable_view_falls_back_to_the_constant_503_page(): void
    {
        config(['app.debug' => true]);
        [$root, $pin] = $this->install(self::data());
        View::composer(self::UNAVAILABLE_VIEW, static function (): void {
            throw new \RuntimeException('SECRET-ERROR-VIEW');
        });
        $constant = (new \ReflectionClassConstant(LegalConsentPageResponse::class, 'LAST_RESORT'))->getValue();
        $wrong = str_repeat('0', 64);

        $response = $this->page($root, $wrong);

        $this->assertUnavailable($response, [$root, $wrong, 'SECRET-ERROR-VIEW']);
        $this->assertSame($constant, $response->getContent());
        $this->assertSame([
            ['error', 'legal_consent_page_unavailable', ['exception_class' => LegalArchiveException::class]],
            ['error', 'legal_consent_page_unavailable', ['exception_class' => \RuntimeException::class]],
        ], $this->logged);

        // Success view, unavailable view and logger all failing at once.
        View::composer('includes.cookie-consent', static function (): void {
            throw new \RuntimeException('SECRET-SUCCESS-VIEW');
        });
        $this->app->instance(LoggerInterface::class, new class extends AbstractLogger {
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                throw new \RuntimeException('SECRET-LOGGER');
            }
        });

        $response = $this->page($root, $pin);

        $this->assertUnavailable($response, [$root, $pin, 'SECRET-SUCCESS-VIEW', 'SECRET-ERROR-VIEW', 'SECRET-LOGGER']);
        $this->assertSame($constant, $response->getContent());
    }

    public function test_the_class_marker_of_an_anonymous_exception_carries_no_source_path(): void
    {
        [$root, $pin] = $this->install(self::data());
        $real = $this->app->make(ViewFactory::class);
        $failure = new class('SECRET-ANONYMOUS') extends \RuntimeException {
        };
        $views = Mockery::mock(ViewFactory::class);
        $views->shouldReceive('make')->twice()->andReturnUsing(
            static function (string $view, array $data = []) use ($real, $failure) {
                if ($view === self::VERSIONED_VIEW) {
                    throw $failure;
                }

                return $real->make($view, $data);
            }
        );
        $component = new LegalConsentPageResponse($views, $this->app->make(LoggerInterface::class));

        $response = TestResponse::fromBaseResponse(
            $component->respond($root, self::ASSET_ROOT, new DateTimeImmutable(self::NOW), $pin)
        );

        $this->assertUnavailable($response, [$root, $pin, 'SECRET-ANONYMOUS']);
        $this->assertStringContainsString("\0", $failure::class, '::class of an anonymous class would carry its path');
        $this->assertSame(
            [['error', 'legal_consent_page_unavailable', ['exception_class' => 'RuntimeException@anonymous']]],
            $this->logged
        );
    }

    public function test_the_versioned_view_refuses_an_element_outside_the_allowlist(): void
    {
        foreach (['script', 'h1', 'div', 'P'] as $tag) {
            try {
                view(self::VERSIONED_VIEW, [
                    'consentTitle' => 'Synthetic title',
                    'consentBlocks' => [['tag' => 'p', 'html' => 'kept'], ['tag' => $tag, 'html' => 'refused']],
                ])->render();
                $this->fail("the element $tag must be refused, not skipped");
            } catch (ViewException $e) {
                $this->assertInstanceOf(\UnexpectedValueException::class, $e->getPrevious(), $tag);
            }
        }
    }

    // ------------------------------------------------------------------------------------- E. unwired

    public function test_the_component_delegates_to_the_loader_and_discovers_no_trust_input(): void
    {
        $source = (string) file_get_contents(base_path(self::COMPONENT));
        $code = (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $source);

        $this->assertStringContainsString(
            'LegalCurrentConsent::load($archiveRoot, $assetRoot, $now, $registrySha256Pin)',
            $code
        );
        $this->assertSame(0, preg_match(
            '/\b(?:request|config|env|getenv|app|resolve|asset|url|now|time|date|file_get_contents|fopen|hash_file)\s*\('
            . '|\$_[A-Z]+|new\s+DateTime|\b(?:Carbon|Facades|Cache::)/',
            $code,
            $found
        ), $found[0] ?? '');

        $class = new \ReflectionClass(LegalConsentPageResponse::class);
        $this->assertTrue($class->isFinal());
        $respond = $class->getMethod('respond');
        $this->assertSame(4, $respond->getNumberOfRequiredParameters());
        $this->assertSame(
            ['archiveRoot', 'assetRoot', 'now', 'registrySha256Pin'],
            array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $respond->getParameters())
        );
    }

    public function test_no_production_file_references_the_component_or_its_views(): void
    {
        $root = base_path();
        $needles = ['LegalConsentPageResponse', 'personal-data-consent-versioned', 'personal-data-consent-unavailable'];
        $matches = array_fill_keys($needles, []);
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
                $contents = (string) file_get_contents($file->getPathname());
                foreach ($needles as $needle) {
                    if (str_contains($contents, $needle)) {
                        $matches[$needle][] = $relative;
                    }
                }
            }
        }
        $index = (string) file_get_contents("$root/public/index.php");

        foreach ($needles as $needle) {
            // Only the component itself names them; finding it also shows that the scan does see matches.
            $this->assertSame([self::COMPONENT], $matches[$needle], $needle);
            $this->assertStringNotContainsString($needle, $index);
        }
    }

    public function test_no_route_uses_the_component_and_the_consent_route_keeps_its_original_view(): void
    {
        $routes = Route::getRoutes()->getRoutes();
        $this->assertNotEmpty($routes);
        foreach ($routes as $route) {
            $this->assertStringNotContainsString('LegalConsentPageResponse', $route->getActionName(), $route->uri());
            $this->assertNotContains($route->defaults['view'] ?? null, [self::VERSIONED_VIEW, self::UNAVAILABLE_VIEW], $route->uri());
        }
        $consent = Route::getRoutes()->getByName('personal_data_consent.info');
        $this->assertSame('personal-data-consent', $consent->uri());
        $this->assertSame(self::ORIGINAL_VIEW, $consent->defaults['view']);
        $resolved = 0;
        $this->app->resolving(LegalConsentPageResponse::class, static function () use (&$resolved): void {
            $resolved++;
        });

        $response = $this->get(route('personal_data_consent.info'));

        $response->assertOk();
        $response->assertViewIs(self::ORIGINAL_VIEW);
        $response->assertSee('Я свободно, своей волей', false);
        $response->assertSee(asset('/' . self::POLICY_PATH), false);
        $this->assertSame(0, $resolved);
        $this->assertSame([], $this->logged);
    }

    // ------------------------------------------------------------------------------------- F. cleanup

    public function test_synthetic_fixtures_live_outside_the_repository_and_are_removed(): void
    {
        [$root] = $this->install(self::data());
        $base = $this->base();
        $repository = str_replace('\\', '/', (string) realpath(base_path()));

        $this->assertStringStartsNotWith($repository . '/', str_replace('\\', '/', (string) realpath($root)));
        $this->assertFileExists($root . '/registry.json');

        self::removeTree($base);
        $this->base = null;

        clearstatcache();
        $this->assertDirectoryDoesNotExist($base);
    }

    // ------------------------------------------------------------------------------------- G. exact presentation

    /**
     * Literal text that Laravel's section processing rewrites or removes, its near neighbours, and text shaped
     * like a slot marker of the component. All of it is ordinary text for the legal fragment grammar.
     *
     * @return array<string, array{0: string}>
     */
    public static function sectionControlSequences(): array
    {
        return [
            'parent directive' => ['@parent'],
            'escaped parent' => ['@@parent'],
            'double escaped parent' => ['@@@parent'],
            'parent holder' => ['--parent--holder--'],
            'adjacent sequences' => ['@@@@parent--parent--holder--parent--holder--@@parent'],
            'content placeholder of this process' => ['{content placeholder}'],
            'title placeholder of this process' => ['{title placeholder}'],
            'text shaped like a slot marker' => ['V00000000000000000000000000000000N0Z'],
        ];
    }

    #[DataProvider('sectionControlSequences')]
    public function test_section_control_sequences_in_verified_text_are_shown_exactly(string $sequence): void
    {
        // The placeholders are salted per process, so they can only be produced here.
        $sequence = match ($sequence) {
            '{content placeholder}' => \Illuminate\View\Factory::parentPlaceholder('content'),
            '{title placeholder}' => \Illuminate\View\Factory::parentPlaceholder('title'),
            default => $sequence,
        };
        $title = "Title $sequence end";
        $blocks = [
            ['p', "Paragraph $sequence end."],
            ['h2', "Heading $sequence end"],
            ['p', "Read link $sequence end after $sequence."],
        ];
        [$root, $pin] = $this->installConsent(
            "<h1>$title</h1>\n<p>{$blocks[0][1]}</p>\n<h2>{$blocks[1][1]}</h2>\n"
            . '<p>Read <a href="%%LEGAL_LINK:POLICY%%" target="_blank" rel="noopener">link ' . $sequence
            . " end</a> after $sequence.</p>\n"
        );
        $href = self::ASSET_ROOT . '/' . self::POLICY_PATH;

        // The loader accepts the fixture and returns the text unchanged: anything lost later is lost in presentation.
        $consent = LegalCurrentConsent::load($root, self::ASSET_ROOT, new DateTimeImmutable(self::NOW), $pin);
        $this->assertSame($title, $consent->title());
        $this->assertSame([
            ['tag' => 'p', 'html' => $blocks[0][1]],
            ['tag' => 'h2', 'html' => $blocks[1][1]],
            ['tag' => 'p', 'html' => 'Read <a href="' . $href . '" target="_blank" rel="noopener">link ' . $sequence
                . " end</a> after $sequence."],
        ], $consent->blocks());

        $response = $this->page($root, $pin);

        $response->assertOk();
        $html = (string) $response->getContent();
        $xpath = $this->xpath($response);
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertSame($title, $xpath->query('//h1')->item(0)->textContent);
        $this->assertSame($title, $xpath->query('//nav[contains(@class, "e2-breadcrumb")]//*[@aria-current="page"]')->item(0)->textContent);
        $this->assertSame("$title | avilona.ru", $xpath->query('//title')->item(0)->textContent);
        foreach (['//meta[@property="og:title"]', '//meta[@name="twitter:title"]'] as $meta) {
            $this->assertSame("$title | avilona.ru", $xpath->query($meta)->item(0)->getAttribute('content'), $meta);
        }

        $shown = [];
        foreach ($xpath->query('//div[contains(@class, "e2-legal-prose")]/*') as $element) {
            $shown[] = [$element->nodeName, $element->textContent];
        }
        $this->assertSame($blocks, $shown);

        $links = $xpath->query('//div[contains(@class, "e2-legal-prose")]//a');
        $this->assertSame(1, $links->length);
        $this->assertSame("link $sequence end", $links->item(0)->textContent);
        $this->assertSame($href, $links->item(0)->getAttribute('href'));
        $this->assertSame('_blank', $links->item(0)->getAttribute('target'));
        $this->assertSame('noopener', $links->item(0)->getAttribute('rel'));

        // No slot marker is left; only the text's own look-alike may match.
        preg_match_all('/V[0-9a-f]{32}N[0-9]+Z/', $html, $markers);
        $this->assertSame([], array_values(array_diff($markers[0], [$sequence])));
    }

    public function test_a_section_control_sequence_in_the_asset_root_does_not_change_the_legal_link(): void
    {
        [$root, $pin] = $this->install(self::data());
        $assetRoot = self::ASSET_ROOT . '/--parent--holder--';

        $response = $this->page($root, $pin, $assetRoot);

        $response->assertOk();
        $links = $this->xpath($response)->query('//div[contains(@class, "e2-legal-prose")]//a');
        $this->assertSame(1, $links->length);
        $this->assertSame($assetRoot . '/' . self::POLICY_PATH, $links->item(0)->getAttribute('href'));
    }

    public function test_a_page_with_an_altered_slot_marker_is_not_served(): void
    {
        [$root, $pin] = $this->install(self::data());
        $real = $this->app->make(ViewFactory::class);
        $views = Mockery::mock(ViewFactory::class);
        $views->shouldReceive('make')->twice()->andReturnUsing(
            static function (string $view, array $data = []) use ($real) {
                if ($view !== self::VERSIONED_VIEW) {
                    return $real->make($view, $data);
                }
                // A layout that changed the letter case of what passes through it: no marker can be filled.
                $altered = Mockery::mock(\Illuminate\Contracts\View\View::class);
                $altered->shouldReceive('render')->andReturn(strtoupper($real->make($view, $data)->render()));

                return $altered;
            }
        );
        $component = new LegalConsentPageResponse($views, $this->app->make(LoggerInterface::class));

        $response = TestResponse::fromBaseResponse(
            $component->respond($root, self::ASSET_ROOT, new DateTimeImmutable(self::NOW), $pin)
        );

        $this->assertUnavailable($response, [$root, $pin]);
        $this->assertSame(
            [['error', 'legal_consent_page_unavailable', ['exception_class' => \UnexpectedValueException::class]]],
            $this->logged
        );
    }

    // ------------------------------------------------------------------------------------- H. slot completeness

    public function test_the_rendered_layout_holds_the_title_slot_five_times_and_each_body_slot_once(): void
    {
        [$root, $pin] = $this->install(self::data());

        foreach ([false, true] as $publicOnly) {
            config(['release.public_only' => $publicOnly]);
            $rendered = '';
            $this->respondWithAlteredRender($root, $pin, static function (string $html) use (&$rendered): string {
                return $rendered = $html;
            })->assertOk();

            $this->assertSame(1, preg_match('/V[0-9a-f]{32}N0Z/', $rendered, $found));
            $title = $found[0];
            $this->assertSame(5, substr_count($rendered, $title));
            $xpath = $this->xpath(TestResponse::fromBaseResponse(new \Illuminate\Http\Response($rendered)));
            $this->assertSame($title, $xpath->query('//h1')->item(0)->textContent);
            $this->assertSame($title, $xpath->query('//nav[contains(@class, "e2-breadcrumb")]//*[@aria-current="page"]')->item(0)->textContent);
            $this->assertSame("$title | avilona.ru", $xpath->query('//title')->item(0)->textContent);
            foreach (['//meta[@property="og:title"]', '//meta[@name="twitter:title"]'] as $meta) {
                $this->assertSame("$title | avilona.ru", $xpath->query($meta)->item(0)->getAttribute('content'), $meta);
            }
            preg_match_all('/V[0-9a-f]{32}N([1-9][0-9]*)Z/', $rendered, $body);
            $this->assertSame(['1', '2', '3', '4', '5'], $body[1]);
        }
    }

    /** @return array<string, array{0: string}> */
    public static function inconsistentSlotCases(): array
    {
        $cases = [];
        foreach ([
            'removed body slot', 'truncated body slot', 'duplicated body slot',
            'missing title occurrence', 'extra title occurrence', 'extra truncated copy',
        ] as $case) {
            $cases[$case] = [$case];
        }

        return $cases;
    }

    #[DataProvider('inconsistentSlotCases')]
    public function test_a_page_with_inconsistent_slots_is_not_served(string $case): void
    {
        config(['app.debug' => true]);
        [$root, $pin] = $this->install(self::data());

        $response = $this->respondWithAlteredRender($root, $pin, function (string $html) use ($case): string {
            $this->assertSame(1, preg_match('/V[0-9a-f]{32}N0Z/', $html, $title));
            $this->assertSame(1, preg_match('/V[0-9a-f]{32}N1Z/', $html, $body));
            $altered = match ($case) {
                'removed body slot' => str_replace($body[0], '', $html),
                'truncated body slot' => str_replace($body[0], substr($body[0], 0, 20), $html),
                'duplicated body slot' => str_replace($body[0], $body[0] . $body[0], $html),
                'missing title occurrence' => (string) preg_replace('/' . $title[0] . '/', '', $html, 1),
                'extra title occurrence' => str_replace('</body>', $title[0] . '</body>', $html),
                'extra truncated copy' => str_replace('</body>', substr($title[0], 0, 20) . '</body>', $html),
            };
            $this->assertNotSame($html, $altered, 'the case altered the real rendered view');

            return $altered;
        });

        $this->assertUnavailable($response, [$root, $pin]);
        $this->assertDoesNotMatchRegularExpression('/V[0-9a-f]{16}/i', (string) $response->getContent());
        $this->assertSame(
            [['error', 'legal_consent_page_unavailable', ['exception_class' => \UnexpectedValueException::class]]],
            $this->logged
        );
    }

    // ------------------------------------------------------------------------------------- helpers

    /** Runs the component with the real loader and views, passing the rendered consent view through $alter. */
    private function respondWithAlteredRender(string $root, string $pin, \Closure $alter): TestResponse
    {
        $real = $this->app->make(ViewFactory::class);
        $views = Mockery::mock(ViewFactory::class);
        $views->shouldReceive('make')->andReturnUsing(
            static function (string $view, array $data = []) use ($real, $alter) {
                if ($view !== self::VERSIONED_VIEW) {
                    return $real->make($view, $data);
                }
                $altered = Mockery::mock(\Illuminate\Contracts\View\View::class);
                $altered->shouldReceive('render')->andReturn($alter($real->make($view, $data)->render()));

                return $altered;
            }
        );
        $component = new LegalConsentPageResponse($views, $this->app->make(LoggerInterface::class));

        return TestResponse::fromBaseResponse(
            $component->respond($root, self::ASSET_ROOT, new DateTimeImmutable(self::NOW), $pin)
        );
    }

    /**
     * Installs the synthetic archive with exactly these consent fragment bytes, registered and pinned.
     *
     * @return array{0: string, 1: string} root and independent pin
     */
    private function installConsent(string $fragment): array
    {
        $data = self::data();
        $data['documents'][self::CONSENT]['versions'][0]['sha256'] = hash('sha256', $fragment);
        $data['documents'][self::CONSENT]['versions'][0]['bytes'] = strlen($fragment);
        [$root, $pin] = $this->install($data);
        $this->writeFile($root . '/' . $data['documents'][self::CONSENT]['versions'][0]['path'], $fragment);

        return [$root, $pin];
    }

    /** Serves the component through the real HTTP kernel on a route that exists only in this test process. */
    private function page(
        string $root,
        string $pin,
        string $assetRoot = self::ASSET_ROOT,
        string $host = 'http://localhost',
    ): TestResponse {
        Route::middleware('web')->get(self::TEST_URI, static fn () => app(LegalConsentPageResponse::class)
            ->respond($root, $assetRoot, new DateTimeImmutable(self::NOW), $pin));

        return $this->get($host . self::TEST_URI);
    }

    private function assertVerified(TestResponse $response, int $n): void
    {
        $response->assertOk();
        $this->assertSame('text/html; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertFalse($response->headers->hasCacheControlDirective('public'));

        $html = (string) $response->getContent();
        $xpath = $this->xpath($response);
        $title = "Synthetic «consent» $n \"title\" 'one'";
        $escaped = "Synthetic «consent» $n &quot;title&quot; &#039;one&#039;";

        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertSame($title, $xpath->query('//h1')->item(0)->textContent);
        $this->assertStringContainsString(">$escaped</h1>", $html);
        $this->assertStringContainsString("<title>$escaped | avilona.ru</title>", $html);
        $this->assertStringContainsString('<meta property="og:title" content="' . $escaped . ' | avilona.ru">', $html);
        foreach (['&amp;quot;', '&amp;#039;', '&amp;amp;'] as $doubled) {
            $this->assertStringNotContainsString($doubled, $html);
        }

        $crumbs = [];
        foreach ($xpath->query('//nav[contains(@class, "e2-breadcrumb")]//li') as $item) {
            $crumbs[] = trim($item->textContent);
        }
        $this->assertSame(['Главная', $title], $crumbs);
        $this->assertSame($title, $xpath->query('//nav[contains(@class, "e2-breadcrumb")]//*[@aria-current="page"]')->item(0)->textContent);

        $blocks = [];
        foreach ($xpath->query('//div[contains(@class, "e2-legal-prose")]/*') as $element) {
            $blocks[] = [$element->nodeName, $element->textContent];
        }
        $this->assertSame([
            ['p', "Synthetic paragraph $n with {{ 7*7 }}, @php and 'single' \"double\" quotes."],
            ['h2', "1. Synthetic section $n"],
            ['p', "Read the synthetic \"policy\" $n."],
            ['h2', "2. Closing section $n"],
            ['p', "Last synthetic paragraph $n,\nwith a soft line break."],
        ], $blocks);

        $links = $xpath->query('//div[contains(@class, "e2-legal-prose")]//a');
        $this->assertSame(1, $links->length);
        $this->assertSame(self::ASSET_ROOT . '/' . self::POLICY_PATH, $links->item(0)->getAttribute('href'));
        $this->assertSame('_blank', $links->item(0)->getAttribute('target'));
        $this->assertSame('noopener', $links->item(0)->getAttribute('rel'));
    }

    /** @param list<string> $hidden values that must not appear anywhere in the response */
    private function assertUnavailable(TestResponse $response, array $hidden = []): void
    {
        $response->assertStatus(503);
        $this->assertSame('text/html; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertFalse($response->headers->hasCacheControlDirective('public'));
        $this->assertFalse($response->headers->has('Retry-After'), 'no invented retry interval');

        $html = (string) $response->getContent();
        $xpath = $this->xpath($response);
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertSame(self::HEADING, $xpath->query('//h1')->item(0)->textContent);
        $this->assertSame(1, $xpath->query('//body//p')->length);
        $this->assertSame(self::BODY, $xpath->query('//body//p')->item(0)->textContent);

        foreach ($hidden as $value) {
            if ($value === '') {
                continue;
            }
            $this->assertStringNotContainsStringIgnoringCase($value, $html);
            $this->assertStringNotContainsStringIgnoringCase(str_replace('\\', '/', $value), $html);
        }
        foreach ([
            'Synthetic', 'Tampered', 'rev-00', 'loader_', 'registry_', 'fragment_', 'Exception', 'legal archive',
            'Stack trace', 'avilona-s1brt-', '<script', '<link', 'src=', 'href=', 'http://', 'https://',
        ] as $marker) {
            $this->assertStringNotContainsStringIgnoringCase($marker, $html, $marker);
        }
    }

    private function xpath(TestResponse $response): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $response->getContent());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    private function base(): string
    {
        if ($this->base === null) {
            $this->base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'avilona-s1brt-' . bin2hex(random_bytes(8));
            $this->assertTrue(mkdir($this->base, 0700));
        }

        return $this->base;
    }

    private function writeFile(string $path, string $bytes): void
    {
        $directory = dirname($path);
        if (! is_dir($directory)) {
            $this->assertTrue(mkdir($directory, 0700, true));
        }
        $this->assertSame(strlen($bytes), file_put_contents($path, $bytes));
    }

    /**
     * Writes registry.json and every consent fragment into a new root, or rewrites them in $at.
     *
     * @return array{0: string, 1: string} root and independent pin
     */
    private function install(array $data, ?string $at = null): array
    {
        $root = $at ?? $this->base() . DIRECTORY_SEPARATOR . 'archive-' . ++$this->counter;
        $raw = json_encode($data, self::FLAGS) . "\n";
        $this->writeFile($root . '/registry.json', $raw);
        foreach ($data['documents'][self::CONSENT]['versions'] as $i => $version) {
            $this->writeFile($root . '/' . $version['path'], self::fragment($i + 1));
        }

        return [$root, hash('sha256', $raw)];
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || ! is_dir($path)) {
            if (is_file($path) || is_link($path)) {
                unlink($path);
            }

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path . DIRECTORY_SEPARATOR . $entry);
            }
        }
        rmdir($path);
    }

    // ------------------------------------------------------------------------------------- fixtures

    private static function fragment(int $n): string
    {
        return "<h1>Synthetic «consent» $n \"title\" 'one'</h1>\n"
            . "<p>Synthetic paragraph $n with {{ 7*7 }}, @php and 'single' \"double\" quotes.</p>\n"
            . "<h2>1. Synthetic section $n</h2>\n"
            . '<p>Read the <a href="%%LEGAL_LINK:POLICY%%" target="_blank" rel="noopener">synthetic "policy" ' . $n . "</a>.</p>\n"
            . "<h2>2. Closing section $n</h2>\n"
            . "<p>Last synthetic paragraph $n,\nwith a soft line break.</p>\n";
    }

    /** Six documents, one synthetic rev-0001 each, all activated on the same day. */
    private static function data(): array
    {
        $documents = [[
            'key' => 'inquiry-consent-text',
            'surface' => ['type' => 'page', 'route_name' => 'personal_data_consent.info'],
            'versions' => [self::version('inquiry-consent-text', 1)],
            'activations' => [self::activation(1, 'SYN-ACT-CONSENT-1', '2027-01-15')],
            'restrictions' => [],
        ]];
        foreach (self::ASSETS as $key => $asset) {
            $documents[] = [
                'key' => $key,
                'surface' => ['type' => 'public-file', 'asset_path' => $asset, 'repository_path' => 'public/' . $asset],
                'versions' => [self::version($key, 1)],
                'activations' => [self::activation(1, "SYN-ACT-$key-1", '2027-01-15')],
                'restrictions' => [],
            ];
        }

        return ['format' => 1, 'hash_algorithm' => 'sha256', 'documents' => $documents];
    }

    /** Appends policy rev-0002 and consent rev-0002, which links it. */
    private static function second(array $data): array
    {
        $data['documents'][self::POLICY]['versions'][] = self::version('personal-data-policy', 2);
        $data['documents'][self::POLICY]['activations'][] = self::activation(2, 'SYN-ACT-POLICY-2', '2027-03-10');
        $data['documents'][self::CONSENT]['versions'][] = self::version('inquiry-consent-text', 2);
        $data['documents'][self::CONSENT]['activations'][] = self::activation(2, 'SYN-ACT-CONSENT-2', '2027-03-10');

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
