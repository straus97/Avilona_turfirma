<?php
/**
 * NOV-PUBLIC-LEGAL-01 S1-B / Gate 1: consistency check of one publication ledger copy (publication ledger and
 * registry pin provenance). Offline preparation only; it is not wired into the release builder or any runtime.
 *
 * Pure: the inputs are the exact bytes of the record files, the exact bytes of the anchor, the retained head
 * hash, the identities (and, for small files, the bytes) of the supplied evidence and a caller-supplied
 * "does this GZIP evidence expand to that TAR identity" answer. No file, clock, configuration, environment,
 * network or process access, no writes and no includes; the caller provides App\Services\Legal\LegalRegistry
 * and LegalArchiveException. Nothing is generated: no record, anchor, head hash or pin.
 *
 * Record files are `NNNN-<TYPE>.json`, canonical ASCII/LF JSON (the registry's byte rules), chained by the
 * SHA-256 of the previous file; the first record names 64 zeros. Links use the closed relation names of
 * LINK_RULES, point only to earlier records of the same chain and have fixed target types.
 *
 * Suspension: every CORRECTION is material. It suspends the corrected record and every record that directly or
 * indirectly depends on it: by a link or, without one, by the lifecycle (a candidate's admission relies on every
 * earlier recorded non-publication, and so does the abandonment of an attempted candidate). Nothing restores a
 * suspended record, nothing clears a disputed baseline and a later record about an earlier attempt never moves
 * the baseline back; a record that would advance trust may not link to a suspended one.
 *
 * Limits of proof: this checks recorded relationships and byte identities. It does not establish who made a
 * record, that an approval, acceptance or observation actually happened, independent custody of the anchor and
 * retained head, provenance of a pin, actual publication or exposure, or legal approval. Lifecycle states are
 * recorded states only.
 */
declare(strict_types=1);

use App\Services\Legal\LegalArchiveException;
use App\Services\Legal\LegalRegistry;

/** A rejected ledger input: a fixed reason code and, where it applies, the sequence of the record. */
final class LegalLedgerException extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly ?int $sequence = null)
    {
        parent::__construct('legal ledger rejected: ' . $reason);
    }
}

final class LegalLedgerCheck
{
    public const DOMAINS = ['REAL', 'SYNTHETIC'];
    public const ROLES = ['owner', 'independent-reviewer', 'producer'];
    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';
    public const MAX_RECORDS = 9999;
    public const MAX_RECORD_BYTES = 262144;
    public const MAX_ANCHOR_BYTES = 4096;
    /** Evidence bytes handed to the check (registry, reports, listings); larger files are identity-only. */
    public const MAX_CONTENT_BYTES = 1048576;

    public const TYPES = [
        'ARTIFACT_APPROVAL', 'ACTIVATION_DECISION', 'RESTRICTION_DECISION', 'REGISTRY_PIN', 'PREPARED_BASELINE',
        'CANDIDATE', 'PACKAGE_VERIFICATION', 'EVIDENCE_ACCEPTANCE', 'PUBLICATION_AUTHORIZATION',
        'PUBLICATION_ATTEMPT', 'PUBLICATION', 'OUTCOME_UNCERTAIN', 'NOT_PUBLISHED', 'ABANDONMENT', 'CORRECTION',
    ];

    /** Closed relation set: relation => permitted target types. */
    public const RELATIONS = [
        'artifact_link_target' => ['ARTIFACT_APPROVAL'],
        'subject_artifact' => ['ARTIFACT_APPROVAL'],
        'constituent' => ['ARTIFACT_APPROVAL', 'ACTIVATION_DECISION', 'RESTRICTION_DECISION'],
        'registry_pin' => ['REGISTRY_PIN'],
        'baseline' => ['PREPARED_BASELINE', 'PUBLICATION'],
        'candidate' => ['CANDIDATE'],
        'package' => ['PACKAGE_VERIFICATION'],
        'evidence_acceptance' => ['EVIDENCE_ACCEPTANCE'],
        'publication_authorization' => ['PUBLICATION_AUTHORIZATION'],
        'attempt' => ['PUBLICATION_ATTEMPT'],
        'corrects' => self::TYPES,
    ];

    /** record type => relation => [minimum, maximum]; no other relation is permitted for that type. */
    public const LINK_RULES = [
        'ARTIFACT_APPROVAL' => ['artifact_link_target' => [0, LegalRegistry::MAX_LINKS]],
        'ACTIVATION_DECISION' => ['subject_artifact' => [1, 1]],
        'RESTRICTION_DECISION' => ['subject_artifact' => [1, 1]],
        'REGISTRY_PIN' => ['constituent' => [1, 4096]],
        'PREPARED_BASELINE' => ['registry_pin' => [1, 1]],
        'CANDIDATE' => ['registry_pin' => [1, 1], 'baseline' => [1, 1]],
        'PACKAGE_VERIFICATION' => ['candidate' => [1, 1]],
        'EVIDENCE_ACCEPTANCE' => ['package' => [1, 1]],
        'PUBLICATION_AUTHORIZATION' => ['evidence_acceptance' => [1, 1]],
        'PUBLICATION_ATTEMPT' => ['publication_authorization' => [1, 1]],
        'PUBLICATION' => ['attempt' => [1, 1]],
        'OUTCOME_UNCERTAIN' => ['attempt' => [1, 1]],
        'NOT_PUBLISHED' => ['attempt' => [1, 1]],
        'ABANDONMENT' => ['candidate' => [1, 1]],
        'CORRECTION' => ['corrects' => [1, 1]],
    ];

    /** Records that grant or advance trust: none of them may link to a suspended record. */
    private const ADVANCING = [
        'ARTIFACT_APPROVAL', 'ACTIVATION_DECISION', 'RESTRICTION_DECISION', 'REGISTRY_PIN', 'PREPARED_BASELINE',
        'CANDIDATE', 'PACKAGE_VERIFICATION', 'EVIDENCE_ACCEPTANCE', 'PUBLICATION_AUTHORIZATION',
        'PUBLICATION_ATTEMPT',
    ];

    /** record type => role that must be recorded in provenance.accepted_by_role. */
    private const ACCEPTED_BY = [
        'ARTIFACT_APPROVAL' => 'owner',
        'ACTIVATION_DECISION' => 'owner',
        'RESTRICTION_DECISION' => 'owner',
        'PUBLICATION_AUTHORIZATION' => 'owner',
        'REGISTRY_PIN' => 'independent-reviewer',
        'PREPARED_BASELINE' => 'independent-reviewer',
        'EVIDENCE_ACCEPTANCE' => 'independent-reviewer',
        'PUBLICATION' => 'independent-reviewer',
    ];

    /** Record types whose provenance must say what the identity was compared with. */
    private const COMPARED = ['REGISTRY_PIN', 'PREPARED_BASELINE', 'PACKAGE_VERIFICATION', 'PUBLICATION'];

    private const ENVELOPE_FIELDS = ['record_id', 'sequence', 'record_type', 'domain', 'previous_record_sha256',
        'recorded_date', 'recorded_by_role', 'links', 'evidence', 'identity', 'provenance'];
    private const PROVENANCE_FIELDS = ['origin', 'derived_by_role', 'method', 'source', 'compared_with',
        'accepted_by_role'];
    private const ANCHOR_FIELDS = ['domain', 'sequence', 'record_id', 'head_sha256'];

    private const VERIFIER_COMMANDS = ['FIRST_ACTIVATION' => 'first-activation', 'UPDATE' => 'update',
        'REBUILD' => 'rebuild'];
    /** The files the candidate verifier reports about itself (scripts/release/verify-legal-candidate.php). */
    private const VERIFIER_TOOLS = ['scripts/release/verify-legal-candidate.php',
        'scripts/release/legal-history-check.php', 'scripts/release/legal-package-check.php',
        'scripts/release/read-tar.php', 'app/Services/Legal/LegalArchiveException.php',
        'app/Services/Legal/LegalFragment.php', 'app/Services/Legal/LegalRegistry.php'];
    /** The builder and its ACTIVE legal stage; a package verification lists them and the verifier's files. */
    private const BUILD_TOOLS = ['scripts/release/build-public-package.php', 'scripts/release/legal-build-stage.php'];
    private const PACKAGE_PREFIX = 'avilona-public-';

