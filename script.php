<?php

/**
 * @package    Turmite
 * @copyright  (C) 2026 Turmite <https://turmite.com>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;

/**
 * Installation of the package.
 */
class pkg_turmiteInstallerScript
{
    private const MINIMUM_PHP    = '8.1.0';
    private const MINIMUM_JOOMLA = '5.4.0';

    public function preflight(string $type, InstallerAdapter $adapter): bool
    {
        foreach (['PHP' => [self::MINIMUM_PHP, PHP_VERSION], 'JOOMLA' => [self::MINIMUM_JOOMLA, JVERSION]] as $name => [$minimum, $version]) {
            if ($type !== 'uninstall' && version_compare($version, $minimum, '<')) {
                Factory::getApplication()->enqueueMessage(Text::sprintf('PKG_TURMITE_' . $name, $minimum, $version), 'error');

                return false;
            }
        }

        return true;
    }

    /**
     * Turns the plugins on. Customers see nothing until the merchant adds a payment method in the shop.
     */
    public function postflight(string $type, InstallerAdapter $adapter): void
    {
        if ($type !== 'install' && $type !== 'discover_install') {
            return;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('enabled') . ' = 1')
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('turmite'))
            ->whereIn($db->quoteName('folder'), ['hikashoppayment', 'vmpayment'], \Joomla\Database\ParameterType::STRING);
        $db->setQuery($query)->execute();
    }

    /**
     * An update installs the library again, so only the package deletes the tables.
     */
    public function uninstall(InstallerAdapter $adapter): bool
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        foreach (['#__turmite_invoices', '#__turmite_events'] as $table) {
            $db->dropTable($table);
        }

        return true;
    }
}
