<?php
/**
 * NOV-PUBLIC-LEGAL-01 S1-B / B1b-V: offline comparison of two legal registries (history and date rules).
 *
 * Pure: the inputs are exact registry bytes and calendar dates supplied by the caller. No file, clock,
 * configuration, environment, network or process access, no writes and no includes — the caller provides
 * App\Services\Legal\LegalRegistry and LegalArchiveException. It is not wired into the release builder or any
 * runtime.
 *
 * Both registries are validated by their own LegalRegistry entry point before the canonical decoded records are
 * compared strictly. Three relations, each a separate method:
 *
 * - firstActivation(): baseline PREPARED, candidate ACTIVE; identical version records; exactly one activation
 *   of rev-0001 and no restriction per document; one shared activation date equal to the publication date,
 *   which is today.
 * - update(): both ACTIVE, the baseline being the last published registry.
 *     H1 same format, hash algorithm, document keys and surfaces;
 *     H2 baseline versions are an exact prefix of the candidate versions;
 *     H3 the same for activations;
 *     H4 the same for restrictions;
 *     H5 no newly appended activation names a version that the candidate restricts (whenever the restriction
 *        was added and whether or not that version ends up current);
 *     H6 the candidate differs from the baseline.
 *   The publication date is today (restriction-only updates included); appended activations carry that date.
 * - rebuild(): both ACTIVE and byte-identical; no activation is dated after today.
 *
 * "today" is the caller's Europe/Moscow calendar date. An activation dated after it is always rejected: there
 * is no scheduled activation.
 *
 * Limits of proof: this compares the two registries it is given. It does not establish which registry was
 * really published, legal approval, authority of any reference, or publication.
 */
declare(strict_types=1);

use App\Services\Legal\LegalArchiveException;
use App\Services\Legal\LegalRegistry;

final class LegalHistoryCheck
{
    /** @return array{appended_versions: int, appended_activations: int, appended_restrictions: int} */
    public static function firstActivation(string $baseline, string $candidate, string $publicationDate, string $today): array
    {
        self::assertPublicationDay($publicationDate, $today);
        LegalRegistry::parsePrepared($baseline);
        LegalRegistry::parse($candidate);
        [$old, $new] = [self::decode($baseline), self::decode($candidate)];
        self::assertSameSurfaces($old, $new);

        $dates = [];
        foreach ($new['documents'] as $i => $document) {
            $key = $document['key'];
            if ($document['versions'] !== $old['documents'][$i]['versions']) {
                throw new LegalArchiveException('history_versions', "$key: version records differ from the prepared registry");
            }
            if ($document['restrictions'] !== []) {
                throw new LegalArchiveException('history_restrictions', "$key: no restriction at first activation");
            }
            $activations = $document['activations'];
            if (count($activations) !== 1 || $activations[0]['version_id'] !== LegalRegistry::PREPARED_VERSION) {
                throw new LegalArchiveException('history_first_activation',
                    "$key: exactly one activation of " . LegalRegistry::PREPARED_VERSION);
            }
            $dates[] = $activations[0]['effective_from'];
        }
        if (count(array_unique($dates)) !== 1) {
            throw new LegalArchiveException('history_date_shared', 'all documents share one initial activation date');
        }
        self::assertNotFuture($dates[0], $today);
        self::assertPublished($dates[0], $publicationDate);

        return ['appended_versions' => 0, 'appended_activations' => count($dates), 'appended_restrictions' => 0];
    }