    private const ID_PATTERN = '~^[A-Za-z0-9](?:[A-Za-z0-9._:/-]{0,126}[A-Za-z0-9])?$~D';
    private const TEXT_PATTERN = '/^[\x21-\x7E](?:[\x20-\x7E]{0,510}[\x21-\x7E])?$/D';
    private const SHA256_PATTERN = '/^[0-9a-f]{64}$/D';
    private const GIT_ID_PATTERN = '/^[0-9a-f]{40}(?:[0-9a-f]{24})?$/D';
    private const FILE_PATTERN = '/^(?!(?:CON|PRN|AUX|NUL|COM[0-9]|LPT[0-9])(?:\.|$))[A-Za-z0-9](?:[A-Za-z0-9._-]{0,126}[A-Za-z0-9_-])?$/Di';
    private const LABEL_PATTERN = '/^[A-Za-z0-9](?:[A-Za-z0-9._-]{0,62}[A-Za-z0-9])?$/D';
    private const TOOL_PATH_PATTERN = '~^(?!.*\.\.)[A-Za-z0-9_](?:[A-Za-z0-9._/-]{0,198}[A-Za-z0-9_])?$~D';
    private const UTC_PATTERN = '/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D';

    /** @var array<string, array<string, mixed>> record id => applied record, in chain order */
    private array $records = [];
    /** @var array<string, true> lower-cased id of every record of the chain */
    private array $chainIds = [];
    /** @var array<string, array<string, list<string>>> record id => relation => target ids */
    private array $links = [];
    /** @var array<string, list<string>> record id => ids of the records linking to or relying on it (no corrections) */
    private array $dependents = [];
    /** @var array<string, true> */
    private array $suspended = [];
    /** @var array<string, true> supplied evidence names referenced by some record */
    private array $referenced = [];
    /** @var array<string, list<string>> candidate id => abandonment ids */
    private array $abandoned = [];
    /** @var array<string, string> candidate id => attempt id */
    private array $attempts = [];
    /** @var array<string, list<string>> candidate id => authorization ids */
    private array $authorizations = [];
    private ?string $latestCandidate = null;
    private ?string $publication = null;
    private bool $disputed = false;
    private int $sequence = 0;

    /**
     * @param array<string, array{bytes: int, sha256: string, content: ?string}> $evidence
     * @param callable(string, string, int): bool $gzipExpandsTo
     */
    private function __construct(
        private readonly string $domain,
        private readonly array $evidence,
        private $gzipExpandsTo,
    ) {
    }

    /**
     * Check a whole chain. Any violation throws; there is no partial result.
     *
     * @param array<string, string> $records record file name => exact bytes
     * @param array<string, array{bytes: int, sha256: string, content: ?string}> $evidence file name => identity
     * @param callable(string $name, string $sha256, int $bytes): bool $gzipExpandsTo
     * @return array{records: int, recorded_states: array<string, mixed>}
     */
    public static function check(
        string $domain,
        array $records,
        string $anchor,
        string $retainedHeadSha256,
        array $evidence,
        callable $gzipExpandsTo,
    ): array {
        if (! in_array($domain, self::DOMAINS, true)) {
            throw new LegalLedgerException('ledger_domain');
        }
        if (! self::matches(self::SHA256_PATTERN, $retainedHeadSha256)) {
            throw new LegalLedgerException('ledger_head_format');
        }
        [$chain, $head] = self::chain($domain, $records);
        self::anchor($domain, $anchor, $chain, $head, $retainedHeadSha256);

        $check = new self($domain, $evidence, $gzipExpandsTo);
        foreach ($chain as $record) {
            $id = strtolower($record['record_id']);
            if (isset($check->chainIds[$id])) {
                throw new LegalLedgerException('ledger_record_id_duplicate', $record['sequence']);
            }
            $check->chainIds[$id] = true;
        }
        foreach ($chain as $record) {
            $check->apply($record);
        }
        if (array_diff_key($evidence, $check->referenced) !== []) {
            throw new LegalLedgerException('ledger_evidence_unreferenced');
        }

        return ['records' => count($chain), 'recorded_states' => $check->states()];
    }

    /**
     * Exact canonical ASCII/LF JSON: printable ASCII and LF, exactly one final LF, and byte-identical to the
     * pretty-printed re-encoding, which rejects repeated member names and any alternative spelling.
     *
     * @return array<mixed>
     */
    public static function decodeCanonical(string $raw, int $maxBytes, string $what, ?int $sequence = null): array
    {
        $length = strlen($raw);
        if ($length === 0 || $length > $maxBytes) {
            throw new LegalLedgerException($what . '_size', $sequence);
        }
        if (preg_match('/[^\x20-\x7E\n]/', $raw) !== 0 || ! str_ends_with($raw, "\n") || str_ends_with($raw, "\n\n")) {
            throw new LegalLedgerException($what . '_encoding', $sequence);
        }
        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            $canonical = json_encode($decoded,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        } catch (JsonException) {
            throw new LegalLedgerException($what . '_json', $sequence);
        }
        if (! is_array($decoded) || ! hash_equals($canonical, $raw)) {
            throw new LegalLedgerException($what . '_noncanonical', $sequence);
        }

        return $decoded;
    }

    // ------------------------------------------------------------------------------------- chain and anchor

    /**
     * File names, contiguous sequence, canonical bytes, envelope and previous-record hashes.
     *
     * @return array{0: list<array<string, mixed>>, 1: string} decoded records in order and the last file's hash
     */
    private static function chain(string $domain, array $records): array
    {
        if ($records === []) {
            throw new LegalLedgerException('ledger_chain_empty');
        }
        if (count($records) > self::MAX_RECORDS) {
            throw new LegalLedgerException('ledger_chain_limit');
        }
        $ordered = [];
        foreach ($records as $name => $bytes) {
            if (preg_match('/^([0-9]{4})-([A-Z_]+)\.json$/D', (string) $name, $m) !== 1
                || ! in_array($m[2], self::TYPES, true) || ! is_string($bytes)) {
                throw new LegalLedgerException('ledger_file_name');
            }
            $sequence = (int) $m[1];
            if (isset($ordered[$sequence])) {
                throw new LegalLedgerException('ledger_sequence_duplicate', $sequence);
            }
            $ordered[$sequence] = [$m[2], $bytes];
        }
        ksort($ordered);

        $chain = [];
        $previous = self::GENESIS;
        foreach ($ordered as $sequence => [$type, $bytes]) {
            if ($sequence !== count($chain) + 1) {
                throw new LegalLedgerException('ledger_sequence_gap', count($chain) + 1);
            }
            $record = self::decodeCanonical($bytes, self::MAX_RECORD_BYTES, 'ledger_record', $sequence);
            self::envelope($domain, $record, $sequence, $type);
            if ($record['previous_record_sha256'] !== $previous) {
                throw new LegalLedgerException('ledger_chain_broken', $sequence);
            }
            $previous = hash('sha256', $bytes);
            $chain[] = $record;
        }

        return [$chain, $previous];
    }

