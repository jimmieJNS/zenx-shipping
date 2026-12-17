<?php
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

/**
 * zenX Shipping installer.
 *
 * Registers the Tools > zenX Shipping page, creates the zenX-owned
 * shipping tables (rules, origins, pickup, processing, boxes) using
 * the store's DB_PREFIX, and adds the optional per-product shipping
 * columns (dimensions, Shipper tag, vendor, freight fields) when a
 * vanilla store does not already have them. Existing columns and
 * data are never altered. The shipping module itself is installed
 * from Modules > Shipping like any other shipping module, and ships
 * disabled with blank credentials.
 *
 * Upgrade from the pre-release build whose module code was
 * shipstation_rates (underscores break Zen Cart checkout, which
 * splits the posted module_method choice at the first underscore):
 * configuration keys MODULE_SHIPPING_SHIPSTATION_RATES_* are renamed
 * to MODULE_SHIPPING_ZENXSHIPPING_* in place (values, credentials
 * included, preserved) and MODULE_SHIPPING_INSTALLED swaps
 * shipstation_rates.php for zenxshipping.php in position.
 *
 * Uninstall deregisters the Tools page and removes the module's
 * configuration (credentials included), following the Zen Books
 * pattern: the zenX tables and product shipping columns/data are
 * intentionally retained so an accidental uninstall does not destroy
 * merchant shipping setup. README/INSTRUCTIONS give exact purge SQL
 * for complete removal.
 *
 * @license GNU General Public License v2.0
 */
class ScriptedInstaller extends ScriptedInstallBase
{
    /** zenX-owned table suffixes (without DB_PREFIX). */
    private function zenxTableSuffixes(): array
    {
        return ['methods', 'tag_methods', 'regions', 'carrier_configs',
            'origins', 'processing', 'boxes'];
    }

    private function dbPrefix(): string
    {
        return defined('DB_PREFIX') ? (string)DB_PREFIX : '';
    }

    private function tableExists(string $table): bool
    {
        global $db;
        $row = $db->Execute(
            "SELECT TABLE_NAME FROM information_schema.TABLES" .
            " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" .
            $db->prepare_input($table) . "' LIMIT 1"
        );
        return !$row->EOF;
    }

    /**
     * Adopt tables created by pre-DB_PREFIX versions on a prefixed
     * store: rename zenx_shipping_* to PREFIX_zenx_shipping_* when
     * only the unprefixed table exists. If both exist, nothing is
     * moved or deleted (the prefixed table is the live one).
     */
    private function adoptUnprefixedTables(): void
    {
        global $db;
        $prefix = $this->dbPrefix();
        if ($prefix === '') {
            return;
        }
        foreach ($this->zenxTableSuffixes() as $suffix) {
            $legacy = 'zenx_shipping_' . $suffix;
            $prefixed = $prefix . $legacy;
            if (!$this->tableExists($prefixed) && $this->tableExists($legacy)) {
                $db->Execute("RENAME TABLE `" . $legacy . "` TO `" . $prefixed . "`");
            }
        }
    }

    /**
     * Rename legacy module identity (see header). Idempotent: when
     * a new key already exists it wins and the legacy row is
     * removed; otherwise the legacy row is renamed in place so its
     * value, sort order and description survive untouched.
     */
    private function migrateLegacyModuleIdentity(): void
    {
        global $db;
        $configTable = defined('TABLE_CONFIGURATION')
            ? TABLE_CONFIGURATION
            : $this->dbPrefix() . 'configuration';
        $rows = $db->Execute(
            "SELECT configuration_id, configuration_key FROM " . $configTable .
            " WHERE configuration_key LIKE 'MODULE_SHIPPING_SHIPSTATION_RATES_%'"
        );
        while (!$rows->EOF) {
            $oldKey = (string)$rows->fields['configuration_key'];
            $newKey = 'MODULE_SHIPPING_ZENXSHIPPING_'
                . substr($oldKey, strlen('MODULE_SHIPPING_SHIPSTATION_RATES_'));
            $exists = $db->Execute(
                "SELECT configuration_id FROM " . $configTable .
                " WHERE configuration_key = '" . $db->prepare_input($newKey) . "' LIMIT 1"
            );
            if ($exists->EOF) {
                $db->Execute(
                    "UPDATE " . $configTable .
                    " SET configuration_key = '" . $db->prepare_input($newKey) . "'" .
                    " WHERE configuration_id = " . (int)$rows->fields['configuration_id']
                );
            } else {
                $db->Execute(
                    "DELETE FROM " . $configTable .
                    " WHERE configuration_id = " . (int)$rows->fields['configuration_id']
                );
            }
            $rows->MoveNext();
        }
        $installed = $db->Execute(
            "SELECT configuration_value FROM " . $configTable .
            " WHERE configuration_key = 'MODULE_SHIPPING_INSTALLED' LIMIT 1"
        );
        if (!$installed->EOF) {
            $list = array_filter(array_map('trim',
                explode(';', (string)$installed->fields['configuration_value'])));
            $list = array_map(
                static fn($f) => $f === 'shipstation_rates.php' ? 'zenxshipping.php' : $f,
                $list
            );
            $list = array_values(array_unique($list));
            $db->Execute(
                "UPDATE " . $configTable .
                " SET configuration_value = '" . $db->prepare_input(implode(';', $list)) . "'" .
                " WHERE configuration_key = 'MODULE_SHIPPING_INSTALLED'"
            );
        }
    }

