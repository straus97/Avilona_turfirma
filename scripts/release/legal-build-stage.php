<?php
/**
 * NOV-PUBLIC-LEGAL-01 S1-B / S1B-PKG-PREP-01: the legal stage of a release build, run beside its own package
 * validation. scripts/release/build-public-package.php loads it only when the manifest of the selected commit
 * declares legal_archive "ACTIVE". The committed manifest declares "NOT_ACTIVE", packages no legal archive and
 * the application has none, so no build of this repository runs it today.
 *
 * Including this file declares LegalBuildStage and loads its dependencies; nothing runs. It needs neither the
 * Composer autoloader nor a Laravel bootstrap, and it has no command-line entry point.
 *
 * It verifies an ACTIVE legal archive from the entries of ONE ReleaseTarReader pass:
 *   1. LegalPackageCheck::verify(), unchanged: active registry, exact inventory, artifact size and hash, fragment
 *      grammar and public PDFs equal to the current versions. Its reasons are passed on as they are;
 *   2. the registry SHA-256 equals an independently supplied pin (`package_registry_pin`);
 *   3. no activation of any document is dated after the supplied instant's calendar day in Europe/Moscow
 *      (`package_future_activation`).
 * Steps 2 and 3 use the registry bytes delivered by that same pass. No file is read, there is no second pass and
 * no loose registry can be supplied.
 *
 * Caller contract (the builder's composition follows it; nothing here enforces it):
 *   - ask for an entry's content when the general selector OR wantsContent() does;
 *   - hand every entry, unfiltered, to the general visitor first and then to visit(), with the same arguments;
 *     an exception from either one aborts the build;
 *   - call verify() only after ReleaseTarReader::read() has returned successfully. This class cannot tell an
 *     incomplete archive from a complete one;
 *   - require BOTH the general package validation and verify() to pass.
 * One instance serves one archive.
 *
 * Limits: the date rule is a consistency check of the current registry against one instant. It is NOT history
 * verification: nothing is compared with an earlier registry and there is no append-only, publication-day or
 * shared-first-activation-date rule. The pin proves consistency with the supplied value only; the builder takes
 * it from its command line and the instant from the system clock, and how the pin is produced or approved is
 * not established here. Success is not legal approval and does not authorize an activation, a publication or a
 * release.
 */
declare(strict_types=1);

use App\Services\Legal\LegalArchiveException;
use App\Services\Legal\LegalRegistry;

require_once __DIR__ . '/legal-package-check.php';

final class LegalBuildStage
{
    public const TIMEZONE = 'Europe/Moscow';

    private readonly LegalPackageCheck $check;
    private readonly string $registrySha256Pin;
    private readonly string $moscowDate;
    /** Exact bytes delivered for the registry entry; null until then (and when they were not delivered). */
    private ?string $registryRaw = null;

    /**
     * @param string $registrySha256Pin independently supplied lowercase SHA-256 of the exact registry.json bytes
     * @param DateTimeInterface $now the instant that defines "today" (Europe/Moscow); no clock is read here
     * @throws LegalArchiveException `package_stage_argument`
     */
    public function __construct(#[SensitiveParameter] string $registrySha256Pin, DateTimeInterface $now)
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $registrySha256Pin) !== 1) {
            throw new LegalArchiveException('package_stage_argument');
        }
        $date = DateTimeImmutable::createFromInterface($now)
            ->setTimezone(new DateTimeZone(self::TIMEZONE))
            ->format('Y-m-d');
        if (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $date, $m) !== 1
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new LegalArchiveException('package_stage_argument');
        }
        $this->registrySha256Pin = $registrySha256Pin;
        $this->moscowDate = $date;
        $this->check = new LegalPackageCheck();
    }

    /** The legal half of the content selector. */
    public function wantsContent(string $relative, int $size): bool
    {
        return $this->check->wantsContent($relative, $size);
    }

    /** @param array{relative: string, type: string, size: int, sha256: ?string} $entry a ReleaseTarReader entry */
    public function visit(array $entry, ?string $content): void
    {
        $this->check->visit($entry, $content);

        if ($entry['type'] === 'file'
            && $entry['relative'] === LegalRegistry::ARCHIVE_ROOT . '/' . LegalRegistry::REGISTRY_FILE) {
            $this->registryRaw = $content;
        }
    }

    /**
     * Call only after ReleaseTarReader::read() returned successfully.
     *
     * @return array{registry_sha256: string, current: array<string, string>, artifacts: int, public_files: int,
     *     moscow_date: string, authorizes_release: bool}
     * @throws LegalArchiveException
     */
    public function verify(): array
    {
        $summary = $this->check->verify();

        $raw = $this->registryRaw;
        if ($raw === null
            || ! hash_equals($summary['registry_sha256'], hash('sha256', $raw))
            || ! hash_equals($this->registrySha256Pin, $summary['registry_sha256'])) {
            throw new LegalArchiveException('package_registry_pin');
        }

        $registry = LegalRegistry::parse($raw);
        foreach ($registry->documentKeys() as $key) {
            foreach ($registry->activations($key) as $activation) {
                if (strcmp($activation['effective_from'], $this->moscowDate) > 0) {
                    throw new LegalArchiveException('package_future_activation', $key);
                }
            }
        }

        return $summary + ['moscow_date' => $this->moscowDate, 'authorizes_release' => false];
    }
}
