<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\View\Accessrule;

use Jsm\Component\Jsm\Administrator\Helper\ToolbarFor;
use Jsm\Component\Jsm\Administrator\Model\AccessruleModel;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\GenericDataException;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class HtmlView extends BaseHtmlView
{
    protected ?Form $form = null;

    protected ?object $item = null;

    public function display($tpl = null): void
    {
        /** @var AccessruleModel $model */
        $model = $this->getModel();
        $form  = $model->getForm();
        $item  = $model->getItem();

        if ($form === false || $item === false) {
            throw new GenericDataException(implode("\n", $model->getErrors()), 500);
        }

        $this->form = $form;
        $this->item = $item;
        $this->form->addControlField('task');
        $this->getDocument()->getWebAssetManager()->useStyle('com_jsm.admin');

        Factory::getApplication()->getInput()->set('hidemainmenu', true);
        $isNew   = (int) $item->id === 0;
        $user    = $this->getCurrentUser();
        $toolbar = ToolbarFor::document($this->getDocument());

        ToolbarHelper::title(Text::_($isNew ? 'COM_JSM_ACCESSRULE_NEW' : 'COM_JSM_ACCESSRULE_EDIT'), 'lock');

        if ($user->authorise($isNew ? 'core.create' : 'core.edit', 'com_jsm')) {
            $toolbar->apply('accessrule.apply');
            $toolbar->save('accessrule.save');
        }

        $toolbar->cancel('accessrule.cancel', $isNew ? 'JTOOLBAR_CANCEL' : 'JTOOLBAR_CLOSE');

        parent::display($tpl);
    }
}
