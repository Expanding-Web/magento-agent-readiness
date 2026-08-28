<?php

declare(strict_types=1);

/**
 * Re-ports app/Agentic/Scanner.php from the expandingweb.com repo (the public
 * scanner behind https://expandingweb.com/#scan) into this module, applying
 * the handful of deliberate adaptations listed below.
 *
 * The check logic must stay in lock-step: the public scan, the benchmark and
 * the in-store scan have to speak one language, and hand-merging 1,800 lines
 * twice a quarter is how that promise quietly dies. Run this after any scanner
 * change lands upstream, then run the module's unit tests. The upstream file
 * is not public; the maintainers run this script and commit the result, and
 * the recorded .upstream-hash says which upstream revision the port is at.
 *
 *   php bin/port-scanner.php ../ew/app/Agentic/Scanner.php
 *
 * Deliberate differences, and only these:
 *   1. namespace + strict types
 *   2. ScanHttp instead of SafeHttp (no SSRF pinning: the only target is the
 *      store's own base URL, which may legitimately be a private address)
 *   3. sequential phase-1 fetches (AGENT-01 probes included) instead of
 *      concurrent promises
 *   4. a longer wall-clock budget — nobody waits on a cron self-scan
 *   5. the scanner's own identity in MCP clientInfo and robots.txt matching
 *
 * UcpProfile.php (a Scanner dependency since UCP 2026-04-08) is ported
 * alongside, from the same upstream directory: namespace + strict types only.
 */

$source = $argv[1] ?? __DIR__ . '/../../ew/app/Agentic/Scanner.php';
$target = __DIR__ . '/../Model/Scanner/Scanner.php';

if (!is_file($source)) {
    fwrite(STDERR, "Upstream scanner not found: $source\n");
    exit(1);
}

$s = file_get_contents($source);

$replacements = [
    // 1. namespace + strict types (and the promise import the port does not use)
    [
        "<?php\n\nnamespace App\\Agentic;\n\nuse GuzzleHttp\\Promise\\Utils;\nuse GuzzleHttp\\Psr7\\Uri;",
        "<?php\n\ndeclare(strict_types=1);\n\nnamespace ExpandingWeb\\AgentReadiness\\Model\\Scanner;\n\nuse GuzzleHttp\\Psr7\\Uri;",
    ],
    // Class docblock states the rule this script exists to keep.
    [
        "/**\n * Runs the eight public agent-readiness checks against a store URL.",
        "/**\n * Runs the eight agent-readiness checks against a store URL — the same check\n"
        . " * ids, semantics and verdict language as the public scanner on\n"
        . " * expandingweb.com (https://expandingweb.com/#scan), ported to run\n"
        . " * in-process against the store's own base URL (self-scan).\n"
        . " *\n"
        . " * DO NOT EDIT BY HAND: regenerate with bin/port-scanner.php when the\n"
        . " * upstream file changes, so the two copies cannot drift.",
    ],
    // 2. collaborator
    [
        '    public function __construct(private SafeHttp $http) {}',
        "    public function __construct(private readonly ScanHttp \$http)\n    {\n    }",
    ],
    // 3. sequential fetches, AGENT-01 probes included
    [
        "same\n * URL, different User-Agent, issued in the same concurrent wave), plus at",
        "same\n * URL, different User-Agent, issued in the same sequential phase), plus at",
    ],
    [
        "        // Phase 1 — independent fetches, concurrently. The AGENT-01 probes ride\n"
        . "        // along here rather than running as their own phase: they re-request a\n"
        . "        // page already in this wave, so they cost the store two extra requests\n"
        . "        // and the visitor no extra wall clock.",
        "        // Phase 1 — the independent fetches, AGENT-01 probes included.\n"
        . "        // Sequential here (the public scanner runs them concurrently): a\n"
        . "        // self-scan from cron has no visitor waiting on it, and seven GETs\n"
        . "        // against one's own store fit the budget comfortably.",
    ],
    [
        "        \$wave = [\n"
        . "            'root' => \$this->http->getAsync(\$base.'/'),\n"
        . "            'robots' => \$this->http->getAsync(\$base.'/robots.txt'),\n"
        . "            'ucp' => \$this->http->getAsync(\$base.'/.well-known/ucp'),\n"
        . "            'llms' => \$this->http->getAsync(\$base.'/llms.txt'),\n"
        . "            'sitemap' => \$this->http->getAsync(\$base.'/sitemap.xml'),\n"
        . "        ];\n"
        . "        foreach (self::AGENT_PROBES as \$bot => \$userAgent) {\n"
        . "            \$wave['agent_probe_'.\$bot] = \$this->http->getAsAsync(\$base.'/', \$userAgent);\n"
        . "        }\n"
        . "        \$settled = Utils::settle(\$wave)->wait();\n"
        . "        foreach (\$settled as \$key => \$outcome) {\n"
        . "            \$this->fetched[\$key] = \$outcome['state'] === 'fulfilled'\n"
        . "                ? \$outcome['value']\n"
        . "                : ['error' => 'The server could not be reached'];\n"
        . "        }",
        "        foreach ([\n"
        . "            'root' => \$base.'/',\n"
        . "            'robots' => \$base.'/robots.txt',\n"
        . "            'ucp' => \$base.'/.well-known/ucp',\n"
        . "            'llms' => \$base.'/llms.txt',\n"
        . "            'sitemap' => \$base.'/sitemap.xml',\n"
        . "        ] as \$key => \$target) {\n"
        . "            \$this->fetched[\$key] = \$this->http->get(\$target);\n"
        . "        }\n"
        . "        foreach (self::AGENT_PROBES as \$bot => \$userAgent) {\n"
        . "            \$this->fetched['agent_probe_'.\$bot] = \$this->http->getWithUserAgent(\$base.'/', \$userAgent);\n"
        . "        }",
    ],
    // AGENT_PROBES docblock points at the port's own probe method.
    ['Diagnosis only (see SafeHttp::getAs).', 'Diagnosis only (see ScanHttp::getWithUserAgent).'],
    // 4. wall-clock budget: the public scan answers a waiting visitor in 15s;
    //    a sequential cron self-scan of a large catalog needs more room.
    [
        '    protected const BUDGET_SECONDS = 15.0;',
        '    protected const BUDGET_SECONDS = 60.0;',
    ],
    [
        ' * Wall-clock budget: 15 seconds;',
        ' * Wall-clock budget: 60 seconds;',
    ],
    // 5. identity
    ['SafeHttp::USER_AGENT', 'ScanHttp::USER_AGENT'],
    ['lives in SafeHttp (5s)', 'lives in ScanHttp (5s)'],
    ['// SafeHttp already says', '// ScanHttp already says'],
    ["'name' => 'ExpandingWebReadinessScanner'", "'name' => 'ExpandingWebAgentReadiness'"],
    [
        "\$this->robotsBlocks(\$robots['body'], 'ExpandingWebReadinessScanner', \$path)",
        "\$this->robotsBlocks(\$robots['body'], 'ExpandingWebAgentReadiness', \$path)",
    ],
];

