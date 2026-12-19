<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * NOV-PUBLIC-03A: граница публичных документов в public/documents.
 *
 * Классификация (см. docs/NOV-PUBLIC-03A): опубликованные юридические PDF —
 * намеренно публичны (на них ссылаются страницы); .doc/.docx — редактируемые
 * исходники тех же текстов, на них никто не ссылается, их публикация не решена
 * владельцем (N-4). Файлы не удалялись и не менялись; закрыт только прямой
 * доступ на веб-сервере (проверено вручную на Apache 2.4.69, см. документ).
 * Тест не читает содержимое документов.
 */
class PublicDocumentExposureTest extends TestCase
{
    /** Каждый .doc/.docx => PDF, на который ссылается сайт и чьим редактируемым исходником он считается. */
    private const SOURCE_TO_PUBLISHED_PDF = [
        'Памятка выезжающего за рубеж (общая).docx' => 'Reminder_for_those_traveling_abroad_general.pdf',
        'Политика в отношении защиты и обработки персональных данных.docx' => 'Policy_regarding_the_protection_and_processing_of_personal_data.pdf',
        'Пользовательское соглашение.docx' => 'User_Agreement.pdf',
        'Публичная оферта на заключение договора о реализации туристского продукта.doc' => 'Public_offer_to_conclude_an_agreement_on_the_sale_of_a_tourism_product.pdf',
        'Публичная оферта на реализацию билетов и бронирование отелей.doc' => 'Public_offer_for_ticket_sales_and_hotel_bookings.pdf',
    ];

    /** @return array<int, string> */
    private function documentFiles(): array
    {
        return array_values(array_map('basename', array_filter(
            glob(public_path('documents') . '/*') ?: [],
            'is_file'
        )));
    }