    private static function envelope(string $domain, array $record, int $sequence, string $type): void
    {
        $reject = static fn (string $reason): LegalLedgerException => new LegalLedgerException($reason, $sequence);
        if (array_keys($record) !== self::ENVELOPE_FIELDS) {
            throw $reject('ledger_record_fields');
        }
        if ($record['sequence'] !== $sequence || $record['record_type'] !== $type) {
            throw $reject('ledger_record_name_mismatch');
        }
        if ($record['domain'] !== $domain) {
            throw $reject('ledger_domain_mismatch');
        }
        $id = $record['record_id'];
        if (! is_string($id) || ! self::matches(self::ID_PATTERN, $id)) {
            throw $reject('ledger_record_id');
        }
        // Synthetic and real identifiers never look alike.
        if ($domain === 'SYNTHETIC' ? ! str_starts_with($id, 'SYN-') : str_starts_with(strtoupper($id), 'SYN')) {
            throw $reject('ledger_record_id_domain');
        }
        if (! is_string($record['previous_record_sha256'])
            || ! self::matches(self::SHA256_PATTERN, $record['previous_record_sha256'])) {
            throw $reject('ledger_previous_hash');
        }
        if (! self::isDate($record['recorded_date'])) {
            throw $reject('ledger_recorded_date');
        }
        if (! in_array($record['recorded_by_role'], self::ROLES, true)) {
            throw $reject('ledger_role');
        }
        if (! is_array($record['links']) || ! array_is_list($record['links'])
            || ! is_array($record['evidence']) || ! array_is_list($record['evidence'])
            || ! is_array($record['identity'])) {
            throw $reject('ledger_field_type');
        }
        $provenance = $record['provenance'];
        if (! is_array($provenance) || array_keys($provenance) !== self::PROVENANCE_FIELDS) {
            throw $reject('ledger_provenance_fields');
        }
        foreach (['origin', 'method', 'source'] as $field) {
            if (! self::isText($provenance[$field])) {
                throw $reject('ledger_provenance_value');
            }
        }
        if (! in_array($provenance['derived_by_role'], self::ROLES, true)
            || ($provenance['accepted_by_role'] !== null && ! in_array($provenance['accepted_by_role'], self::ROLES, true))) {
            throw $reject('ledger_role');
        }
        if ($provenance['compared_with'] !== null && ! self::isText($provenance['compared_with'])) {
            throw $reject('ledger_provenance_value');
        }
    }

    /** The anchor and the separately retained head must both name exactly the last record. */
    private static function anchor(string $domain, string $raw, array $chain, string $head, string $retained): void
    {
        $anchor = self::decodeCanonical($raw, self::MAX_ANCHOR_BYTES, 'ledger_anchor');
        if (array_keys($anchor) !== self::ANCHOR_FIELDS) {
            throw new LegalLedgerException('ledger_anchor_fields');
        }
        if ($anchor['domain'] !== $domain) {
            throw new LegalLedgerException('ledger_anchor_domain');
        }
        if ($anchor['sequence'] !== count($chain)) {
            throw new LegalLedgerException('ledger_anchor_sequence');
        }
        if ($anchor['record_id'] !== $chain[count($chain) - 1]['record_id']) {
            throw new LegalLedgerException('ledger_anchor_record');
        }
        if ($anchor['head_sha256'] !== $head) {
            throw new LegalLedgerException('ledger_anchor_head');
        }
        if (! hash_equals($retained, $head)) {
            throw new LegalLedgerException('ledger_head_mismatch');
        }
    }

    // ------------------------------------------------------------------------------------- records

    private function apply(array $record): void
    {
        $this->sequence = $record['sequence'];
        $id = $record['record_id'];
        $type = $record['record_type'];

        if ($type === 'CANDIDATE') {
            $this->assertNotBlocked();
        }
        $links = $this->links($record);
        $this->evidenceEntries($record);
        $this->roles($record);
        if (in_array($type, self::ADVANCING, true) && $this->anySuspended($links)) {
            $this->fail('ledger_link_suspended');
        }

        match ($type) {
            'ARTIFACT_APPROVAL' => $this->artifactApproval($record, $links),
            'ACTIVATION_DECISION', 'RESTRICTION_DECISION' => $this->decision($record, $links),
            'REGISTRY_PIN' => $this->registryPin($record, $links),
            'PREPARED_BASELINE' => $this->preparedBaseline($record, $links),
            'CANDIDATE' => $this->candidate($record, $links),
            'PACKAGE_VERIFICATION' => $this->packageVerification($record, $links),
            'EVIDENCE_ACCEPTANCE' => $this->evidenceAcceptance($record, $links),
            'PUBLICATION_AUTHORIZATION' => $this->publicationAuthorization($record, $links),
            'PUBLICATION_ATTEMPT' => $this->publicationAttempt($record, $links),
            'PUBLICATION' => $this->publication($record, $links),
            'OUTCOME_UNCERTAIN' => $this->outcomeUncertain($record, $links),
            'NOT_PUBLISHED' => $this->notPublished($record, $links),
            'ABANDONMENT' => $this->abandonment($record, $links),
            'CORRECTION' => $this->correction($record, $links),
        };

        $this->records[$id] = $record;
        $this->links[$id] = $links;
        foreach ($links as $relation => $targets) {
            if ($relation === 'corrects') {
                continue;
            }
            foreach ($targets as $target) {
                $this->dependents[$target][] = $id;
            }
        }
        // A publication recorded on a suspended chain can never become a trusted baseline.
        if ($type === 'PUBLICATION') {
            // A late record about an attempt older than the baseline's is history only: the baseline never moves
            // back. It can only follow a suspended non-publication, so that baseline is already disputed.
            if ($this->publication === null || $this->attemptSequence($id) > $this->attemptSequence($this->publication)) {
                $this->publication = $id;
            }
            if ($this->anySuspended($links)) {
                $this->suspended[$id] = true;
                $this->disputed = true;
            }
        }
    }

    /** @return array<string, list<string>> relation => target record ids */
    private function links(array $record): array
    {
        $rules = self::LINK_RULES[$record['record_type']];
        $found = [];
        foreach ($record['links'] as $link) {
            if (! is_array($link) || array_keys($link) !== ['relation', 'record_id']) {
                $this->fail('ledger_link_fields');
            }
            ['relation' => $relation, 'record_id' => $target] = $link;
            if (! is_string($relation) || ! isset(self::RELATIONS[$relation])) {
                $this->fail('ledger_relation_unknown');
            }
            if (! isset($rules[$relation])) {
                $this->fail('ledger_relation_not_permitted');
            }
            if (! is_string($target) || ! self::matches(self::ID_PATTERN, $target)) {
                $this->fail('ledger_link_fields');
            }
            if (! isset($this->records[$target])) {
                $foreign = $this->domain === 'SYNTHETIC'
                    ? ! str_starts_with($target, 'SYN-') : str_starts_with(strtoupper($target), 'SYN');
                $this->fail($foreign ? 'ledger_link_cross_domain'
                    : (isset($this->chainIds[strtolower($target)]) ? 'ledger_link_forward' : 'ledger_link_unknown'));
            }
            if (! in_array($this->records[$target]['record_type'], self::RELATIONS[$relation], true)) {
                $this->fail('ledger_link_type');
            }
            if (in_array($target, $found[$relation] ?? [], true)) {
                $this->fail('ledger_link_duplicate');
            }
            $found[$relation][] = $target;
        }
        foreach ($rules as $relation => [$minimum, $maximum]) {
            $count = count($found[$relation] ?? []);
            if ($count < $minimum) {
                $this->fail('ledger_link_missing');
            }
            if ($count > $maximum) {
                $this->fail('ledger_link_excess');
            }
        }

        return $found;
    }

    /** Every listed evidence file must be supplied with exactly the listed size and hash. */
    private function evidenceEntries(array $record): void
    {
        $names = [];
        foreach ($record['evidence'] as $entry) {
            if (! is_array($entry) || array_keys($entry) !== ['file', 'bytes', 'sha256']
                || ! is_string($entry['file']) || ! self::matches(self::FILE_PATTERN, $entry['file'])
                || ! self::isSize($entry['bytes']) || ! $this->isSha($entry['sha256'])) {
                $this->fail('ledger_evidence_fields');
            }
            $name = $entry['file'];
            if (isset($names[strtolower($name)])) {
                $this->fail('ledger_evidence_duplicate');
            }
            $names[strtolower($name)] = true;
            if (! isset($this->evidence[$name])) {
                $this->fail('ledger_evidence_missing');
            }
            if ($this->evidence[$name]['bytes'] !== $entry['bytes'] || $this->evidence[$name]['sha256'] !== $entry['sha256']) {
                $this->fail('ledger_evidence_mismatch');
            }
            $this->referenced[$name] = true;
        }
        if ($names === [] && ! in_array($record['record_type'], ['CANDIDATE', 'PUBLICATION_ATTEMPT'], true)) {
            $this->fail('ledger_evidence_required');
        }
    }