foreach ($replacements as [$from, $to]) {
    if (!str_contains($s, $from)) {
        fwrite(STDERR, "Port step no longer matches upstream:\n  " . substr($from, 0, 90) . "…\n"
            . "The upstream file changed shape — update bin/port-scanner.php deliberately.\n");
        exit(1);
    }
    $s = str_replace($from, $to, $s);
}

foreach (['SafeHttp', 'Utils::', 'getAsync', 'getAsAsync', 'ReadinessScanner', 'namespace App\\Agentic'] as $leftover) {
    if (str_contains($s, $leftover)) {
        fwrite(STDERR, "Leftover after porting: $leftover\n");
        exit(1);
    }
}

file_put_contents($target, $s);
echo "Ported " . substr_count($s, "\n") . " lines into Model/Scanner/Scanner.php\n";

// UcpProfile rides along: same upstream directory, namespace-only port.
$profileSource = dirname($source) . '/UcpProfile.php';
if (!is_file($profileSource)) {
    fwrite(STDERR, "Upstream UcpProfile not found: $profileSource\n");
    exit(1);
}
$p = file_get_contents($profileSource);
$from = "<?php\n\nnamespace App\\Agentic;";
if (!str_contains($p, $from)) {
    fwrite(STDERR, "UcpProfile header changed shape — update bin/port-scanner.php deliberately.\n");
    exit(1);
}
$p = str_replace($from, "<?php\n\ndeclare(strict_types=1);\n\nnamespace ExpandingWeb\\AgentReadiness\\Model\\Scanner;", $p);
if (str_contains($p, 'App\\Agentic')) {
    fwrite(STDERR, "Leftover after porting UcpProfile: App\\Agentic\n");
    exit(1);
}
file_put_contents(__DIR__ . '/../Model/Scanner/UcpProfile.php', $p);
echo "Ported " . substr_count($p, "\n") . " lines into Model/Scanner/UcpProfile.php\n";

// The baseline hash is written HERE, from the source actually ported — never
// by hand. The 2026-08 drift happened exactly that way: a hand-written
// .upstream-hash recorded a port that had not run, and the drift cron went
// quiet while the module fell four commits behind.
$hash = substr(hash('sha256', file_get_contents($source)), 0, 16);
file_put_contents(__DIR__ . '/../Model/Scanner/.upstream-hash', $hash . "\n");
echo "Baseline recorded: $hash > Model/Scanner/.upstream-hash\n";
echo "Now run the module's unit tests.\n";
