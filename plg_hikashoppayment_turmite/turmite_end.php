<?php

/**
 * @package    Turmite
 * @copyright  (C) 2026 Turmite <https://turmite.com>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;

/** @var plgHikashoppaymentTurmite $this */
Factory::getApplication()->getDocument()->getWebAssetManager()->addInlineScript(
    'window.location.replace(' . json_encode($this->invoiceUrl, JSON_HEX_TAG | JSON_HEX_AMP) . ');'
);
hikaInput::get()->set('noform', 1);
?>
<div class="hikashop_turmite_end" id="hikashop_turmite_end">
    <p><?php echo Text::_('PLG_HIKASHOPPAYMENT_TURMITE_REDIRECT'); ?></p>
    <p><a class="hikabtn" href="<?php echo htmlspecialchars($this->invoiceUrl); ?>"><?php echo Text::_('PLG_HIKASHOPPAYMENT_TURMITE_OPEN'); ?></a></p>
</div>
