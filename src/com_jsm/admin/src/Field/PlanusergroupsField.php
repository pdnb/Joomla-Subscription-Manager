<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Field;

use Jsm\Component\Jsm\Administrator\Service\UserGroupSync;
use Joomla\CMS\Form\Field\UsergrouplistField;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * User group picker of the plan form: lists only groups a plan may grant, i.e. without the groups that can
 * administer the site or log in to the administrator. UserGroupSync still validates the submitted ids.
 */
class PlanusergroupsField extends UsergrouplistField
{
    /** @var string */
    protected $type = 'Planusergroups';

    /** @return array<int, object> */
    protected function getOptions()
    {
        return array_values(array_filter(
            parent::getOptions(),
            static fn (object $option): bool => !UserGroupSync::isAdminGroup((int) $option->value)
        ));
    }
}
