<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Setup;

use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Setup\UninstallInterface;

/**
 * `bin/magento module:uninstall ExpandingWeb_AgentReadiness` leaves nothing
 * behind: the module's own tables and every config value under its section.
 * (A plain disable keeps both, deliberately — scan history survives an
 * upgrade cycle.)
 */
class Uninstall implements UninstallInterface
{
    private const TABLES = [
        'expw_readiness_scan',
        'expw_readiness_daily',
    ];

    /**
     * Uninstall.
     *
     * @param SchemaSetupInterface $setup
     * @param ModuleContextInterface $context
     */
    public function uninstall(SchemaSetupInterface $setup, ModuleContextInterface $context): void
    {
        $setup->startSetup();
        $connection = $setup->getConnection();
        foreach (self::TABLES as $table) {
            $connection->dropTable($setup->getTable($table));
        }
        $connection->delete(
            $setup->getTable('core_config_data'),
            ['path LIKE ?' => 'expw_readiness/%']
        );
        $setup->endSetup();
    }
}
