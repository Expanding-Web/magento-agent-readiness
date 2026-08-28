<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Model\Scanner;

/**
 * UCP business profile: the document served at /.well-known/ucp.
 *
 * One class holds both halves so they cannot drift: the builder our own
 * storefronts publish, and the validator the readiness scanner judges a
 * client's manifest with. If we tighten what we demand of a client, we
 * tighten what we ship.
 *
 * Shape is Universal Commerce Protocol 2026-04-08 (ucp.dev). The document is
 * `{"ucp": <business schema>, "signing_keys": [...]}` — note that the version
 * lives at `ucp.version`, not as a bare `ucp` string: the pre-standard drafts
 * of this file (our own included, until 2026-08-18) put a version string
 * there, and an agent reading the canonical shape finds nothing.
 *
 * Per ucp.json#/$defs/business_schema the *required* members are `version`,
 * `services` and `payment_handlers`. `capabilities` is optional in the schema
 * but a profile without one tells an agent nothing it can act on, so we treat
 * an empty one as a finding rather than a failure. `payment_handlers` stays
 * present and empty on a non-transactional store: the key is mandatory, and
 * an empty object is the honest statement that no payment method is live.
 *
 * @see docs/agentic/ucp-manifest.md in the ufo repo for the field-by-field
 *      rationale and the sprint playbook that applies it to client stores.
 */
class UcpProfile
{
    /** The specification revision we implement and validate against. */
    public const VERSION = '2026-04-08';

    /** Reverse-domain name of the shopping service; services are keyed by it. */
    public const SERVICE_SHOPPING = 'dev.ucp.shopping';

    public const CAP_CATALOG_SEARCH = 'dev.ucp.shopping.catalog.search';

    public const CAP_CATALOG_LOOKUP = 'dev.ucp.shopping.catalog.lookup';

    /**
     * Our own extension capability and the schema that defines its config.
     * Authority binding means this URL must stay on expandingweb.com — the
     * name declares that domain as its governing authority.
     */
    public const CAP_AGENT_FEEDBACK = 'com.expandingweb.agent_feedback';

    public const AGENT_FEEDBACK_SCHEMA = 'https://expandingweb.com/schemas/agent-feedback.json';

    /** Transports a service binding may declare (service.json#/$defs/base). */
    public const TRANSPORTS = ['rest', 'mcp', 'a2a', 'embedded'];

    /**
     * Reverse-domain identifier pattern, from
     * schemas/shopping/types/reverse_domain_name.json. At least two
     * dot-separated segments, lowercase.
     */
    private const RDN = '/^[a-z][a-z0-9]*(?:\.[a-z][a-z0-9_]*)+$/';

    private const VERSION_PATTERN = '/^\d{4}-\d{2}-\d{2}$/';

    // ── Building ─────────────────────────────────────────────────────────

    /**
     * A read-only catalogue profile: discovery over MCP, nothing that implies
     * a purchase can be completed. This is the shape both our storefronts
     * publish while they are non-transactional, and the shape a client store
     * starts from on day one of a sprint.
     *
     * @param  string  $mcpEndpoint  absolute URL of the store's MCP endpoint
     */
    public static function catalogOnly(string $mcpEndpoint): array
    {
        return [
            'version' => self::VERSION,
            'services' => [
                self::SERVICE_SHOPPING => [[
                    'version' => self::VERSION,
                    'transport' => 'mcp',
                    'endpoint' => $mcpEndpoint,
                    'spec' => 'https://ucp.dev/'.self::VERSION.'/specification/catalog/mcp/',
                    'schema' => 'https://ucp.dev/'.self::VERSION.'/services/shopping/mcp.openrpc.json',
                ]],
            ],
            'capabilities' => [
                self::CAP_CATALOG_SEARCH => [[
                    'version' => self::VERSION,
                    'spec' => 'https://ucp.dev/'.self::VERSION.'/specification/catalog/',
                    'schema' => 'https://ucp.dev/'.self::VERSION.'/schemas/shopping/catalog_search.json',
                ]],
                self::CAP_CATALOG_LOOKUP => [[
                    'version' => self::VERSION,
                    'spec' => 'https://ucp.dev/'.self::VERSION.'/specification/catalog/',
                    'schema' => 'https://ucp.dev/'.self::VERSION.'/schemas/shopping/catalog_lookup.json',
                ]],
            ],
            // Required by the business schema; empty because no payment method
            // is live. Declaring a handler we cannot honour is the same class
            // of lie as inventing a GTIN.
            'payment_handlers' => new \stdClass,
        ];
    }

