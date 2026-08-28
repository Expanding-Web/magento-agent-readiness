<?php

declare(strict_types=1);

/**
 * Autoloads the module under test and, when one can be found, a Magento
 * installation for the framework classes some tests extend or mock
 * (Magento\Framework\DB\Select, ResourceConnection, TimezoneInterface).
 *
 * Set MAGENTO_ROOT to the Magento root; otherwise the usual places are tried.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'ExpandingWeb\\AgentReadiness\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $path = __DIR__ . '/../../' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) {
        require_once $path;
    }
}, true, true);

$candidates = array_filter([
    getenv('MAGENTO_ROOT') ?: null,
    '/magento',
    __DIR__ . '/../../../../../..',     // app/code/ExpandingWeb/AgentReadiness → Magento root
    __DIR__ . '/../../../../..',        // vendor/expandingwebcom/module-agent-readiness → Magento root
    __DIR__ . '/../../..',              // CI: the module checked out next to a composer vendor dir
]);
foreach ($candidates as $root) {
    $autoload = rtrim($root, '/') . '/vendor/autoload.php';
    if (is_file($autoload)) {
        require_once $autoload;

        return;
    }
}

fwrite(STDERR, "No Magento installation found (set MAGENTO_ROOT); tests that touch framework classes will fail.\n");