    private function roles(array $record): void
    {
        $type = $record['record_type'];
        // The owner performs real ledger operations, records corrections and accepts a prepared baseline.
        if (($this->domain === 'REAL' || $type === 'CORRECTION' || $type === 'PREPARED_BASELINE')
            && $record['recorded_by_role'] !== 'owner') {
            $this->fail('ledger_recorded_by_role');
        }
        $provenance = $record['provenance'];
        $acceptor = self::ACCEPTED_BY[$type] ?? null;
        if ($acceptor !== null) {
            if ($provenance['accepted_by_role'] !== $acceptor) {
                $this->fail('ledger_acceptance_role');
            }
            if ($acceptor === 'independent-reviewer' && $provenance['derived_by_role'] === $acceptor) {
                $this->fail('ledger_self_acceptance');
            }
        }
        if (in_array($type, self::COMPARED, true) && $provenance['compared_with'] === null) {
            $this->fail('ledger_comparison_missing');
        }
    }

    private function artifactApproval(array $record, array $links): void
    {
        $identity = $record['identity'];
        $withMaster = array_key_exists('source_master', $identity);
        $this->fields($identity, $withMaster
            ? ['document_key', 'version_id', 'public_artifact', 'source_master', 'links']
            : ['document_key', 'version_id', 'public_artifact', 'links']);
        $key = $identity['document_key'];
        $version = $identity['version_id'];
        if (! in_array($key, LegalRegistry::DOCUMENT_KEYS, true)
            || ! is_string($version) || ! self::matches('/^rev-[0-9]{4}$/D', $version)) {
            $this->fail('ledger_artifact_document');
        }
        $public = $identity['public_artifact'];
        $this->fields($public, ['content_type', 'bytes', 'sha256']);
        $type = $key === 'inquiry-consent-text' ? LegalRegistry::CONTENT_HTML : LegalRegistry::CONTENT_PDF;
        if ($public['content_type'] !== $type || ! self::isSize($public['bytes']) || ! $this->isSha($public['sha256'])) {
            $this->fail('ledger_artifact_identity');
        }
        // The exact public bytes must be supplied. A source master is a reference only and never stands in.
        $this->evidenceFor($record, $public['sha256'], $public['bytes'], 'ledger_artifact_evidence_missing');
        if ($withMaster) {
            $master = $identity['source_master'];
            $this->fields($master, ['reference', 'sha256']);
            if (! self::isText($master['reference']) || ($master['sha256'] !== null && ! $this->isSha($master['sha256']))) {
                $this->fail('ledger_source_master');
            }
        }

        $targets = [];
        if (! is_array($identity['links']) || ! array_is_list($identity['links'])
            || ($type === LegalRegistry::CONTENT_PDF && $identity['links'] !== [])) {
            $this->fail('ledger_artifact_links');
        }
        $placeholders = [];
        foreach ($identity['links'] as $link) {
            $this->fields($link, ['placeholder', 'document_key', 'version_id']);
            if (! is_string($link['placeholder']) || ! self::matches(LegalRegistry::PLACEHOLDER_PATTERN, $link['placeholder'])
                || isset($placeholders[$link['placeholder']])) {
                $this->fail('ledger_artifact_links');
            }
            $placeholders[$link['placeholder']] = true;
            $matched = null;
            foreach ($links['artifact_link_target'] ?? [] as $target) {
                $other = $this->records[$target]['identity'];
                if ($other['document_key'] === $link['document_key'] && $other['version_id'] === $link['version_id']) {
                    $matched = $target;
                }
            }
            if ($matched === null) {
                $this->fail('ledger_artifact_link_unapproved');
            }
            $targets[$matched] = true;
        }
        if (count($targets) !== count($links['artifact_link_target'] ?? [])) {
            $this->fail('ledger_artifact_links');
        }

        foreach ($this->records as $id => $other) {
            if ($other['record_type'] === 'ARTIFACT_APPROVAL' && ! isset($this->suspended[$id])
                && $other['identity']['document_key'] === $key && $other['identity']['version_id'] === $version) {
                $this->fail('ledger_artifact_duplicate');
            }
        }
    }

    /** ACTIVATION_DECISION and RESTRICTION_DECISION. */
    private function decision(array $record, array $links): void
    {
        $identity = $record['identity'];
        $activation = $record['record_type'] === 'ACTIVATION_DECISION';
        $this->fields($identity, $activation
            ? ['document_key', 'version_id', 'reference', 'effective_from']
            : ['document_key', 'version_id', 'reference']);
        // The registry cites the decision by this record's id.
        if ($identity['reference'] !== $record['record_id']) {
            $this->fail('ledger_decision_reference');
        }
        if ($activation && ! self::isDate($identity['effective_from'])) {
            $this->fail('ledger_effective_from');
        }
        $artifact = $this->records[$links['subject_artifact'][0]]['identity'];
        if ($artifact['document_key'] !== $identity['document_key'] || $artifact['version_id'] !== $identity['version_id']) {
            $this->fail('ledger_decision_artifact');
        }
    }

    /**
     * The registry bytes are evidence of the pin record; every artifact, activation and restriction in them must
     * be an earlier record named as a constituent, and there is no other constituent.
     */
    private function registryPin(array $record, array $links): void
    {
        $identity = $record['identity'];
        $this->fields($identity, ['state', 'registry_sha256', 'registry_bytes', 'commit']);
        if (! in_array($identity['state'], ['PREPARED', 'ACTIVE'], true) || ! $this->isSha($identity['registry_sha256'])
            || ! self::isSize($identity['registry_bytes']) || ! $this->isGitId($identity['commit'])) {
            $this->fail('ledger_pin_identity');
        }
        $name = $this->evidenceFor($record, $identity['registry_sha256'], $identity['registry_bytes'],
            'ledger_registry_evidence_missing');
        $review = array_filter($record['evidence'],
            static fn (array $e): bool => $e['sha256'] !== $identity['registry_sha256']);
        if ($review === []) {
            $this->fail('ledger_review_evidence_missing');
        }
        $raw = $this->content($name);
        try {
            $registry = $identity['state'] === 'PREPARED' ? LegalRegistry::parsePrepared($raw) : LegalRegistry::parse($raw);
        } catch (LegalArchiveException $e) {
            $this->fail($e->reason);
        }
        $restrictions = [];
        foreach (json_decode($raw, true, 64, JSON_THROW_ON_ERROR)['documents'] as $document) {
            $restrictions[$document['key']] = $document['restrictions'];
        }

        $constituents = array_fill_keys($links['constituent'], true);
        $used = [];
        $cite = function (string $reference, string $type, array $expected, string $unrecorded, string $mismatch)
        use ($constituents, &$used): void {
            if (! isset($constituents[$reference]) || $this->records[$reference]['record_type'] !== $type) {
                $this->fail($unrecorded);
            }
            $actual = $this->records[$reference]['identity'];
            foreach ($expected as $field => $value) {
                if (($actual[$field] ?? null) !== $value) {
                    $this->fail($mismatch);
                }
            }
            $used[$reference] = true;
        };
        foreach ($registry->documentKeys() as $key) {
            foreach ($registry->versions($key) as $version) {
                $cite($version['approval_reference'], 'ARTIFACT_APPROVAL', [
                    'document_key' => $key,
                    'version_id' => $version['version_id'],
                    'public_artifact' => ['content_type' => $version['content_type'], 'bytes' => $version['bytes'],
                        'sha256' => $version['sha256']],
                    'links' => $version['links'],
                ], 'ledger_registry_unapproved_artifact', 'ledger_registry_artifact_mismatch');
            }
            foreach ($registry->activations($key) as $activation) {
                $cite($activation['reference'], 'ACTIVATION_DECISION', ['document_key' => $key,
                    'version_id' => $activation['version_id'], 'effective_from' => $activation['effective_from']],
                    'ledger_registry_unrecorded_activation', 'ledger_registry_activation_mismatch');
            }
            foreach ($restrictions[$key] as $restriction) {
                $cite($restriction['reference'], 'RESTRICTION_DECISION',
                    ['document_key' => $key, 'version_id' => $restriction['version_id']],
                    'ledger_registry_unrecorded_restriction', 'ledger_registry_restriction_mismatch');
            }
        }
        if (array_diff_key($constituents, $used) !== []) {
            $this->fail('ledger_registry_extra_constituent');
        }
    }

