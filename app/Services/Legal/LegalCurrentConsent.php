<?php

namespace App\Services\Legal;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use SensitiveParameter;
use Throwable;

/**
 * NOV-PUBLIC-LEGAL-01 S1-B / B1b-R: fail-closed loader of the CURRENT inquiry-consent text from a trusted local
 * legal archive. It is NOT wired into any route, view, controller, provider, command or the release builder, and
 * nothing in the application calls it yet. No archive exists in the application and the release package still
 * reports legal_archive=NOT_ACTIVE.
 *
 * Scope (approved decisions D1-D10): the current consent fragment only. There is no historical rendering, no
 * arbitrary version selection, no state or mode flag, no reader callback and no caller-supplied registry. The
 * loader never reads a public PDF and never enumerates the archive: it opens exactly two files, registry.json and
 * the current consent fragment. The five public PDFs are not verified here; currentVersions() only reports which
 * version each document currently names. Equality of archived and public PDFs stays a package-gate duty.
 *
 * Trusted inputs. The archive root, the asset root, the instant and the registry SHA-256 pin are trusted caller
 * arguments; their future provenance is NOT established by this class. In particular the pin must come from an
 * independent external record, never from the archive being loaded and never from a value this class could
 * compute. The class derives nothing from a request, header, host, environment, configuration, framework helper or
 * the system clock, and selects no production host.
 *
 * Sequence (every step fails closed; no partial result, no stale or permissive fallback):
 *   1. argument shapes and the archive root, before any document is opened;
 *   2. bounded read of registry.json through one opened handle;
 *   3. SHA-256 of the exact bytes read against the pin (hash_equals), BEFORE parsing;
 *   4. LegalRegistry::parse() of exactly those bytes (the active state only), plus defensive state checks;
 *   5. every activation of every document must be dated no later than today in Europe/Moscow, otherwise the whole
 *      load is rejected. The loader never picks "the latest non-future activation": there is no scheduled
 *      activation. The current version is whatever LegalRegistry::currentVersion() names (the last activation,
 *      so a forward reactivation of an earlier unrestricted version works);
 *   6. bounded read of the current fragment through one opened handle, exact length and SHA-256 against its
 *      version record, then LegalFragment::parse() and the registry-bound LegalFragment::render().
 * The history rules between registries (append-only, publication day) are NOT re-implemented; they stay an
 * offline duty of the release scripts.
 *
 * Filesystem boundary (best effort, NOT complete confinement). The root must be an absolute path of the running
 * platform, resolved once per load to a concrete directory; every later step uses that resolved root. Rejected
 * before any I/O: relative and drive-relative paths, stream wrappers, UNC and device namespaces, control
 * characters, over-long paths, empty, dot and unsafe components. The root and every directory and file below it
 * are compared with their resolved location, so a detectable symbolic link or redirection is rejected; an opened
 * handle must be a regular file. Reads are bounded and every handle is closed. Known limits, none of them removed
 * by hash verification (which proves the identity of the bytes read, not that nothing else was touched):
 *   - Windows junctions and other reparse points are detected only through the resolved-location comparison, which
 *     can miss a redirection that resolves to the same textual location; is_link() does not report junctions;
 *   - redirection that PHP does not report, and any redirection in ANCESTORS of the root (trusted by the caller);
 *   - hard links and Windows short-name (8.3) aliases are not detected;
 *   - mapped network drives are not detected and may block or return altered data;
 *   - concurrent modification between a check and the open (TOCTOU), and special files that PHP reports as
 *     regular, are not excluded; hostile concurrent writers are out of scope;
 *   - the pre-open checks and the opened-handle check depend on what the platform and filesystem report.
 * A trusted, stable, local archive that the web process cannot write remains an operational prerequisite of any
 * future integration.
 *
 * Failures. Every failure is a new LegalArchiveException carrying only a fixed reason taken from the closed
 * REASONS set: the `loader_*` codes of the loader's own checks, plus the literal fixed `registry_*` and
 * `fragment_*` codes that the accepted validators can emit on this path. Membership is exact (strict, literal);
 * any other code, whatever its prefix or shape, becomes `loader_internal`. The original message, detail and
 * exception are never forwarded and no previous exception is attached; a path, an argument, a pin, a document
 * byte or a PHP warning text never reaches a message. Parameters that carry such
 * values are marked sensitive, which redacts them in stack traces on PHP versions that honour the attribute.
 * Whether and how a future application logs or traces a failure is NOT decided here and no promise is made about
 * it. Nothing is logged by this class.
 *
 * The instance is immutable; nothing is cached and no state persists between calls. Rendering output is the
 * escaped, registry-bound result of LegalFragment::render(): public PDF links keep pointing to the mutable
 * registered public paths below the explicit asset root.
 */
