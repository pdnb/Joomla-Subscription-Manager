<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Model;

use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Service\AuditLogService;
use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Model\AdminModel;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Protected download edit model. The file goes to private storage through DownloadService. */
class DownloadModel extends AdminModel
{
    /** @var string */
    public $typeAlias = 'com_jsm.download';

    /** @var string */
    protected $text_prefix = 'COM_JSM_DOWNLOAD';

    /**
     * @param array<string,mixed> $data
     */
    public function getForm($data = [], $loadData = true): Form|false
    {
        $form = $this->loadForm('com_jsm.download', 'download', ['control' => 'jform', 'load_data' => $loadData]);

        // Shown as required on a new download. Not for validation ($loadData false): the upload is in $_FILES, not
        // in the posted data, and DownloadService refuses a new download without a file.
        if ($loadData && (int) ($form->getValue('id') ?? 0) === 0) {
            $form->setFieldAttribute('file', 'required', 'true');
        }

        return $form;
    }

    /** @return array<string,mixed>|object */
    protected function loadFormData(): array|object
    {
        $app  = Factory::getApplication();
        $data = $app instanceof CMSApplication ? $app->getUserState('com_jsm.edit.download.data', []) : [];

        if (empty($data)) {
            $data = $this->getItem() ?: [];

            if (\is_object($data) && (int) ($data->id ?? 0) > 0) {
                $data->plan_ids = Services::get()->accessRules()->planIds('download', (int) $data->id);
            }
        }

        $this->preprocessData('com_jsm.download', $data);

        return $data;
    }

    /**
     * @param array<string,mixed> $data
     */
    public function save($data): bool
    {
        $files  = Factory::getApplication()->getInput()->files->get('jform', [], 'raw');
        $upload = \is_array($files) && isset($files['file']) && \is_array($files['file']) ? $files['file'] : null;
        $file   = null;

        if ($upload !== null && (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if ((int) $upload['error'] !== UPLOAD_ERR_OK) {
                $this->setError(Text::_((int) $upload['error'] === UPLOAD_ERR_INI_SIZE || (int) $upload['error'] === UPLOAD_ERR_FORM_SIZE ? 'COM_JSM_ERROR_DOWNLOAD_SIZE' : 'COM_JSM_ERROR_DOWNLOAD_UPLOAD'));

                return false;
            }

            $tmp  = (string) ($upload['tmp_name'] ?? '');
            $file = ['tmp' => $tmp, 'name' => (string) ($upload['name'] ?? ''), 'is_upload' => is_uploaded_file($tmp)];
        }

        try {
            $id = Services::get()->downloads()->save($data, $file, (int) $this->getCurrentUser()->id, (int) ($data['id'] ?? 0));
        } catch (ValidationException $e) {
            $this->setError(implode(' ', array_map(static fn (string $k): string => Text::_($k), $e->errors)));

            return false;
        } catch (NotFoundException $e) {
            $this->setError(Text::_($e->getMessage()));

            return false;
        } catch (\RuntimeException $e) {
            // Storage misconfiguration: say so without paths.
            Log::add('JSM download save failed: ' . $e->getMessage(), Log::ERROR, 'jsm');
            $this->setError(Text::_('COM_JSM_ERROR_STORAGE'));

            return false;
        }

        $this->setState($this->getName() . '.id', $id);
        $this->setState($this->getName() . '.new', empty($data['id']));

        return true;
    }

    /**
     * Downloads that were ever served keep their history (unpublish or trash them instead).
     *
     * @param array<int|string> $pks
     */
    public function delete(&$pks): bool
    {
        $user    = $this->getCurrentUser();
        $app     = Factory::getApplication();
        $deleted = [];

        foreach ((array) $pks as $pk) {
            if (!$user->authorise('core.delete', 'com_jsm')) {
                $app->enqueueMessage(Text::_('JLIB_APPLICATION_ERROR_DELETE_NOT_PERMITTED'), 'error');
                continue;
            }

            try {
                Services::get()->downloads()->delete((int) $pk, (int) $user->id);
                $deleted[] = (int) $pk;
            } catch (StateConflictException | NotFoundException $e) {
                $app->enqueueMessage(Text::sprintf('COM_JSM_DOWNLOAD_NOT_DELETED', (int) $pk, Text::_($e->getMessage())), 'warning');
            }
        }

        $pks = $deleted;

        if ($deleted === []) {
            $this->setError(Text::_('COM_JSM_ERROR_NO_DOWNLOADS_DELETED'));

            return false;
        }

        return true;
    }

    /**
     * @param array<mixed> $pks
     */
    public function publish(&$pks, $value = 1): bool
    {
        $result = parent::publish($pks, $value);

        if ($result) {
            foreach ((array) $pks as $pk) {
                Services::get()->auditLog()->record('download.state', 'download', (int) $pk, AuditLogService::ACTOR_ADMIN, (int) $this->getCurrentUser()->id, null, ['state' => (int) $value]);
            }
        }

        return $result;
    }
}