    private function preparedBaseline(array $record, array $links): void
    {
        $identity = $record['identity'];
        $this->fields($identity, ['commit', 'tree', 'tar_sha256', 'tar_bytes', 'prefix', 'producer',
            'verifier_report_sha256']);
        $this->fields($identity['producer'], ['blob_id', 'sha256']);
        if (! $this->isGitId($identity['commit']) || ! $this->isGitId($identity['tree'])
            || ! $this->isSha($identity['tar_sha256']) || ! self::isSize($identity['tar_bytes'])
            || ! is_string($identity['prefix']) || ! self::matches('~^[A-Za-z0-9][A-Za-z0-9._-]{0,126}/$~D', $identity['prefix'])
            || ! $this->isGitId($identity['producer']['blob_id']) || ! $this->isSha($identity['producer']['sha256'])
            || ! $this->isSha($identity['verifier_report_sha256'])) {
            $this->fail('ledger_baseline_identity');
        }
        $pin = $this->records[$links['registry_pin'][0]]['identity'];
        if ($pin['state'] !== 'PREPARED') {
            $this->fail('ledger_pin_state');
        }
        // A PREPARED pin names the isolated evidence-repository commit of its baseline, not the application's.
        if ($pin['commit'] !== $identity['commit']) {
            $this->fail('ledger_pin_commit');
        }
        $this->evidenceFor($record, $identity['tar_sha256'], $identity['tar_bytes'], 'ledger_tar_evidence_missing');
        $report = $this->verifierReport($record, $identity['verifier_report_sha256'], 'prepared');
        $this->reportSide($report, 'candidate', 'PREPARED', $identity['commit'], $identity['tar_sha256'],
            $pin['registry_sha256']);
    }

    private function candidate(array $record, array $links): void
    {
        $identity = $record['identity'];
        $kind = $identity['kind'] ?? null;
        if (! is_string($kind) || ! isset(self::VERIFIER_COMMANDS[$kind])) {
            $this->fail('ledger_candidate_kind');
        }
        // A rebuild has no publication date at all.
        $this->fields($identity, $kind === 'REBUILD'
            ? ['kind', 'commit', 'tree'] : ['kind', 'commit', 'tree', 'publication_date']);
        if (! $this->isGitId($identity['commit']) || ! $this->isGitId($identity['tree'])
            || ($kind !== 'REBUILD' && ! self::isDate($identity['publication_date']))) {
            $this->fail('ledger_candidate_identity');
        }
        $pin = $this->records[$links['registry_pin'][0]]['identity'];
        if ($pin['state'] !== 'ACTIVE') {
            $this->fail('ledger_pin_state');
        }
        if ($pin['commit'] !== $identity['commit']) {
            $this->fail('ledger_pin_commit');
        }
        $baseline = $links['baseline'][0];
        $baselineType = $this->records[$baseline]['record_type'];
        if ($kind === 'FIRST_ACTIVATION') {
            if ($this->publication !== null) {
                $this->fail('ledger_first_activation_after_publication');
            }
            if ($baselineType !== 'PREPARED_BASELINE') {
                $this->fail('ledger_baseline_kind');
            }
        } else {
            if ($baselineType !== 'PUBLICATION') {
                $this->fail('ledger_baseline_kind');
            }
            if ($baseline !== $this->publication) {
                $this->fail('ledger_baseline_not_current');
            }
            $published = $this->baselineIdentity($baseline)['registry_sha256'];
            if ($kind === 'REBUILD' && $pin['registry_sha256'] !== $published) {
                $this->fail('ledger_rebuild_registry_changed');
            }
            if ($kind === 'UPDATE' && $pin['registry_sha256'] === $published) {
                $this->fail('ledger_update_registry_unchanged');
            }
        }
        // Admission relies on every earlier attempt being settled.
        foreach ($this->attempts as $attempt) {
            $this->relyOnNonPublication($record['record_id'], $attempt);
        }
        $this->latestCandidate = $record['record_id'];
    }

    private function packageVerification(array $record, array $links): void
    {
        $candidateId = $links['candidate'][0];
        $this->assertOpen($candidateId);
        $identity = $record['identity'];
        $this->fields($identity, ['tar_sha256', 'tar_bytes', 'gzip_sha256', 'gzip_bytes', 'prefix', 'listing_sha256',
            'checksum_sha256', 'build_output_sha256', 'verifier_report_sha256', 'tools', 'php_version', 'git_version']);
        foreach (['tar_sha256', 'gzip_sha256', 'listing_sha256', 'checksum_sha256', 'build_output_sha256',
            'verifier_report_sha256'] as $field) {
            if (! $this->isSha($identity[$field])) {
                $this->fail('ledger_package_identity');
            }
        }
        $candidate = $this->records[$candidateId]['identity'];
        $short = substr($candidate['commit'], 0, 12);
        if (! self::isSize($identity['tar_bytes']) || ! self::isSize($identity['gzip_bytes'])
            || $identity['prefix'] !== self::PACKAGE_PREFIX . "$short/"
            || ! self::isText($identity['php_version']) || ! self::isText($identity['git_version'])) {
            $this->fail('ledger_package_identity');
        }
        $tools = $this->tools($identity['tools']);

        if ($this->live($candidateId, 'PACKAGE_VERIFICATION') !== []) {
            $this->fail('ledger_package_duplicate');
        }
        // Re-verification after a correction concerns the same package; a changed package is a new candidate.
        foreach ($this->linkedFrom($candidateId, 'PACKAGE_VERIFICATION') as $earlier) {
            if ($this->records[$earlier]['identity']['gzip_sha256'] !== $identity['gzip_sha256']) {
                $this->fail('ledger_package_changed');
            }
        }

        $pin = $this->records[$this->links[$candidateId]['registry_pin'][0]]['identity'];
        $gzip = $this->evidenceFor($record, $identity['gzip_sha256'], $identity['gzip_bytes'], 'ledger_gzip_evidence_missing');
        if (($this->gzipExpandsTo)($gzip, $identity['tar_sha256'], $identity['tar_bytes']) !== true) {
            $this->fail('ledger_gzip_tar_mismatch');
        }

        $listing = $this->content($this->evidenceFor($record, $identity['listing_sha256'], null, 'ledger_listing_missing'));
        $expected = '/\Acommit ' . $candidate['commit'] . '\r?\nfiles [0-9]+\r?\nlegal_archive ACTIVE\r?\n'
            . 'legal_registry_sha256 ' . $pin['registry_sha256'] . '\r?\n/';
        if (! self::matches($expected, $listing)) {
            $this->fail('ledger_listing_mismatch');
        }
        $checksum = $this->content($this->evidenceFor($record, $identity['checksum_sha256'], null, 'ledger_checksum_missing'));
        if ($checksum !== $identity['gzip_sha256'] . '  ' . self::PACKAGE_PREFIX . "$short.tar.gz\n") {
            $this->fail('ledger_checksum_mismatch');
        }
        // The builder's success line must agree with the earlier pin; it is never a source of the pin.
        $output = $this->content($this->evidenceFor($record, $identity['build_output_sha256'], null,
            'ledger_build_output_missing'));
        $success = '/^OK commit=' . $candidate['commit'] . ' files=[0-9]+ bytes=' . $identity['gzip_bytes']
            . ' sha256=' . $identity['gzip_sha256'] . ' legal_archive=ACTIVE legal_registry_sha256='
            . $pin['registry_sha256'] . '\r?$/m';
        if (! self::matches($success, $output)) {
            $this->fail('ledger_build_output_mismatch');
        }

        $kind = $candidate['kind'];
        $report = $this->verifierReport($record, $identity['verifier_report_sha256'], self::VERIFIER_COMMANDS[$kind]);
        $this->reportSide($report, 'candidate', 'ACTIVE', $candidate['commit'], $identity['tar_sha256'],
            $pin['registry_sha256']);
        $baseline = $this->baselineIdentity($this->links[$candidateId]['baseline'][0]);
        $this->reportSide($report, 'baseline', $kind === 'FIRST_ACTIVATION' ? 'PREPARED' : 'ACTIVE',
            $baseline['commit'], $baseline['tar_sha256'], $baseline['registry_sha256']);
        $date = $candidate['publication_date'] ?? null;
        if ($date !== null && ($report['publication_date'] !== $date || $report['moscow_date'] !== $date)) {
            $this->fail('ledger_report_mismatch');
        }
        // Every file the verifier reports about itself is listed here with the same hash.
        foreach ($report['tools']['sha256'] as $path => $hash) {
            if (($tools[$path] ?? null) !== $hash) {
                $this->fail('ledger_tool_mismatch');
            }
        }
        // php_version is the runtime of that verifier run.
        if ($report['tools']['php'] !== $identity['php_version']) {
            $this->fail('ledger_php_mismatch');
        }
    }