    /**
     * Our own extension capability, built in one place because both hosts
     * advertise it and a platform validates both the same way: `spec` and
     * `schema` are required, and the schema must be served from the domain the
     * name declares as its authority.
     *
     * @param  string  $endpoint  absolute URL agents POST a report to
     * @param  array<int, string>  $kinds  accepted `kind` values
     */
    public static function agentFeedbackCapability(string $endpoint, array $kinds): array
    {
        return [
            'version' => self::VERSION,
            'spec' => 'https://expandingweb.com/#system',
            'schema' => self::AGENT_FEEDBACK_SCHEMA,
            'config' => [
                'endpoint' => $endpoint,
                'method' => 'POST',
                'authentication' => 'none',
                'fields' => ['summary (required)', 'kind', 'path', 'expected', 'contact'],
                'kinds' => $kinds,
                'description' => 'Report anything that stopped you from completing a task here. Read by a human.',
            ],
        ];
    }

    /**
     * The `ucp` metadata block every catalog response carries
     * (ucp.json#/$defs/response_catalog_schema). The response echoes the
     * capability it answered under so a platform can tell which contract the
     * payload follows.
     */
    public static function responseMeta(string $capability): array
    {
        return [
            'version' => self::VERSION,
            'capabilities' => [
                $capability => [['version' => self::VERSION]],
            ],
        ];
    }

    // ── Validating ───────────────────────────────────────────────────────

    /**
     * Judge a fetched manifest against the 2026-04-08 business schema.
     *
     * Returns ['errors' => string[], 'notes' => string[], 'summary' => string]
     * — errors are schema violations (the profile is not conforming), notes
     * are things an agent will trip over that the schema still permits.
     */
    public static function validate(mixed $json): array
    {
        $errors = [];
        $notes = [];

        if (! is_array($json)) {
            return ['errors' => ['the document is not a JSON object'], 'notes' => [], 'summary' => ''];
        }

        // The single most common failure in the wild, and what our own files
        // did: a bare version string where the metadata object belongs.
        if (isset($json['ucp']) && is_string($json['ucp'])) {
            return [
                'errors' => ['"ucp" is a string ("'.$json['ucp'].'"), but UCP '.self::VERSION
                    .' expects an object with "version", "services" and "payment_handlers" — this is a pre-standard draft manifest'],
                'notes' => [],
                'summary' => '',
            ];
        }

        $ucp = $json['ucp'] ?? null;
        if (! is_array($ucp)) {
            return ['errors' => ['no "ucp" object at the top level'], 'notes' => [], 'summary' => ''];
        }

        $version = $ucp['version'] ?? null;
        if (! is_string($version) || ! preg_match(self::VERSION_PATTERN, $version)) {
            $errors[] = '"ucp.version" is missing or not a YYYY-MM-DD revision';
        } elseif ($version !== self::VERSION) {
            $notes[] = 'declares UCP '.$version.', which is not the current '.self::VERSION
                .' revision (a "supported_versions" map keeps older platforms working)';
        }

        foreach (['services', 'payment_handlers'] as $required) {
            if (! array_key_exists($required, $ucp)) {
                $errors[] = '"ucp.'.$required.'" is required by the business schema and is absent';
            } elseif (! is_array($ucp[$required]) && ! is_object($ucp[$required])) {
                $errors[] = '"ucp.'.$required.'" must be an object';
            }
        }

        $services = is_array($ucp['services'] ?? null) ? $ucp['services'] : [];
        if ($services === []) {
            $errors[] = 'no service binding is declared, so an agent has no endpoint to call';
        }
        foreach ($services as $name => $bindings) {
            $errors = array_merge($errors, self::validateRegistry('service', (string) $name, $bindings, function (array $b, string $where) {
                $out = [];
                $transport = $b['transport'] ?? null;
                if (! is_string($transport) || ! in_array($transport, self::TRANSPORTS, true)) {
                    $out[] = $where.': "transport" must be one of '.implode(', ', self::TRANSPORTS);
                } elseif ($transport !== 'embedded' && ! filter_var($b['endpoint'] ?? '', FILTER_VALIDATE_URL)) {
                    $out[] = $where.': transport "'.$transport.'" requires an "endpoint" URL';
                }
                if (! is_string($b['spec'] ?? null)) {
                    $out[] = $where.': "spec" is required (URL of the human-readable specification)';
                }
                if (in_array($transport, ['rest', 'mcp', 'embedded'], true) && ! is_string($b['schema'] ?? null)) {
                    $out[] = $where.': transport "'.$transport.'" requires a "schema" URL';
                }

                return $out;
            }));
        }

        $capabilities = is_array($ucp['capabilities'] ?? null) ? $ucp['capabilities'] : [];
        foreach ($capabilities as $name => $entries) {
            $errors = array_merge($errors, self::validateRegistry('capability', (string) $name, $entries, function (array $c, string $where) {
                $out = [];
                foreach (['spec', 'schema'] as $field) {
                    if (! is_string($c[$field] ?? null)) {
                        $out[] = $where.': "'.$field.'" is required for every capability';
                    }
                }

                return $out;
            }));
        }
        if ($capabilities === []) {
            $notes[] = 'no capability is declared, so an agent cannot tell which commerce operations the store supports';
        }

        foreach ($json['signing_keys'] ?? [] as $i => $key) {
            if (! is_array($key) || ! isset($key['kty'])) {
                $errors[] = 'signing_keys['.$i.'] is not a JWK';
            }
        }

        return [
            'errors' => $errors,
            'notes' => $notes,
            'summary' => self::summarise($ucp, $services, $capabilities),
        ];
    }