final readonly class LegalCurrentConsent
{
    public const DOCUMENT = 'inquiry-consent-text';
    public const TIMEZONE = 'Europe/Moscow';
    public const MAX_ROOT_BYTES = 200;

    private const ROOT_UNSAFE_COMPONENT = '~[<>:"|?*\\\\/]~';
    private const WINDOWS_RESERVED = '~^(?:CON|PRN|AUX|NUL|COM[0-9]|LPT[0-9])(?:\..*)?$~Di';
    private const STREAM_WRAPPER = '~^[A-Za-z][A-Za-z0-9+.-]+:~';
    private const VERSION_ID = '~^rev-[0-9]{4}$~D';
    private const PIN = '~^[0-9a-f]{64}$~D';

    /**
     * Closed vocabulary of the reason codes that may leave load(); everything else is reported as
     * `loader_internal`. The validator codes are the literal reasons of LegalRegistry and LegalFragment (including
     * those passed through their internal helpers). Three codes of the registry's prepared-state path are not
     * listed: they cannot be produced by the active-state entry point this loader uses.
     */
    private const REASONS = [
        // The loader's own checks.
        'loader_argument',
        'loader_root',
        'loader_registry_unreadable',
        'loader_registry_pin',
        'loader_registry_state',
        'loader_future_activation',
        'loader_fragment_unreadable',
        'loader_fragment_mismatch',
        'loader_internal',
        // LegalRegistry (active state).
        'registry_activation',
        'registry_approval_reference',
        'registry_bytes',
        'registry_content_type',
        'registry_current_link',
        'registry_current_restricted',
        'registry_date',
        'registry_documents',
        'registry_encoding',
        'registry_fields',
        'registry_format',
        'registry_hash',
        'registry_json',
        'registry_limit',
        'registry_links',
        'registry_noncanonical',
        'registry_path',
        'registry_policy_link',
        'registry_reference',
        'registry_regex',
        'registry_restriction',
        'registry_size',
        'registry_surface',
        'registry_type',
        'registry_version_id',
        'registry_version_locked',
        // LegalFragment.
        'fragment_asset_root',
        'fragment_binding',
        'fragment_character',
        'fragment_encoding',
        'fragment_href',
        'fragment_markup',
        'fragment_placeholder',
        'fragment_regex',
        'fragment_size',
        'fragment_structure',
        'fragment_text',
    ];

    /**
     * @param array<string, string> $currentVersions document key => version id, in registry document order
     * @param list<array{tag: string, html: string}> $blocks escaped body blocks after the title
     */
    private function __construct(
        private string $versionId,
        private string $effectiveFrom,
        private string $registrySha256,
        private string $fragmentSha256,
        private string $title,
        private array $blocks,
        private array $currentVersions,
    ) {
    }

    /**
     * Load and verify the current inquiry-consent text. Throws LegalArchiveException with a fixed reason; never
     * returns a partial result.
     *
     * @param string $archiveRoot trusted absolute local directory holding registry.json and versions/
     * @param string $assetRoot trusted explicit asset root ("" keeps links root-relative); see LegalFragment
     * @param DateTimeInterface $now the instant that defines "today" (Europe/Moscow); never read from a clock here
     * @param string $registrySha256Pin independently supplied lowercase SHA-256 of the exact registry.json bytes
     * @throws LegalArchiveException
     */
    public static function load(
        #[SensitiveParameter] string $archiveRoot,
        #[SensitiveParameter] string $assetRoot,
        DateTimeInterface $now,
        #[SensitiveParameter] string $registrySha256Pin,
    ): self {
        $reason = 'loader_internal';
        try {
            return self::verified($archiveRoot, $assetRoot, $now, $registrySha256Pin);
        } catch (LegalArchiveException $e) {
            $reason = in_array($e->reason, self::REASONS, true) ? $e->reason : 'loader_internal';
        } catch (Throwable) {
            // Converted below; neither the message nor the exception is kept.
        }

        throw new LegalArchiveException($reason);
    }

    /** Version identifier of the current consent text, for example "rev-0002". */
    public function versionId(): string
    {
        return $this->versionId;
    }

    /** Calendar date (Y-m-d) of the LAST activation of the current consent version. */
    public function effectiveFrom(): string
    {
        return $this->effectiveFrom;
    }

    /** SHA-256 of the exact registry bytes that were verified against the independent pin. */
    public function registrySha256(): string
    {
        return $this->registrySha256;
    }

    /** SHA-256 of the exact fragment bytes that were verified against the version record. */
    public function fragmentSha256(): string
    {
        return $this->fragmentSha256;
    }

    /** Escaped plain title (the single h1 of the fragment). */
    public function title(): string
    {
        return $this->title;
    }

    /** @return list<array{tag: string, html: string}> escaped, registry-bound body blocks after the title */
    public function blocks(): array
    {
        return $this->blocks;
    }

    /**
     * The version each of the six documents currently names. This is NOT evidence that any PDF content was
     * verified by this loader.
     *
     * @return array<string, string> document key => current version id, in registry document order
     */
    public function currentVersions(): array
    {
        return $this->currentVersions;
    }

    private static function verified(
        #[SensitiveParameter] string $archiveRoot,
        #[SensitiveParameter] string $assetRoot,
        DateTimeInterface $now,
        #[SensitiveParameter] string $pin,
    ): self {
        // A. arguments and root, before any document is opened.
        if (preg_match(self::PIN, $pin) !== 1) {
            throw new LegalArchiveException('loader_argument');
        }
        if (! LegalFragment::isSafeAssetRoot($assetRoot)) {
            throw new LegalArchiveException('loader_argument');
        }
        $today = self::moscowDate($now);
        $root = self::resolveRoot($archiveRoot);

        // B-E. registry bytes: one bounded read, then the independent pin before anything is parsed.
        $registryPath = self::resolveFile($root, [LegalRegistry::REGISTRY_FILE], 'loader_registry_unreadable');
        $raw = self::read($registryPath, LegalRegistry::MAX_BYTES + 1, 'loader_registry_unreadable');
        if ($raw === '' || strlen($raw) > LegalRegistry::MAX_BYTES) {
            throw new LegalArchiveException('loader_registry_unreadable');
        }
        $registrySha256 = hash('sha256', $raw);
        if (! hash_equals($pin, $registrySha256)) {
            throw new LegalArchiveException('loader_registry_pin');
        }

        // F-G. exactly the verified bytes, the active state only.
        $registry = LegalRegistry::parse($raw);
        if ($registry->isPrepared() || ! hash_equals($pin, $registry->sha256())) {
            throw new LegalArchiveException('loader_registry_state');
        }

        // H. no activation of any document may be dated after today (Europe/Moscow).
        foreach ($registry->documentKeys() as $key) {
            foreach ($registry->activations($key) as $activation) {
                if (strcmp($activation['effective_from'], $today) > 0) {
                    throw new LegalArchiveException('loader_future_activation');
                }
            }
        }

        // I-J. the current consent version exactly as the registry names it.
        $version = $registry->currentVersion(self::DOCUMENT);
        $versionId = $version['version_id'];
        if (preg_match(self::VERSION_ID, $versionId) !== 1
            || $version['content_type'] !== LegalRegistry::CONTENT_HTML
            || $version['path'] !== LegalRegistry::artifactPath(self::DOCUMENT, $versionId, LegalRegistry::CONTENT_HTML)) {
            throw new LegalArchiveException('loader_registry_state');
        }
        $activations = $registry->activations(self::DOCUMENT);
        $last = $activations[array_key_last($activations)] ?? null;
        if ($last === null || $last['version_id'] !== $versionId) {
            throw new LegalArchiveException('loader_registry_state');
        }
        $currentVersions = [];
        foreach (LegalRegistry::DOCUMENT_KEYS as $key) {
            $currentVersions[$key] = $registry->currentVersion($key)['version_id'];
        }

        // K-L. the one current fragment: bounded read, exact length and hash.
        $fragmentPath = self::resolveFile($root, explode('/', $version['path']), 'loader_fragment_unreadable');
        $expected = $version['bytes'];
        $fragment = self::read($fragmentPath, $expected + 1, 'loader_fragment_unreadable');
        if ($fragment === '') {
            // A version record always pins at least one byte: an empty read is an empty or failed read.
            throw new LegalArchiveException('loader_fragment_unreadable');
        }
        $fragmentSha256 = hash('sha256', $fragment);
        if (strlen($fragment) !== $expected || ! hash_equals($version['sha256'], $fragmentSha256)) {
            throw new LegalArchiveException('loader_fragment_mismatch');
        }

        // M-N. grammar, placeholder contract and registry-bound escaped rendering of that version only.
        $parsed = LegalFragment::parse($fragment, $registry->placeholders(self::DOCUMENT, $versionId));
        $rendered = $parsed->render($registry, self::DOCUMENT, $versionId, $assetRoot);

        // O. only now is a result constructed.
        return new self(
            $versionId,
            $last['effective_from'],
            $registrySha256,
            $fragmentSha256,
            $rendered['title'],
            $rendered['blocks'],
            $currentVersions,
        );
    }

    /** The Europe/Moscow calendar date (Y-m-d) of the supplied instant, validated before any comparison. */
    private static function moscowDate(DateTimeInterface $now): string
    {
        $date = DateTimeImmutable::createFromInterface($now)
            ->setTimezone(new DateTimeZone(self::TIMEZONE))
            ->format('Y-m-d');
        if (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $date, $m) !== 1
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new LegalArchiveException('loader_argument');
        }

        return $date;
    }

    /**
     * Shape of the supplied root, without touching the filesystem.
     *
     * @return array{0: string, 1: list<string>} platform root prefix ("C:\" or "/") and the path components
     */
    private static function parseRoot(#[SensitiveParameter] string $root): array
    {
        $length = strlen($root);
        if ($length === 0 || $length > self::MAX_ROOT_BYTES
            || preg_match('/[\x00-\x1F\x7F]/', $root) !== 0
            || preg_match(self::STREAM_WRAPPER, $root) === 1
            || preg_match('~^[\\\\/]{2}~', $root) === 1) {
            throw new LegalArchiveException('loader_root');
        }

        $windows = PHP_OS_FAMILY === 'Windows';
        if ($windows) {
            // Only a drive-absolute path. "C:dir" (drive-relative), "\dir" and "dir" are rejected.
            if (preg_match('~^([A-Za-z]):[\\\\/](.*)$~Ds', $root, $m) !== 1) {
                throw new LegalArchiveException('loader_root');
            }
            $prefix = $m[1] . ':\\';
            $parts = preg_split('~[\\\\/]~', $m[2]);
        } else {
            if ($root[0] !== '/') {
                throw new LegalArchiveException('loader_root');
            }
            $prefix = '/';
            $parts = preg_split('~/~', substr($root, 1));
        }
        if ($parts === false || $parts === []) {
            throw new LegalArchiveException('loader_root');
        }
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..'
                || preg_match(self::ROOT_UNSAFE_COMPONENT, $part) !== 0
                || ($windows && (preg_match('~[. ]$~', $part) === 1 || preg_match(self::WINDOWS_RESERVED, $part) === 1))) {
                throw new LegalArchiveException('loader_root');
            }
        }

        return [$prefix, array_values($parts)];
    }

    /**
     * Resolve the supplied root once to a concrete directory. The root must be exactly where its (resolved)
     * parent says it is: a symbolic link, junction or other redirection resolves elsewhere and is rejected.
     */
    private static function resolveRoot(#[SensitiveParameter] string $root): string
    {
        [$prefix, $parts] = self::parseRoot($root);
        $last = array_pop($parts);
        $candidate = $prefix . implode(DIRECTORY_SEPARATOR, [...$parts, $last]);

        if (@is_link($candidate)) {
            throw new LegalArchiveException('loader_root');
        }
        $parent = @realpath($prefix . implode(DIRECTORY_SEPARATOR, $parts));
        $real = @realpath($candidate);
        if ($parent === false || $real === false) {
            throw new LegalArchiveException('loader_root');
        }
        if (! self::samePath($real, rtrim($parent, '\\/') . DIRECTORY_SEPARATOR . $last) || ! @is_dir($real)) {
            throw new LegalArchiveException('loader_root');
        }

        return $real;
    }

    /**
     * Walk from the resolved root through fixed components, rejecting any component that is a detectable link or
     * resolves anywhere but directly below its resolved parent, and require the final entry to be a file.
     *
     * @param list<string> $parts components below the root, from the validated registry contract only
     */
    private static function resolveFile(#[SensitiveParameter] string $root, array $parts, string $reason): string
    {
        $current = $root;
        foreach ($parts as $part) {
            $next = $current . DIRECTORY_SEPARATOR . $part;
            if (@is_link($next)) {
                throw new LegalArchiveException($reason);
            }
            $real = @realpath($next);
            if ($real === false || ! self::samePath($real, $next)) {
                throw new LegalArchiveException($reason);
            }
            $current = $real;
        }
        if (! @is_file($current)) {
            throw new LegalArchiveException($reason);
        }

        return $current;
    }

    /**
     * One opened handle, checked to be a regular file, read for at most $limit bytes and always closed.
     */
    private static function read(#[SensitiveParameter] string $path, int $limit, string $reason): string
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new LegalArchiveException($reason);
        }
        try {
            if (! self::isRegularHandle($handle)) {
                throw new LegalArchiveException($reason);
            }
            $bytes = @stream_get_contents($handle, $limit);
            if (! is_string($bytes)) {
                throw new LegalArchiveException($reason);
            }

            return $bytes;
        } finally {
            @fclose($handle);
        }
    }

    /** @param resource $handle */
    private static function isRegularHandle($handle): bool
    {
        $stat = @fstat($handle);

        return is_array($stat) && (($stat['mode'] ?? 0) & 0xF000) === 0x8000;
    }

    private static function samePath(string $resolved, string $lexical): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return strcasecmp(str_replace('/', '\\', $resolved), str_replace('/', '\\', $lexical)) === 0;
        }

        return $resolved === $lexical;
    }
}