    private function evidenceAcceptance(array $record, array $links): void
    {
        $package = $links['package'][0];
        $this->assertOpen($this->links[$package]['candidate'][0]);
        $identity = $record['identity'];
        $this->fields($identity, ['result', 'limitations', 'gzip_sha256']);
        if (! in_array($identity['result'], ['accepted', 'rejected'], true) || ! self::isText($identity['limitations'])) {
            $this->fail('ledger_acceptance_identity');
        }
        if ($identity['gzip_sha256'] !== $this->records[$package]['identity']['gzip_sha256']) {
            $this->fail('ledger_acceptance_mismatch');
        }
        if ($this->live($package, 'EVIDENCE_ACCEPTANCE') !== []) {
            $this->fail('ledger_acceptance_duplicate');
        }
    }

    private function publicationAuthorization(array $record, array $links): void
    {
        $acceptance = $links['evidence_acceptance'][0];
        $candidateId = $this->links[$this->links[$acceptance]['package'][0]]['candidate'][0];
        $this->assertMayPublish($candidateId);
        $accepted = $this->records[$acceptance]['identity'];
        if ($accepted['result'] !== 'accepted') {
            $this->fail('ledger_evidence_rejected');
        }
        $identity = $record['identity'];
        $this->fields($identity, ['registry_sha256', 'gzip_sha256', 'authorization_date']);
        $pin = $this->records[$this->links[$candidateId]['registry_pin'][0]]['identity'];
        if ($identity['registry_sha256'] !== $pin['registry_sha256'] || $identity['gzip_sha256'] !== $accepted['gzip_sha256']) {
            $this->fail('ledger_authorization_mismatch');
        }
        // A rebuild authorization is dated by its decision and introduces no expiry.
        $planned = $this->records[$candidateId]['identity']['publication_date'] ?? null;
        if (! self::isDate($identity['authorization_date'])
            || ($planned !== null && $identity['authorization_date'] !== $planned)) {
            $this->fail('ledger_authorization_date');
        }
        foreach ($this->authorizations[$candidateId] ?? [] as $earlier) {
            if (! isset($this->suspended[$earlier])) {
                $this->fail('ledger_authorization_duplicate');
            }
        }
        $this->authorizations[$candidateId][] = $record['record_id'];
    }

    /** Written before any publication action; it needs both authorizations for the same package. */
    private function publicationAttempt(array $record, array $links): void
    {
        $authorization = $links['publication_authorization'][0];
        $acceptance = $this->links[$authorization]['evidence_acceptance'][0];
        $candidateId = $this->links[$this->links[$acceptance]['package'][0]]['candidate'][0];
        $this->assertMayPublish($candidateId);
        $identity = $record['identity'];
        $this->fields($identity, ['gzip_sha256', 'target', 'deployment_authorization']);
        $deployment = $identity['deployment_authorization'];
        $this->fields($deployment, ['reference', 'gzip_sha256', 'target', 'date']);
        if (! $this->isSha($identity['gzip_sha256'])
            || ! is_string($identity['target']) || ! self::matches(self::LABEL_PATTERN, $identity['target'])
            || ! is_string($deployment['reference']) || ! self::matches(self::ID_PATTERN, $deployment['reference'])) {
            $this->fail('ledger_attempt_identity');
        }
        if ($deployment['reference'] === $authorization) {
            $this->fail('ledger_deployment_not_separate');
        }
        if ($identity['gzip_sha256'] !== $this->records[$authorization]['identity']['gzip_sha256']
            || $deployment['gzip_sha256'] !== $identity['gzip_sha256'] || $deployment['target'] !== $identity['target']) {
            $this->fail('ledger_deployment_mismatch');
        }
        $planned = $this->records[$candidateId]['identity']['publication_date'] ?? null;
        if (! self::isDate($deployment['date']) || ($planned !== null && $deployment['date'] !== $planned)) {
            $this->fail('ledger_deployment_date');
        }
        $this->attempts[$candidateId] = $record['record_id'];
    }

    /** Independently accepted actual publication (recorded in accepted_by_role and the linked evidence). */
    private function publication(array $record, array $links): void
    {
        $attempt = $links['attempt'][0];
        $this->assertUnresolved($attempt);
        $identity = $record['identity'];
        $this->fields($identity, ['gzip_sha256', 'registry_sha256', 'exposure_date', 'live_evidence_sha256']);
        $candidateId = $this->candidateOfAttempt($attempt);
        $pin = $this->records[$this->links[$candidateId]['registry_pin'][0]]['identity'];
        if ($identity['gzip_sha256'] !== $this->records[$attempt]['identity']['gzip_sha256']
            || $identity['registry_sha256'] !== $pin['registry_sha256'] || ! $this->isSha($identity['live_evidence_sha256'])) {
            $this->fail('ledger_publication_mismatch');
        }
        $planned = $this->records[$candidateId]['identity']['publication_date'] ?? null;
        if (! self::isDate($identity['exposure_date']) || ($planned !== null && $identity['exposure_date'] !== $planned)) {
            $this->fail('ledger_exposure_date');
        }
        $this->evidenceFor($record, $identity['live_evidence_sha256'], null, 'ledger_live_evidence_missing');
    }

    private function outcomeUncertain(array $record, array $links): void
    {
        $this->assertUnresolved($links['attempt'][0]);
        $identity = $record['identity'];
        $this->fields($identity, ['known', 'unknown']);
        if (! self::isText($identity['known']) || ! self::isText($identity['unknown'])) {
            $this->fail('ledger_outcome_identity');
        }
    }

    /** Positive evidence must cover the entire relevant exposure interval. */
    private function notPublished(array $record, array $links): void
    {
        $this->assertUnresolved($links['attempt'][0]);
        $identity = $record['identity'];
        $this->fields($identity, ['exposure_start_utc', 'exposure_end_utc', 'evidence_start_utc', 'evidence_end_utc']);
        foreach ($identity as $value) {
            if (! is_string($value) || ! self::matches(self::UTC_PATTERN, $value) || ! self::isDate(substr($value, 0, 10))
                || ! self::matches('/T(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]Z$/D', $value)) {
                $this->fail('ledger_exposure_interval');
            }
        }
        // Fixed-width UTC strings order like the instants they name.
        if (strcmp($identity['exposure_start_utc'], $identity['exposure_end_utc']) > 0) {
            $this->fail('ledger_exposure_interval');
        }
        if (strcmp($identity['evidence_start_utc'], $identity['exposure_start_utc']) > 0
            || strcmp($identity['evidence_end_utc'], $identity['exposure_end_utc']) < 0) {
            $this->fail('ledger_exposure_not_covered');
        }
    }

