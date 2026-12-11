<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\View\Download;

use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Helper\ToolbarFor;
use Jsm\Component\Jsm\Administrator\Model\DownloadModel;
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

    /** @var list<object> latest download attempts */
    protected array $logs = [];

    public function display($tpl = null): void
    {
        /** @var DownloadModel $model */
        $model = $this->getModel();
        $form  = $model->getForm();
        $item  = $model->getItem();

        if ($form === false || $item === false) {
            throw new GenericDataException(implode("\n", $model->getErrors()), 500);
        }

        $this->form = $form;
        $this->item = $item;
        $this->logs = (int) $item->id > 0 ? Services::get()->downloads()->logs((int) $item->id) : [];
        $this->form->addControlField('task');
        $this->getDocument()->getWebAssetManager()->useStyle('com_jsm.admin');

        Factory::getApplication()->getInput()->set('hidemainmenu', true);
        $isNew   = (int) $item->id === 0;
        $user    = $this->getCurrentUser();
        $toolbar = ToolbarFor::document($this->getDocument());

        ToolbarHelper::title(Text::_($isNew ? 'COM_JSM_DOWNLOAD_NEW' : 'COM_JSM_DOWNLOAD_EDIT'), 'download');

        if ($user->authorise($isNew ? 'core.create' : 'core.edit', 'com_jsm')) {
            $toolbar->apply('download.apply');
            $toolbar->save('download.save');
        }

        $toolbar->cancel('download.cancel', $isNew ? 'JTOOLBAR_CANCEL' : 'JTOOLBAR_CLOSE');

        parent::display($tpl);
    }
}