    /** @return array<string, string> путь => содержимое для всего, что может содержать ссылку на документ */
    private function linkSources(): array
    {
        $sources = [];
        foreach (['app', 'resources/views', 'routes', 'config'] as $dir) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir), \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->isFile() && preg_match('/\.php$/', $file->getFilename()) === 1) {
                    $sources[$file->getPathname()] = (string) file_get_contents($file->getPathname());
                }
            }
        }

        return $sources;
    }

    public function test_every_file_in_public_documents_is_classified(): void
    {
        $published = array_values(self::SOURCE_TO_PUBLISHED_PDF);
        $expected = array_merge($published, array_keys(self::SOURCE_TO_PUBLISHED_PDF));
        sort($expected);

        $actual = $this->documentFiles();
        $actual = array_values(array_filter($actual, fn ($f) => $f !== '.htaccess'));
        sort($actual);

        $this->assertSame($expected, $actual, 'a new file in public/documents must be classified (public PDF or editable source) before release');
    }

    public function test_published_pdfs_exist_and_are_linked_from_the_site(): void
    {
        $views = implode("\n", array_filter($this->linkSources(), fn ($content, $path) => str_contains($path, 'views'), ARRAY_FILTER_USE_BOTH));

        foreach (self::SOURCE_TO_PUBLISHED_PDF as $pdf) {
            $this->assertFileExists(public_path('documents/' . $pdf));
            $this->assertSame('%PDF', substr((string) file_get_contents(public_path('documents/' . $pdf), false, null, 0, 4), 0, 4), "{$pdf} must be a PDF");
            $this->assertStringContainsString('documents/' . $pdf, $views, "{$pdf} must be linked from a view");
        }
    }

    public function test_no_page_links_to_an_editable_source(): void
    {
        $all = implode("\n", $this->linkSources());

        foreach (array_keys(self::SOURCE_TO_PUBLISHED_PDF) as $source) {
            $this->assertStringNotContainsString($source, $all);
            $this->assertStringNotContainsString(rawurlencode($source), $all);
        }

        $this->assertDoesNotMatchRegularExpression('#documents/[^"\'\s]+\.docx?\b#i', $all, 'no view/controller may link a .doc/.docx under /documents/');
    }

    public function test_the_documents_directory_denies_only_editable_sources_at_the_web_server(): void
    {
        $htaccess = (string) file_get_contents(public_path('documents/.htaccess'));

        $this->assertStringContainsString('<FilesMatch "(?i)\.docx?$">', $htaccess);
        $this->assertStringContainsString('Require all denied', $htaccess);
        $this->assertStringContainsString('Deny from all', $htaccess, 'Apache 2.2 fallback');
        $this->assertDoesNotMatchRegularExpression('/pdf/i', preg_replace('/^#.*$/m', '', $htaccess), 'the rule must never touch PDFs');

        // regex правила действительно совпадает с исходниками и не совпадает с PDF
        $regex = '/\.docx?$/i';
        foreach (array_keys(self::SOURCE_TO_PUBLISHED_PDF) as $source) {
            $this->assertSame(1, preg_match($regex, $source));
        }
        foreach (self::SOURCE_TO_PUBLISHED_PDF as $pdf) {
            $this->assertSame(0, preg_match($regex, $pdf));
        }
        $this->assertSame(1, preg_match($regex, 'x.DOCX'));
    }

    public function test_the_application_does_not_serve_the_documents_and_sitemap_excludes_them(): void
    {
        // Файлы отдаёт веб-сервер, а не маршруты приложения: у Laravel для /documents/* маршрута нет.
        $this->get('/documents/User_Agreement.pdf')->assertNotFound();

        $sitemap = $this->get('/sitemap.xml')->getContent();
        $this->assertStringNotContainsString('/documents/', $sitemap);

        $robots = $this->get('/robots.txt')->assertOk()->getContent();
        $this->assertStringContainsString('Disallow: /*.doc$', $robots);
        $this->assertStringContainsString('Disallow: /*.docx$', $robots);
    }

    public function test_release_archives_exclude_editable_sources_but_keep_pdfs_and_assets(): void
    {
        $attributes = (string) file_get_contents(base_path('.gitattributes'));
        foreach (['public/**/*.doc export-ignore', 'public/**/*.docx export-ignore', 'public/**/*.psd export-ignore'] as $rule) {
            $this->assertStringContainsString($rule, $attributes);
        }
        // NOV-PUBLIC-LEGAL-01 S1-B / B1a: PDF names may now appear, but only as binary / no-text-conversion rules.
        // The contract is checked rule by rule instead of by a blanket "no pdf in the file" pattern.
        $this->assertSame([], $this->attributeViolations($attributes), 'only editable sources are denied; legal artifacts are only classified');
        foreach (['public/documents/*.pdf binary', 'resources/legal-archive/** -text', 'resources/legal-archive/**/*.pdf binary'] as $rule) {
            $this->assertContains($rule, $this->attributeRuleLines($attributes), 'exact-byte rule missing');
        }

        $git = trim((string) @shell_exec('git --version 2>&1'));
        if (! str_starts_with($git, 'git version')) {
            $this->markTestSkipped('git is not available');
        }

        // `git archive` — единственный механизм упаковки; атрибуты рабочего дерева учитываются.
        $list = (string) shell_exec('cd ' . escapeshellarg(base_path()) . ' && git archive --worktree-attributes HEAD public/documents public/img/special 2>&1 | tar -t 2>&1');
        if (! str_contains($list, 'public/documents/User_Agreement.pdf')) {
            $this->markTestSkipped('archive listing unavailable (tar/git)');
        }

        $this->assertDoesNotMatchRegularExpression('/\.(doc|docx|psd)\b/i', $list, 'editable sources must not be in the archive');
        foreach (self::SOURCE_TO_PUBLISHED_PDF as $pdf) {
            $this->assertStringContainsString('public/documents/' . $pdf, $list);
        }
        $this->assertStringContainsString('public/documents/.htaccess', $list);
        $this->assertStringContainsString('public/img/special/1.jpg', $list);
    }

    /** Patterns that may carry export-ignore: exactly the editable sources, nothing else. */
    private const EDITABLE_EXPORT_IGNORE = ['public/**/*.doc', 'public/**/*.docx', 'public/**/*.psd'];

    /** @return list<string> the non-comment rule lines, whitespace-normalized */
    private function attributeRuleLines(string $attributes): array
    {
        $lines = [];
        foreach (preg_split('/\R/', $attributes) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && $line[0] !== '#') {
                $lines[] = (string) preg_replace('/\s+/', ' ', $line);
            }
        }

        return $lines;
    }

    /**
     * Violations of the release-archive contract in a .gitattributes text:
     * - export attributes (export-ignore, export-subst, in any form) exist only as plain export-ignore on exactly
     *   the editable-source patterns, and all of those are present — so no PDF, image, style, script or legal
     *   archive file, and no wildcard, can be excluded from a release archive;
     * - every other rule only classifies legal artifacts (binary / -text) under public/documents/ or
     *   resources/legal-archive/.
     *
     * @return list<string>
     */
    private function attributeViolations(string $attributes): array
    {
        $violations = [];
        $exportIgnored = [];
        foreach ($this->attributeRuleLines($attributes) as $line) {
            $attrs = explode(' ', $line);
            $pattern = array_shift($attrs);
            if (array_filter($attrs, static fn (string $a): bool => str_contains($a, 'export-')) !== []) {
                if ($attrs === ['export-ignore'] && in_array($pattern, self::EDITABLE_EXPORT_IGNORE, true)) {
                    $exportIgnored[$pattern] = true;
                } else {
                    $violations[] = "forbidden export rule: $line";
                }

                continue;
            }
            $scoped = str_starts_with($pattern, 'public/documents/') || str_starts_with($pattern, 'resources/legal-archive/');
            if (! $scoped || $attrs === [] || array_diff($attrs, ['binary', '-text']) !== []) {
                $violations[] = "unexpected attribute rule: $line";
            }
        }
        foreach (self::EDITABLE_EXPORT_IGNORE as $pattern) {
            if (! isset($exportIgnored[$pattern])) {
                $violations[] = "missing export-ignore for $pattern";
            }
        }

        return $violations;
    }

    public function test_attribute_contract_accepts_binary_rules_and_rejects_exclusions_of_required_files(): void
    {
        $base = "public/**/*.doc export-ignore\npublic/**/*.docx export-ignore\npublic/**/*.psd export-ignore\n";
        $binary = "public/documents/*.pdf binary\nresources/legal-archive/** -text\nresources/legal-archive/**/*.pdf binary\n";

        $this->assertSame([], $this->attributeViolations($base), 'the pre-B1a file');
        $this->assertSame([], $this->attributeViolations("# comment mentioning pdf and png\n" . $base . "\n" . $binary), 'PDF binary rules are accepted');
        $this->assertSame([], $this->attributeViolations(str_replace("\n", "\r\n", $base . $binary)), 'line endings do not matter');

        foreach ([
            'PDF excluded' => "public/documents/*.pdf export-ignore\n",
            'PDF excluded by a broad pattern' => "public/**/*.pdf export-ignore\n",
            'image excluded' => "public/**/*.png export-ignore\n",
            'jpeg excluded' => "public/img/** export-ignore\n",
            'style excluded' => "public/css/** export-ignore\n",
            'script excluded' => "public/js/*.js export-ignore\n",
            'icon excluded' => "public/favicon.ico export-ignore\n",
            'everything excluded' => "* export-ignore\n",
            'public tree excluded' => "public/** export-ignore\n",
            'legal archive excluded' => "resources/legal-archive/** export-ignore\n",
            'documents excluded' => "public/documents/* export-ignore\n",
            'export-subst on a PDF' => "public/documents/*.pdf export-subst\n",
            'export-ignore withdrawn' => "public/documents/*.pdf -export-ignore\n",
            'export-ignore with another attribute' => "public/**/*.doc export-ignore binary\n",
            'unscoped binary rule' => "*.pdf binary\n",
            'text conversion on a PDF' => "public/documents/*.pdf text eol=crlf\n",
            'unrelated attribute' => "public/documents/*.pdf filter=lfs\n",
            'pattern without attributes' => "public/documents/*.pdf\n",
        ] as $label => $rule) {
            $this->assertNotSame([], $this->attributeViolations($base . $rule), $label);
        }

        foreach (self::EDITABLE_EXPORT_IGNORE as $pattern) {
            $this->assertNotSame([], $this->attributeViolations(str_replace("$pattern export-ignore\n", '', $base)), "$pattern export-ignore removed");
        }
        $this->assertNotSame([], $this->attributeViolations($binary), 'missing editable-source exclusions');
    }

    public function test_effective_git_attributes_classify_legal_artifacts_without_excluding_release_files(): void
    {
        $git = trim((string) @shell_exec('git --version 2>&1'));
        if (! str_starts_with($git, 'git version')) {
            $this->markTestSkipped('git is not available');
        }

        $archive = 'resources/legal-archive/';
        $paths = [
            'public/documents/User_Agreement.pdf',
            'public/documents/Policy_regarding_the_protection_and_processing_of_personal_data.pdf',
            'public/documents/Public_offer_for_ticket_sales_and_hotel_bookings.pdf',
            'public/documents/Public_offer_to_conclude_an_agreement_on_the_sale_of_a_tourism_product.pdf',
            'public/documents/Reminder_for_those_traveling_abroad_general.pdf',
            'public/documents/.htaccess',
            'public/img/logo.png', 'public/img/special/1.jpg', 'public/favicon.ico', 'public/css/app.css', 'public/js/app.js',
            'public/documents/Synthetic_source.doc', 'public/documents/Synthetic_source.docx', 'public/img/special/synthetic.psd',
            $archive . 'registry.json',
            $archive . 'versions/user-agreement/rev-0001/document.pdf',
            $archive . 'versions/inquiry-consent-text/rev-0001/fragment.html',
        ];
        $command = 'cd ' . escapeshellarg(base_path()) . ' && git check-attr export-ignore export-subst binary text -- '
            . implode(' ', array_map('escapeshellarg', $paths)) . ' 2>&1';
        $effective = [];
        foreach (preg_split('/\R/', trim((string) shell_exec($command))) ?: [] as $line) {
            $this->assertSame(1, preg_match('/^(.+): (export-ignore|export-subst|binary|text): (.+)$/', $line, $m), "unexpected check-attr output: $line");
            $effective[$m[1]][$m[2]] = $m[3];
        }
        $this->assertCount(count($paths), $effective);

        // Never excluded or substituted: published PDFs, assets and every future legal archive file.
        foreach (array_diff($paths, ['public/documents/Synthetic_source.doc', 'public/documents/Synthetic_source.docx', 'public/img/special/synthetic.psd']) as $path) {
            $this->assertSame('unspecified', $effective[$path]['export-ignore'], "$path must stay in release archives");
            $this->assertSame('unspecified', $effective[$path]['export-subst'], "$path must not be rewritten on export");
        }
        // Editable sources stay excluded.
        foreach (['public/documents/Synthetic_source.doc', 'public/documents/Synthetic_source.docx', 'public/img/special/synthetic.psd'] as $path) {
            $this->assertSame('set', $effective[$path]['export-ignore'], "$path must stay excluded");
        }
        // Exact-byte classification of legal artifacts.
        foreach (array_slice($paths, 0, 5) as $path) {
            $this->assertSame('set', $effective[$path]['binary'], $path);
            $this->assertSame('unset', $effective[$path]['text'], $path);
        }
        $this->assertSame('set', $effective[$archive . 'versions/user-agreement/rev-0001/document.pdf']['binary']);
        foreach ([$archive . 'registry.json', $archive . 'versions/user-agreement/rev-0001/document.pdf', $archive . 'versions/inquiry-consent-text/rev-0001/fragment.html'] as $path) {
            $this->assertSame('unset', $effective[$path]['text'], "$path must never be converted");
        }
        // Nothing else is reclassified.
        foreach (['public/img/logo.png', 'public/css/app.css', 'public/js/app.js', 'public/documents/.htaccess'] as $path) {
            $this->assertSame('unspecified', $effective[$path]['text'], "$path keeps its existing line-ending behaviour");
        }
    }

    public function test_other_editable_sources_under_public_are_known_and_reported(): void
    {
        // Исходники изображений тоже лежат в public/ и скачиваемы; решение за владельцем (в отчёте 03A).
        // Тест фиксирует известный набор, чтобы новые «исходники» не появлялись незамеченными.
        $found = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(public_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (! $file->isFile() || str_contains($file->getPathname(), DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR)) {
                continue;
            }
            if (preg_match('/\.(psd|ai|sketch|xcf|xls|xlsx|ppt|pptx|odt|rtf|sql|bak|zip|env|log)$/i', $file->getFilename()) === 1) {
                $found[] = str_replace('\\', '/', substr($file->getPathname(), strlen(public_path()) + 1));
            }
        }
        sort($found);

        $this->assertSame(['img/special/big.psd', 'img/special/little.psd'], $found);
    }
}