    private function registerAdminPage(): void
    {
        global $db;
        zen_deregister_admin_pages(['toolsJnsShipStationRates']);
        zen_register_admin_page('toolsJnsShipStationRates', 'BOX_TOOLS_JNS_SHIPSTATION_RATES',
            'FILENAME_JNS_SHIPSTATION_RATES', '', 'tools', 'Y', 26);
        $profilesTable = defined('TABLE_ADMIN_PAGES_TO_PROFILES')
            ? TABLE_ADMIN_PAGES_TO_PROFILES
            : $this->dbPrefix() . 'admin_pages_to_profiles';
        $db->Execute("INSERT IGNORE INTO " . $profilesTable .
            " (profile_id, page_key) VALUES (1, 'toolsJnsShipStationRates')");
    }

    private function moduleInstance(): zenxshipping
    {
        $moduleFile = dirname(__DIR__) . '/catalog/includes/modules/shipping/zenxshipping.php';
        if (!class_exists('zenxshipping')) {
            if (!is_file($moduleFile)) {
                throw new RuntimeException('zenX Shipping module file not found: ' . $moduleFile);
            }
            require_once $moduleFile;
        }
        return new zenxshipping();
    }

    private function ensureSchema(): void
    {
        $this->adoptUnprefixedTables();
        $module = $this->moduleInstance();
        $module->createZenxTables();
        $module->ensureShippingColumns();
    }

    /**
     * Add any module settings this version introduces that an
     * already-installed module does not have yet (e.g. the freeze
     * protection settings and Molding Vendor Pickup Fee added after
     * v1.0.0). zenxshipping::install() inserts only missing keys
     * with their defaults and never overwrites an existing value,
     * so merchant settings (credentials included) survive. Runs
     * only when the module is actually installed; a store that has
     * not installed it yet gets every setting from Modules >
     * Shipping as usual.
     */
    private function ensureModuleSettings(): void
    {
        global $db;
        $configTable = defined('TABLE_CONFIGURATION')
            ? TABLE_CONFIGURATION
            : $this->dbPrefix() . 'configuration';
        $installed = $db->Execute(
            "SELECT configuration_value FROM " . $configTable .
            " WHERE configuration_key = 'MODULE_SHIPPING_INSTALLED' LIMIT 1"
        );
        if ($installed->EOF) {
            return;
        }
        $list = array_filter(array_map('trim',
            explode(';', (string)$installed->fields['configuration_value'])));
        if (!in_array('zenxshipping.php', $list, true)) {
            return;
        }
        $this->moduleInstance()->install();
    }

    protected function executeInstall()
    {
        $this->migrateLegacyModuleIdentity();
        $this->ensureSchema();
        $this->ensureModuleSettings();
        $this->registerAdminPage();
        parent::executeInstall();
    }

    protected function executeUpgrade($oldVersion)
    {
        // Idempotent: repairs partial schemas / page registration,
        // renames the legacy module identity and adds any module
        // settings new in this version, preserving every merchant
        // configuration value and all shipping data.
        $this->migrateLegacyModuleIdentity();
        $this->ensureSchema();
        $this->ensureModuleSettings();
        $this->registerAdminPage();
        parent::executeUpgrade($oldVersion);
    }

    protected function executeUninstall()
    {
        global $db;
        // Remove menu/profile registration and module configuration
        // (credentials and the Google Places key included).
        // The 7 zenX tables and the product shipping columns/data are
        // retained on purpose; see README/INSTRUCTIONS purge SQL.
        zen_deregister_admin_pages(['toolsJnsShipStationRates']);
        $profilesTable = defined('TABLE_ADMIN_PAGES_TO_PROFILES')
            ? TABLE_ADMIN_PAGES_TO_PROFILES
            : $this->dbPrefix() . 'admin_pages_to_profiles';
        $db->Execute("DELETE FROM " . $profilesTable .
            " WHERE page_key = 'toolsJnsShipStationRates'");

        $configTable = defined('TABLE_CONFIGURATION')
            ? TABLE_CONFIGURATION
            : $this->dbPrefix() . 'configuration';
        $installed = $db->Execute(
            "SELECT configuration_value FROM " . $configTable .
            " WHERE configuration_key = 'MODULE_SHIPPING_INSTALLED' LIMIT 1"
        );
        if (!$installed->EOF) {
            $list = array_filter(array_map('trim',
                explode(';', (string)$installed->fields['configuration_value'])));
            $list = array_values(array_diff($list, ['zenxshipping.php', 'shipstation_rates.php']));
            $db->Execute(
                "UPDATE " . $configTable .
                " SET configuration_value = '" . $db->prepare_input(implode(';', $list)) . "'" .
                " WHERE configuration_key = 'MODULE_SHIPPING_INSTALLED'"
            );
        }
        $db->Execute(
            "DELETE FROM " . $configTable .
            " WHERE configuration_key LIKE 'MODULE_SHIPPING_ZENXSHIPPING_%'" .
            " OR configuration_key LIKE 'MODULE_SHIPPING_SHIPSTATION_RATES_%'"
        );
        parent::executeUninstall();
    }
}