    private function abandonment(array $record, array $links): void
    {
        $candidateId = $links['candidate'][0];
        $this->fields($record['identity'], ['reason']);
        if (! self::isText($record['identity']['reason'])) {
            $this->fail('ledger_abandonment_identity');
        }
        $attempt = $this->attempts[$candidateId] ?? null;
        $earlier = $this->abandoned[$candidateId] ?? [];
        // Only an abandonment suspended together with the non-publication it relied on may be recorded again.
        if ($earlier !== [] && ($attempt === null || $this->unsuspended($earlier) !== [])) {
            $this->fail('ledger_candidate_abandoned');
        }
        if ($attempt !== null) {
            if ($this->outcome($attempt) !== 'NOT_PUBLISHED') {
                $this->fail('ledger_abandonment_not_permitted');
            }
            $this->relyOnNonPublication($record['record_id'], $attempt);
        }
        $this->abandoned[$candidateId][] = $record['record_id'];
    }

    private function correction(array $record, array $links): void
    {
        $target = $links['corrects'][0];
        $identity = $record['identity'];
        $this->fields($identity, ['field', 'old_value', 'new_value', 'reason']);
        foreach ($identity as $value) {
            if (! self::isText($value)) {
                $this->fail('ledger_correction_identity');
            }
        }
        // The named field must exist in the corrected record and hold the stated old value.
        $value = $this->records[$target];
        foreach (explode('.', $identity['field']) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                $this->fail('ledger_correction_field');
            }
            $value = $value[$segment];
        }
        $current = is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if ($identity['old_value'] !== $current || $identity['new_value'] === $current) {
            $this->fail('ledger_correction_value');
        }