    /**
     * Every registry (services, capabilities, payment_handlers) is an object
     * keyed by reverse-domain name whose values are arrays of versioned
     * entries. The shape is uniform, so the checking is too.
     */
    private static function validateRegistry(string $kind, string $name, mixed $entries, callable $extra): array
    {
        $errors = [];
        if (! preg_match(self::RDN, $name)) {
            $errors[] = $kind.' "'.$name.'" is not a reverse-domain name (expected e.g. dev.ucp.shopping.catalog.search)';
        }
        if (! is_array($entries) || $entries === [] || array_keys($entries) !== range(0, count($entries) - 1)) {
            return array_merge($errors, [$kind.' "'.$name.'" must be a non-empty array of versioned entries']);
        }
        $authority = self::authorityFor($name);
        foreach ($entries as $i => $entry) {
            $where = $kind.' "'.$name.'"['.$i.']';
            if (! is_array($entry)) {
                $errors[] = $where.' is not an object';

                continue;
            }
            $v = $entry['version'] ?? null;
            if (! is_string($v) || ! preg_match(self::VERSION_PATTERN, $v)) {
                $errors[] = $where.': "version" is required in YYYY-MM-DD form';
            }

            // Authority binding: a `schema` URL must come from the domain that
            // owns the reverse-domain name. This is what stops anyone from
            // declaring `dev.ucp.shopping.checkout` and pointing its schema at
            // their own server. The spec makes platforms validate it and reject
            // what fails, so a manifest that violates it is unusable in
            // practice however well it parses.
            $schema = $entry['schema'] ?? null;
            if (is_string($schema) && $authority !== null && ! self::originBelongsTo($schema, $authority)) {
                $errors[] = $where.': "schema" is served from '.(parse_url($schema, PHP_URL_HOST) ?: $schema)
                    .', but the name "'.$name.'" is governed by '.$authority
                    .' — a platform must reject this binding';
            }

            $errors = array_merge($errors, $extra($entry, $where));
        }

        return $errors;
    }

    /**
     * The domain that governs a reverse-domain name: the first two segments,
     * reversed. `dev.ucp.shopping.checkout` is governed by ucp.dev,
     * `com.expandingweb.agent_feedback` by expandingweb.com. Names with fewer
     * than two segments never reach here — the RDN pattern rejects them — and
     * return null so a malformed key is reported once, not twice.
     */
    public static function authorityFor(string $name): ?string
    {
        $parts = explode('.', $name);
        if (count($parts) < 2) {
            return null;
        }

        return $parts[1].'.'.$parts[0];
    }

    /**
     * Whether a URL is served by the authority domain or a subdomain of it.
     * A subdomain is still under the domain owner's control, which is what the
     * binding is about; a lookalike host that merely ends with the same string
     * (`notexpandingweb.com`) is not, hence the dot.
     */
    private static function originBelongsTo(string $url, string $authority): bool
    {
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            return false;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $host === $authority || str_ends_with($host, '.'.$authority);
    }

    private static function summarise(array $ucp, array $services, array $capabilities): string
    {
        $transports = [];
        foreach ($services as $bindings) {
            foreach (is_array($bindings) ? $bindings : [] as $b) {
                if (is_array($b) && is_string($b['transport'] ?? null)) {
                    $transports[$b['transport']] = true;
                }
            }
        }

        $names = array_map(
            static fn (string $k) => str_starts_with($k, 'dev.ucp.shopping.') ? substr($k, 17) : $k,
            array_map('strval', array_keys($capabilities)),
        );

        return sprintf(
            'UCP %s, %d service binding%s (%s), %d capabilit%s%s',
            is_string($ucp['version'] ?? null) ? $ucp['version'] : '?',
            count($services),
            count($services) === 1 ? '' : 's',
            $transports === [] ? 'no transport' : implode('/', array_keys($transports)),
            count($capabilities),
            count($capabilities) === 1 ? 'y' : 'ies',
            $names === [] ? '' : ' ('.implode(', ', array_slice($names, 0, 4)).')',
        );
    }
}
