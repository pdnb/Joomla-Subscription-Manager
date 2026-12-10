<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\View\Plan;

use Jsm\Component\Jsm\Administrator\Model\PlanModel;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Helper\ContentHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\GenericDataException;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Jsm\Component\Jsm\Administrator\Helper\ToolbarFor;
use Joomla\CMS\Toolbar\Toolbar;
use Joomla\CMS\Toolbar\ToolbarHelper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class HtmlView extends BaseHtmlView
{
    /** @var Form|false */
    protected $form = false;

    /** @var object|false */
    protected $item = false;

    public function display($tpl = null): void
    {
        /** @var PlanModel $model */
        $model      = $this->getModel();
        $this->form = $model->getForm();
        $this->item = $model->getItem();

        if ($this->form === false || $this->item === false || \count($errors = $model->getErrors())) {
            throw new GenericDataException(implode("\n", $errors ?? []), 500);
        }

        $this->form->addControlField('task');
        $this->addToolbar($this->item);

        parent::display($tpl);
    }

    private function addToolbar(object $item): void
    {
        Factory::getApplication()->getInput()->set('hidemainmenu', true);

        $canDo   = ContentHelper::getActions('com_jsm');
        $isNew   = (int) $item->id === 0;
        $user    = $this->getCurrentUser();
        $locked  = !empty($item->checked_out) && (int) $item->checked_out !== (int) $user->id;
        $toolbar = ToolbarFor::document($this->getDocument());

        ToolbarHelper::title(Text::_($isNew ? 'COM_JSM_PLAN_NEW' : 'COM_JSM_PLAN_EDIT'), 'list');

        $canSave = !$locked && ($isNew ? $canDo->get('core.create') : $canDo->get('core.edit'));

        if ($canSave) {
            $toolbar->apply('plan.apply');
            $toolbar->dropdownButton('save-group')->configure(function (Toolbar $child) use ($canDo, $isNew): void {
                $child->save('plan.save');

                if ($canDo->get('core.create')) {
                    $child->save2new('plan.save2new');

                    if (!$isNew) {
                        $child->save2copy('plan.save2copy');
                    }
                }
            });
        }

        $toolbar->cancel('plan.cancel', $isNew ? 'JTOOLBAR_CANCEL' : 'JTOOLBAR_CLOSE');
    }
}