    /** @return array{appended_versions: int, appended_activations: int, appended_restrictions: int} */
    public static function update(string $baseline, string $candidate, string $publicationDate, string $today): array
    {
        self::assertPublicationDay($publicationDate, $today);
        LegalRegistry::parse($baseline);
        LegalRegistry::parse($candidate);
        [$old, $new] = [self::decode($baseline), self::decode($candidate)];
        self::assertSameSurfaces($old, $new);
        if ($old === $new) {
            throw new LegalArchiveException('history_unchanged', 'an update must change the registry');
        }

        $appended = ['appended_versions' => 0, 'appended_activations' => 0, 'appended_restrictions' => 0];
        foreach ($new['documents'] as $i => $document) {
            $key = $document['key'];
            $previous = $old['documents'][$i];
            $versions = self::appendedTo($previous['versions'], $document['versions'], 'history_versions', $key);
            $activations = self::appendedTo($previous['activations'], $document['activations'], 'history_activations', $key);
            $restrictions = self::appendedTo($previous['restrictions'], $document['restrictions'], 'history_restrictions', $key);

            $restricted = array_column($document['restrictions'], 'version_id');
            foreach ($activations as $activation) {
                if (in_array($activation['version_id'], $restricted, true)) {
                    throw new LegalArchiveException('history_restricted_activation',
                        "$key/{$activation['version_id']} is restricted and may not be activated again");
                }
            }
            foreach ($document['activations'] as $activation) {
                self::assertNotFuture($activation['effective_from'], $today);
            }
            foreach ($activations as $activation) {
                self::assertPublished($activation['effective_from'], $publicationDate);
            }

            $appended['appended_versions'] += count($versions);
            $appended['appended_activations'] += count($activations);
            $appended['appended_restrictions'] += count($restrictions);
        }

        return $appended;
    }

    /** @return array{appended_versions: int, appended_activations: int, appended_restrictions: int} */
    public static function rebuild(string $baseline, string $candidate, string $today): array
    {
        self::assertCalendarDay($today);
        LegalRegistry::parse($baseline);
        LegalRegistry::parse($candidate);
        if ($candidate !== $baseline) {
            throw new LegalArchiveException('history_rebuild_changed', 'a rebuild keeps the published registry bytes');
        }
        foreach (self::decode($candidate)['documents'] as $document) {
            foreach ($document['activations'] as $activation) {
                self::assertNotFuture($activation['effective_from'], $today);
            }
        }

        return ['appended_versions' => 0, 'appended_activations' => 0, 'appended_restrictions' => 0];
    }

    /** @return array<string, mixed> only ever called on bytes LegalRegistry has accepted */
    private static function decode(string $registry): array
    {
        return json_decode($registry, true, 64, JSON_THROW_ON_ERROR);
    }

    /** H1. Also guarantees that both document lists align by position. */
    private static function assertSameSurfaces(array $old, array $new): void
    {
        if ($old['format'] !== $new['format'] || $old['hash_algorithm'] !== $new['hash_algorithm']
            || array_column($old['documents'], 'key') !== array_column($new['documents'], 'key')
            || array_column($old['documents'], 'surface') !== array_column($new['documents'], 'surface')) {
            throw new LegalArchiveException('history_surface', 'format, hash algorithm, documents or surfaces differ');
        }
    }

    /**
     * The records appended to an exact prefix (H2–H4).
     *
     * @return list<array<string, mixed>>
     */
    private static function appendedTo(array $old, array $new, string $reason, string $key): array
    {
        if (array_slice($new, 0, count($old)) !== $old) {
            throw new LegalArchiveException($reason, "$key: published records were changed, removed or reordered");
        }

        return array_slice($new, count($old));
    }

    private static function assertPublicationDay(string $publicationDate, string $today): void
    {
        self::assertCalendarDay($publicationDate);
        self::assertCalendarDay($today);
        if ($publicationDate !== $today) {
            throw new LegalArchiveException('history_date_not_today', 'the publication date is not today in Europe/Moscow');
        }
    }

    private static function assertCalendarDay(string $value): void
    {
        if (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $m) !== 1
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new LegalArchiveException('history_date_invalid', 'not a calendar date');
        }
    }

    private static function assertNotFuture(string $effectiveFrom, string $today): void
    {
        if (strcmp($effectiveFrom, $today) > 0) {
            throw new LegalArchiveException('history_date_future', 'an activation is dated after today');
        }
    }

    private static function assertPublished(string $effectiveFrom, string $publicationDate): void
    {
        if ($effectiveFrom !== $publicationDate) {
            throw new LegalArchiveException('history_date_mismatch', 'a new activation is not dated on the publication date');
        }
    }
}