        $pending = [$target];
        $visited = [];
        while ($pending !== []) {
            $id = array_pop($pending);
            if (isset($visited[$id])) {
                continue;
            }
            $visited[$id] = true;
            $this->suspended[$id] = true;
            if ($this->records[$id]['record_type'] === 'PUBLICATION') {
                $this->disputed = true; // no fallback to an earlier publication, and no automatic clearance
            }
            array_push($pending, ...($this->dependents[$id] ?? []));
        }
    }

    // ------------------------------------------------------------------------------------- state

    /** A derived dependency without a link: suspending the non-publication suspends what relied on it. */
    private function relyOnNonPublication(string $dependent, string $attempt): void
    {
        foreach ($this->live($attempt, 'NOT_PUBLISHED') as $outcome) {
            $this->dependents[$outcome][] = $dependent;
        }
    }

    private function assertNotBlocked(): void
    {
        if ($this->hasUnresolvedAttempt()) {
            $this->fail('ledger_unresolved_attempt');
        }
        if ($this->disputed) {
            $this->fail('ledger_baseline_disputed');
        }
    }

    /** The candidate may still gain verification records. */
    private function assertOpen(string $candidateId): void
    {
        if ($candidateId !== $this->latestCandidate) {
            $this->fail('ledger_candidate_superseded');
        }
        if (isset($this->abandoned[$candidateId])) {
            $this->fail('ledger_candidate_abandoned');
        }
        if (isset($this->attempts[$candidateId])) {
            $this->fail('ledger_candidate_attempted');
        }
    }

    /** Conditions of both the publication authorization and the attempt. */
    private function assertMayPublish(string $candidateId): void
    {
        $this->assertOpen($candidateId);
        $this->assertNotBlocked();
        if (! $this->baselineCurrent($candidateId)) {
            $this->fail('ledger_baseline_not_current');
        }
        if ($this->pinSuperseded($candidateId)) {
            $this->fail('ledger_pin_superseded');
        }
    }

    private function baselineCurrent(string $candidateId): bool
    {
        return $this->records[$candidateId]['identity']['kind'] === 'FIRST_ACTIVATION'
            ? $this->publication === null : $this->publication === $this->links[$candidateId]['baseline'][0];
    }

    /** A different ACTIVE pin recorded after the candidate means a new candidate is required. */
    private function pinSuperseded(string $candidateId): bool
    {
        $sequence = $this->records[$candidateId]['sequence'];
        $pin = $this->records[$this->links[$candidateId]['registry_pin'][0]]['identity'];
        foreach ($this->records as $record) {
            if ($record['sequence'] > $sequence && $record['record_type'] === 'REGISTRY_PIN'
                && $record['identity']['state'] === 'ACTIVE'
                && ($record['identity']['registry_sha256'] !== $pin['registry_sha256']
                    || $record['identity']['commit'] !== $pin['commit'])) {
                return true;
            }
        }

        return false;
    }

    private function assertUnresolved(string $attempt): void
    {
        if ($this->outcome($attempt) !== 'UNCERTAIN') {
            $this->fail('ledger_outcome_established');
        }
    }

    /** PUBLISHED, NOT_PUBLISHED or, without an established outcome, UNCERTAIN. */
    private function outcome(string $attempt): string
    {
        if ($this->linkedFrom($attempt, 'PUBLICATION') !== []) {
            return 'PUBLISHED';
        }

        return $this->live($attempt, 'NOT_PUBLISHED') !== [] ? 'NOT_PUBLISHED' : 'UNCERTAIN';
    }

    private function hasUnresolvedAttempt(): bool
    {
        foreach ($this->attempts as $attempt) {
            if ($this->outcome($attempt) === 'UNCERTAIN') {
                return true;
            }
        }

        return false;
    }

    private function candidateOfAttempt(string $attempt): string
    {
        return (string) array_search($attempt, $this->attempts, true);
    }

    private function attemptSequence(string $publication): int
    {
        return $this->records[$this->links[$publication]['attempt'][0]]['sequence'];
    }

    /** @return array{commit: string, tar_sha256: string, registry_sha256: string} what a verifier run must compare with */
    private function baselineIdentity(string $baseline): array
    {
        if ($this->records[$baseline]['record_type'] === 'PREPARED_BASELINE') {
            $identity = $this->records[$baseline]['identity'];
            $pin = $this->records[$this->links[$baseline]['registry_pin'][0]]['identity'];

            return ['commit' => $identity['commit'], 'tar_sha256' => $identity['tar_sha256'],
                'registry_sha256' => $pin['registry_sha256']];
        }
        $candidateId = $this->candidateOfAttempt($this->links[$baseline]['attempt'][0]);
        $authorization = $this->links[$this->links[$baseline]['attempt'][0]]['publication_authorization'][0];
        $package = $this->links[$this->links[$authorization]['evidence_acceptance'][0]]['package'][0];

        return [
            'commit' => $this->records[$candidateId]['identity']['commit'],
            'tar_sha256' => $this->records[$package]['identity']['tar_sha256'],
            'registry_sha256' => $this->records[$baseline]['identity']['registry_sha256'],
        ];
    }

    /** @return list<string> applied records of that type linking to the record */
    private function linkedFrom(string $id, string $type): array
    {
        return array_values(array_filter($this->dependents[$id] ?? [],
            fn (string $other): bool => $this->records[$other]['record_type'] === $type));
    }

    /** @return list<string> the same, without suspended records */
    private function live(string $id, string $type): array
    {
        return $this->unsuspended($this->linkedFrom($id, $type));
    }

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    private function unsuspended(array $ids): array
    {
        return array_values(array_filter($ids, fn (string $id): bool => ! isset($this->suspended[$id])));
    }

    private function anySuspended(array $links): bool
    {
        foreach ($links as $targets) {
            foreach ($targets as $target) {
                if (isset($this->suspended[$target])) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function states(): array
    {
        $candidates = [];
        foreach ($this->records as $id => $record) {
            if ($record['record_type'] !== 'CANDIDATE') {
                continue;
            }
            $packages = $this->live($id, 'PACKAGE_VERIFICATION');
            $acceptances = $packages === [] ? [] : $this->live($packages[0], 'EVIDENCE_ACCEPTANCE');
            $authorized = $this->unsuspended($this->authorizations[$id] ?? []);
            // A suspended abandonment of an attempted candidate no longer settles anything.
            $abandoned = $this->abandoned[$id] ?? [];
            $state = match (true) {
                $this->unsuspended($abandoned) !== []
                    || ($abandoned !== [] && ! isset($this->attempts[$id])) => 'ABANDONED',
                isset($this->attempts[$id]) => $this->outcome($this->attempts[$id]),
                $authorized !== [] => 'AUTHORIZED',
                $acceptances !== [] => $this->records[$acceptances[0]]['identity']['result'] === 'accepted'
                    ? 'ACCEPTED' : 'REJECTED',
                $packages !== [] => 'VERIFIED',
                default => 'CANDIDATE',
            };
            $candidates[] = [
                'sequence' => $record['sequence'],
                'kind' => $record['identity']['kind'],
                'recorded_state' => $state,
                'superseded' => $id !== $this->latestCandidate,
                'suspended' => isset($this->suspended[$id]),
                'recorded_authorization' => $this->recordedAuthorization($id),
            ];
        }
        $suspended = [];
        foreach ($this->records as $id => $record) {
            if (isset($this->suspended[$id])) {
                $suspended[] = $record['sequence'];
            }
        }
        $unresolved = $this->hasUnresolvedAttempt();

        return [
            'candidates' => $candidates,
            'published_baseline_sequence' => $this->publication === null
                ? null : $this->records[$this->publication]['sequence'],
            'suspended_sequences' => $suspended,
            'unresolved_attempt' => $unresolved,
            'disputed_baseline' => $this->disputed,
            'new_candidates_blocked' => $unresolved || $this->disputed,
        ];
    }

    /**
     * The authorizations a candidate has ever had, and whether the records still let one apply. This is about the
     * records only; it is never a permission to publish.
     *
     * @return array{sequences: list<int>, applicable_by_records: bool, not_applicable_because: list<string>}|null
     */
    private function recordedAuthorization(string $candidateId): ?array
    {
        $all = $this->authorizations[$candidateId] ?? [];
        if ($all === []) {
            return null;
        }
        $reasons = array_keys(array_filter([
            'authorization_suspended' => $this->unsuspended($all) === [],
            'candidate_superseded' => $candidateId !== $this->latestCandidate,
            'pin_superseded' => $this->pinSuperseded($candidateId),
            'candidate_abandoned' => isset($this->abandoned[$candidateId]),
            'attempt_recorded' => isset($this->attempts[$candidateId]),
            'unresolved_attempt' => $this->hasUnresolvedAttempt(),
            'baseline_disputed' => $this->disputed,
            'baseline_not_current' => ! $this->baselineCurrent($candidateId),
        ]));

        return [
            'sequences' => array_map(fn (string $id): int => $this->records[$id]['sequence'], $all),
            'applicable_by_records' => $reasons === [],
            'not_applicable_because' => $reasons,
        ];
    }

    // ------------------------------------------------------------------------------------- evidence and values

    /** The listed evidence file holding exactly that identity. */
    private function evidenceFor(array $record, string $sha256, ?int $bytes, string $reason): string
    {
        foreach ($record['evidence'] as $entry) {
            if ($entry['sha256'] === $sha256 && ($bytes === null || $entry['bytes'] === $bytes)) {
                return $entry['file'];
            }
        }
        $this->fail($reason);
    }

    private function content(string $name): string
    {
        $content = $this->evidence[$name]['content'] ?? null;
        if (! is_string($content) || hash('sha256', $content) !== $this->evidence[$name]['sha256']) {
            $this->fail('ledger_evidence_content');
        }

        return $content;
    }

    /**
     * A successful offline verifier report of the expected command, exactly as that verifier prints it: its bytes,
     * its members in its order and its seven tool identities. The side blocks are checked by reportSide().
     */
    private function verifierReport(array $record, string $sha256, string $command): array
    {
        $raw = $this->content($this->evidenceFor($record, $sha256, null, 'ledger_report_missing'));
        $report = json_decode($raw, true, 16);
        // Re-encoding also exposes a repeated member name, whose earlier value decoding would silently drop.
        if (! is_array($report) || json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n" !== $raw) {
            $this->fail('ledger_report_malformed');
        }
        if (($report['result'] ?? null) !== 'verified' || ($report['command'] ?? null) !== $command
            || ($report['authorizes_release'] ?? null) !== false) {
            $this->fail('ledger_report_mismatch');
        }
        $compared = $command !== 'prepared';
        $dated = $command === 'first-activation' || $command === 'update';
        $members = array_merge(['result', 'command', 'authorizes_release'], $compared ? ['moscow_date'] : [],
            $dated ? ['publication_date'] : [], $compared ? ['baseline'] : [], ['candidate'],
            $compared ? ['history'] : [], ['tools']);
        if (array_keys($report) !== $members || ($compared && ! self::isDate($report['moscow_date']))) {
            $this->fail('ledger_report_malformed');
        }
        if ($compared) {
            $history = $report['history'];
            if (! is_array($history)
                || array_keys($history) !== ['appended_versions', 'appended_activations', 'appended_restrictions']
                || array_filter($history, static fn (mixed $n): bool => ! is_int($n) || $n < 0) !== []) {
                $this->fail('ledger_report_malformed');
            }
        }

        $tools = $report['tools'];
        if (! is_array($tools) || array_keys($tools) !== ['php', 'sha256'] || ! self::isText($tools['php'])
            || ! is_array($tools['sha256']) || count($tools['sha256']) !== count(self::VERIFIER_TOOLS)) {
            $this->fail('ledger_report_malformed');
        }
        foreach (self::VERIFIER_TOOLS as $path) {
            if (! $this->isSha($tools['sha256'][$path] ?? null)) {
                $this->fail('ledger_report_malformed');
            }
        }

        return $report;
    }

    /** One side of a report: its state (only a PREPARED one says releasable=false) and its three identities. */
    private function reportSide(array $report, string $side, string $state, string $commit, string $tar,
        string $registry): void
    {
        $actual = $report[$side] ?? null;
        if (! is_array($actual) || ($actual['state'] ?? null) !== $state) {
            $this->fail('ledger_report_mismatch');
        }
        $prepared = $state === 'PREPARED';
        $members = array_merge(['state'], $prepared ? ['releasable'] : [],
            ['registry_sha256', 'tar_sha256', 'commit', 'artifacts', 'public_files']);
        if (array_keys($actual) !== $members || ! is_int($actual['artifacts']) || ! is_int($actual['public_files'])) {
            $this->fail('ledger_report_malformed');
        }
        if (($prepared && $actual['releasable'] !== false) || $actual['commit'] !== $commit
            || $actual['tar_sha256'] !== $tar || $actual['registry_sha256'] !== $registry) {
            $this->fail('ledger_report_mismatch');
        }
    }

    /** @return array<string, string> tool path => SHA-256 */
    private function tools(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $this->fail('ledger_tool_identity');
        }
        $tools = [];
        foreach ($value as $tool) {
            $this->fields($tool, ['path', 'blob_id', 'sha256']);
            if (! is_string($tool['path']) || ! self::matches(self::TOOL_PATH_PATTERN, $tool['path'])
                || isset($tools[$tool['path']]) || ! $this->isGitId($tool['blob_id']) || ! $this->isSha($tool['sha256'])) {
                $this->fail('ledger_tool_identity');
            }
            $tools[$tool['path']] = $tool['sha256'];
        }
        if (array_diff(self::BUILD_TOOLS, array_keys($tools)) !== []) {
            $this->fail('ledger_tool_identity');
        }

        return $tools;
    }

    private function fields(mixed $value, array $fields): void
    {
        if (! is_array($value) || array_keys($value) !== $fields) {
            $this->fail('ledger_identity_fields');
        }
    }

    private function fail(string $reason): never
    {
        throw new LegalLedgerException($reason, $this->sequence);
    }

    private function isSha(mixed $value): bool
    {
        return is_string($value) && self::matches(self::SHA256_PATTERN, $value);
    }

    private function isGitId(mixed $value): bool
    {
        return is_string($value) && self::matches(self::GIT_ID_PATTERN, $value);
    }

    private static function isSize(mixed $value): bool
    {
        return is_int($value) && $value > 0;
    }

    private static function isText(mixed $value): bool
    {
        return is_string($value) && self::matches(self::TEXT_PATTERN, $value);
    }

    private static function isDate(mixed $value): bool
    {
        return is_string($value) && preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** preg_match that never turns an engine error into "no match". */
    private static function matches(string $pattern, string $subject): bool
    {
        $result = preg_match($pattern, $subject);
        if ($result === false) {
            throw new LegalLedgerException('ledger_regex');
        }

        return $result === 1;
    }
}
