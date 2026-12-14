<?php
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

/**
 * zenX Shipping installer.
 * Registers the Tools > zenX Shipping page and creates the
 * zenX-owned shipping tables (rules, origins, pickup, processing,
 * boxes). Existing configured shipping data can then be copied in
 * with the one-click migration on that page. The shipping
 * module itself is installed from Modules > Shipping like any other
 * shipping module, and ships disabled with blank credentials.
 * @license GNU General Public License v2.0
 */
class ScriptedInstaller extends ScriptedInstallBase
{
    protected function executeInstall()
    {
        global $db;
        zen_deregister_admin_pages(['toolsJnsShipStationRates']);
        zen_register_admin_page('toolsJnsShipStationRates', 'BOX_TOOLS_JNS_SHIPSTATION_RATES',
            'FILENAME_JNS_SHIPSTATION_RATES', '', 'tools', 'Y', 26);
        $db->Execute("INSERT IGNORE INTO " . TABLE_ADMIN_PAGES_TO_PROFILES .
            " (profile_id, page_key) VALUES (1, 'toolsJnsShipStationRates')");
        try {
            $moduleFile = dirname(__DIR__) . '/catalog/includes/modules/shipping/shipstation_rates.php';
            if (!class_exists('shipstation_rates') && is_file($moduleFile)) {
                require_once $moduleFile;
            }
            if (class_exists('shipstation_rates')) {
                (new shipstation_rates())->createZenxTables();
            }
        } catch (Throwable $e) {
        }
        parent::executeInstall();
    }

    protected function executeUninstall()
    {
        zen_deregister_admin_pages(['toolsJnsShipStationRates']);
        parent::executeUninstall();
    }
}
