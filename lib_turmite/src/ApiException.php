<?php

/**
 * @package    Turmite
 * @copyright  (C) 2026 Turmite <https://turmite.com>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Turmite\Joomla;

\defined('_JEXEC') or die;

/**
 * The Turmite server refused a request, or did not answer it. The message is for the merchant.
 */
final class ApiException extends \Exception
{
    public function __construct(string $message, public readonly int $status = 0, public readonly string $errorCode = '')
    {
        parent::__construct($message);
    }
}
