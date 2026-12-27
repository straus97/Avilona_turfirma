<?php

namespace App\Services\Legal;

use DateTimeInterface;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Http\Response;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

/**
 * NOV-PUBLIC-LEGAL-01 S1B-RT-PREP-01: prepares the HTTP response of the verified inquiry-consent page. It is NOT
 * wired: no route, controller, provider or command uses it, and the public consent page is still the original view.
 *
 * Inputs. The archive root, the asset root, the instant and the independent registry SHA-256 pin are explicit
 * trusted arguments, passed unchanged to LegalCurrentConsent::load(). This class derives none of them from a
 * request, header, host, environment, configuration, the archive or a clock, and provides no production values.
 * All verification and rendering of the legal text stays in the loader; there is no bypass or permissive mode.
 *
 * Success: a materialized 200 HTML response holding only the verified result. Both views are rendered to a string
 * inside this class, so an ordinary rendering failure cannot leave partial legal text or a success status.
 *
 * Exact text: section processing rewrites some literal strings ("@@parent" and "--parent--holder--" become
 * "@parent", a parent placeholder is removed), and legal text may hold them. So no legal text goes through the
 * view: the page is rendered around random slot markers, which are filled with the verified values afterwards.
 *
 * Failure: a generic 503 page with no legal text and no diagnostic detail. There is no stale, static or previous
 * version fallback and nothing is cached. The only thing logged is the class of the failure: no exception object,
 * message, reason code, trace, argument or request data. A failing logger is ignored; a failing unavailable view
 * is replaced by a constant page. Fatal errors that PHP cannot catch, and what other code adds to log records,
 * are outside what this class controls.
 */
final class LegalConsentPageResponse
{
    private const VIEW = 'legal.personal-data-consent-versioned';

    private const UNAVAILABLE_VIEW = 'legal.personal-data-consent-unavailable';

    private const LOG_MESSAGE = 'legal_consent_page_unavailable';

    private const HEADERS = [
        'Content-Type' => 'text/html; charset=UTF-8',
        'Cache-Control' => 'no-store',
    ];

    /** How often the layout shows the title: h1, breadcrumb, document title, og:title and twitter:title. */
    private const TITLE_SLOTS = 5;

    /** Used only when the unavailable view itself cannot be rendered. Constant: nothing is interpolated. */
    private const LAST_RESORT = '<!doctype html><html lang="ru"><head><meta charset="UTF-8">'
        . '<title>Документ временно недоступен</title></head><body><h1>Документ временно недоступен</h1>'
        . '<p>В настоящий момент не удалось загрузить документ. Пожалуйста, попробуйте открыть страницу позднее.</p>'
        . '</body></html>';

    public function __construct(
        private readonly ViewFactory $views,
        private readonly LoggerInterface $log,
    ) {
    }

    /**
     * See LegalCurrentConsent::load() for the meaning of the arguments. Never throws for a rejected or unavailable
     * consent or a failed rendering: the answer is then the generic 503.
     */
    public function respond(
        #[SensitiveParameter] string $archiveRoot,
        #[SensitiveParameter] string $assetRoot,
        DateTimeInterface $now,
        #[SensitiveParameter] string $registrySha256Pin,
    ): Response {
        try {
            $consent = LegalCurrentConsent::load($archiveRoot, $assetRoot, $now, $registrySha256Pin);
            $html = $this->verifiedPage($consent->title(), $consent->blocks());

            return new Response($html, 200, self::HEADERS);
        } catch (Throwable $failure) {
            $this->report($failure);

            return $this->unavailable();
        }
    }

    /**
     * A marker is ASCII letters and digits, which section processing, entity decoding and escaping leave as they
     * are. Its 128-bit nonce is drawn after the text is fixed, so the text cannot be written to match it.
     * The rendered page must hold the title marker TITLE_SLOTS times and each block marker once; a layout change
     * that alters these counts makes the page unavailable. strtr() replaces the markers only and never rescans an
     * inserted value. A finished page still holding the first half of the nonce, in any letter case, has a further,
     * altered copy of a marker and is not served either.
     *
     * @param list<array{tag: string, html: string}> $blocks already escaped, like $title
     */
    private function verifiedPage(string $title, array $blocks): string
    {
        $nonce = bin2hex(random_bytes(16));
        $titleSlot = "V{$nonce}N0Z";
        $slots = [$titleSlot => $title];
        foreach ($blocks as $i => $block) {
            $slot = 'V' . $nonce . 'N' . ($i + 1) . 'Z';
            $slots[$slot] = $block['html'];
            $blocks[$i]['html'] = $slot;
        }

        $view = $this->views->make(self::VIEW, ['consentTitle' => $titleSlot, 'consentBlocks' => $blocks]);
        $rendered = $view->render();
        foreach (array_keys($slots) as $slot) {
            if (substr_count($rendered, $slot) !== ($slot === $titleSlot ? self::TITLE_SLOTS : 1)) {
                throw new \UnexpectedValueException('inconsistent legal text slot');
            }
        }

        $html = strtr($rendered, $slots);
        if (stripos($html, substr($nonce, 0, 16)) !== false) {
            throw new \UnexpectedValueException('unfilled legal text slot');
        }

        return $html;
    }

    private function unavailable(): Response
    {
        try {
            $html = $this->views->make(self::UNAVAILABLE_VIEW)->render();
        } catch (Throwable $failure) {
            $this->report($failure);
            $html = self::LAST_RESORT;
        }

        return new Response($html, 503, self::HEADERS);
    }

    private function report(Throwable $failure): void
    {
        try {
            // get_debug_type(), unlike ::class, never includes the source path of an anonymous class.
            $this->log->error(self::LOG_MESSAGE, ['exception_class' => get_debug_type($failure)]);
        } catch (Throwable) {
            // A failing logger must neither replace the generic response nor surface the original failure.
        }
    }
}
