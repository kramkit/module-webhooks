<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Controller\Adminhtml\Manage;

use KramKit\Webhooks\Block\Adminhtml\Endpoint as DetailBlock;
use KramKit\Webhooks\Controller\Adminhtml\Manage;
use KramKit\Webhooks\Model\Audit;
use KramKit\Webhooks\Model\Management;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;

class Edit extends Manage implements HttpGetActionInterface, HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Webhooks::manage';

    /**
     * Initialize the editor with access to saved revisions and draft audit events.
     *
     * @param Context $context
     * @param Management $management
     * @param Audit $audit
     */
    public function __construct(Context $context, Management $management, private readonly Audit $audit)
    {
        parent::__construct($context, $management);
    }

    /**
     * Open an endpoint editor or load a portable profile for review.
     *
     * @return Page|Redirect
     */
    public function execute(): Page|Redirect
    {
        if ($this->isSubmission()) {
            $post = $this->postData();
            try {
                if (($post['operation'] ?? '') === 'copy') {
                    $source = $this->readId($post['endpoint_id'] ?? null);
                    $revision = $this->readId($post['source_revision'] ?? null);
                    if (!$source || $revision === null) {
                        throw new LocalizedException(__('Choose an endpoint and revision.'));
                    }
                    $definition = $this->audit->export($source, $revision);
                    $this->audit->record('duplicate_draft', $source, (string)$revision);
                } else {
                    $json = $post['profile'] ?? '';
                    $definition = is_string($json) && strlen($json) <= 150000 ? json_decode($json, true, 64) : null;
                    if (!is_array($definition)) {
                        throw new LocalizedException(__('Enter a valid Webhooks JSON profile of up to 150 KB.'));
                    }
                    $this->audit->record('import_draft');
                }
                $draft = $this->management->portable($definition);
                $page = $this->createPage(__('Review Webhook Profile'));
                $this->populate($page, 'endpoint', ['endpoint' => $draft]);
                return $page;
            } catch (LocalizedException $error) {
                $this->messageManager->addErrorMessage($error->getMessage());
            } catch (\Throwable) {
                $this->messageManager->addErrorMessage(__('The profile could not be loaded.'));
            }
            return $this->resultRedirectFactory->create()->setPath('*/*/profiles');
        }
        $id = $this->readId($this->getRequest()->getParam('endpoint_id', 0));
        if ($id === 0) {
            return $this->createPage(__('New Webhook Endpoint'));
        }

        if ($id !== null) {
            foreach ($this->management->endpoints() as $endpoint) {
                if ((int) $endpoint['endpoint_id'] === $id) {
                    $page = $this->createPage(__('Edit Webhook Endpoint'));
                    $block = $page->getLayout()->getBlock('kramkit.webhooks.endpoint');
                    if (!$block instanceof DetailBlock) {
                        throw new LocalizedException(__('The webhook detail block is unavailable.'));
                    }
                    $block->setData('endpoint', $this->management->edit($id));
                    return $page;
                }
            }
        }

        $this->messageManager->addErrorMessage(__('The webhook endpoint could not be found.'));
        return $this->resultRedirectFactory->create()->setPath('kkwebhooks/manage/index');
    }
}
